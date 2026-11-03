<?php

/*
 * File Inspector
 *
 * Package: vtinnovations/file-inspector
 * Copyright: V&T Innovations Team
 * Licence: LGPL-3.0-or-later
 * Website: https://www.v-t.one
 */

declare(strict_types=1);

namespace Vtinnovations\FileInspector\Runner;

use Vtinnovations\FileInspector\Collector\DeepScanCollectorInterface;
use Vtinnovations\FileInspector\Collector\NormalCollectorInterface;
use Vtinnovations\FileInspector\DeepScan\SourceFileIterator;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Dto\ScanReport;
use Vtinnovations\FileInspector\Dto\ScanResult;
use Vtinnovations\FileInspector\Enum\FileStatus;
use Vtinnovations\FileInspector\Enum\ScanMode;
use Vtinnovations\FileInspector\Scanner\FileSystemScanner;
use Vtinnovations\FileInspector\Service\CssDependencyResolver;
use Vtinnovations\FileInspector\Service\EntitlementPolicy;
use Vtinnovations\FileInspector\Service\FileRegistry;
use Vtinnovations\FileInspector\Service\FolderReferenceResolver;
use Vtinnovations\FileInspector\Service\UncertaintyAnalyser;
use Vtinnovations\FileInspector\Service\UnusedFileScanner;

/**
 * Executes a Deep Scan: database references + source-file scanning + CSS
 * transitive dependency resolution + uncertainty analysis.
 *
 * Five phases mirror the original algorithm but are now isolated here so that
 * the Normal scan can remain lightweight:
 *
 *   1. Collect direct references from all Normal AND Deep collectors.
 *   2. Resolve CSS transitive dependencies via BFS over the dependency graph.
 *   3. Buffer all upload-directory files into memory (required for two-pass
 *      classification — the generator cannot be rewound).
 *   4. Run uncertainty analysis on every file that has no confirmed evidence.
 *   5. Classify, sort, and return the report.
 *
 * SourceFileIterator is injected directly (in addition to being autowired into
 * ReferenceIndex and UncertaintyAnalyser) so that skip statistics collected
 * during source-file traversal can be surfaced in the resulting ScanReport.
 * All three share the same singleton instance, so the stats reflect the full
 * Deep Scan run.
 *
 * Memory note: Phase 3 materialises all FileSystemItems. On very large sites
 * (>50 000 upload files) this can be significant. The long-term fix is
 * background/batched AJAX scanning; see the project architecture notes.
 */
final class DeepScanRunner
{
    /**
     * @param iterable<NormalCollectorInterface>  $normalCollectors Tagged fi.collector.normal
     * @param iterable<DeepScanCollectorInterface> $deepCollectors  Tagged fi.collector.deep_only
     */
    public function __construct(
        private readonly FileSystemScanner $fileSystemScanner,
        private readonly FileRegistry $fileRegistry,
        private readonly FolderReferenceResolver $folderResolver,
        private readonly iterable $normalCollectors,
        private readonly iterable $deepCollectors,
        private readonly CssDependencyResolver $cssResolver,
        private readonly UncertaintyAnalyser $uncertaintyAnalyser,
        private readonly SourceFileIterator $sourceFileIterator,
        private readonly EntitlementPolicy $policy,
    ) {
    }

    public function run(): ScanReport
    {
        // A Deep scan is a paid capability. Asked here rather than only where the request arrives,
        // so a direct call, a command or a future caller meets the same wall.
        $this->policy->mustAllow(EntitlementPolicy::DEEP_SCAN);

        $startedAt = microtime(true);

        // ── Phase 1: direct references ───────────────────────────────────────
        [$evidenceMap, $evidenceTotals] = $this->collectReferences();

        // ── Phase 1b: folder UUID propagation ────────────────────────────────
        [$evidenceMap, $evidenceTotals] = $this->folderResolver->resolve($evidenceMap, $evidenceTotals);

        // ── Phase 2: CSS transitive dependencies ─────────────────────────────
        // Unreferenced stylesheets (and what only they load) come back as uncertainty.
        [$evidenceMap, $cssUncertainty] = $this->cssResolver->resolveWithUncertainty($evidenceMap);

        // ── Phase 3: buffer filesystem ───────────────────────────────────────
        $allItems   = iterator_to_array($this->fileSystemScanner->scan(), false);
        $pathToUuid = $this->fileRegistry->getPathToUuidMap();
        $uuidToPath = array_flip($pathToUuid);

        // ── Phase 4: uncertainty analysis ────────────────────────────────────
        $candidates = [];
        foreach ($allItems as $item) {
            $uuid = $pathToUuid[$item->relativePath] ?? null;
            if (null !== $uuid && !isset($evidenceMap[$uuid])) {
                $candidates[$uuid] = $uuidToPath[$uuid];
            }
        }

        $uncertaintyMap = [] !== $candidates
            ? $this->uncertaintyAnalyser->analyse($candidates)
            : [];

        foreach ($cssUncertainty as $uuid => $reasons) {
            $uncertaintyMap[$uuid] = array_merge($reasons, $uncertaintyMap[$uuid] ?? []);
        }

        // Collect skip stats from the last SourceFileIterator run (UncertaintyAnalyser
        // calls iterate() last; stats reflect the final traversal).
        $skippedSourceFiles = $this->sourceFileIterator->getSkippedFiles();
        $skippedSourceBytes = $this->sourceFileIterator->getSkippedBytes();

        // ── Phase 5: classify + sort ──────────────────────────────────────────
        $results           = [];
        $referencedCount   = 0;
        $uncertainCount    = 0;
        $unreferencedBytes = 0;

        foreach ($allItems as $item) {
            $uuid     = $pathToUuid[$item->relativePath] ?? null;
            $evidence = null !== $uuid ? ($evidenceMap[$uuid] ?? []) : [];
            $reasons  = null !== $uuid ? ($uncertaintyMap[$uuid] ?? []) : [];
            $total    = null !== $uuid ? ($evidenceTotals[$uuid] ?? \count($evidence)) : 0;

            if ([] !== $evidence) {
                $status = FileStatus::Referenced;
                ++$referencedCount;
            } elseif ([] !== $reasons) {
                $status = FileStatus::Uncertain;
                ++$uncertainCount;
            } else {
                $status = FileStatus::NoReferencesFound;
                $unreferencedBytes += $item->size;
            }

            $results[] = new ScanResult(
                $item->relativePath,
                $item->size,
                $item->modifiedAt,
                $status,
                FileRegistry::realUuid($uuid), // synthetic key for unsynced files → null
                $evidence,
                $reasons,
                $total,
            );
        }

        $statusOrder = static fn (FileStatus $s): int => match ($s) {
            FileStatus::NoReferencesFound => 0,
            FileStatus::Uncertain         => 1,
            FileStatus::Referenced        => 2,
        };

        usort(
            $results,
            static fn (ScanResult $a, ScanResult $b): int =>
                [$statusOrder($a->status), $a->path] <=> [$statusOrder($b->status), $b->path],
        );

        $total = \count($results);

        return new ScanReport(
            $results,
            $total,
            $referencedCount,
            $uncertainCount,
            $total - $referencedCount - $uncertainCount,
            new \DateTimeImmutable(),
            microtime(true) - $startedAt,
            ScanMode::Deep,
            $unreferencedBytes,
            $skippedSourceFiles,
            $skippedSourceBytes,
        );
    }

    /**
     * Drain all collectors (Normal + Deep) into a UUID-keyed evidence map.
     *
     * @return array{array<string, list<ReferenceEvidence>>, array<string, int>}
     */
    private function collectReferences(): array
    {
        $map    = [];
        $totals = [];
        $seen   = [];

        foreach ([$this->normalCollectors, $this->deepCollectors] as $set) {
            foreach ($set as $collector) {
                foreach ($collector->collect() as $ref) {
                    $uuid = strtolower($ref->uuid);

                    // Skip duplicate evidence pointing at the same location.
                    $sig = $ref->evidence->signature();
                    if (isset($seen[$uuid][$sig])) {
                        continue;
                    }
                    $seen[$uuid][$sig] = true;

                    $totals[$uuid] = ($totals[$uuid] ?? 0) + 1;

                    if (!isset($map[$uuid])) {
                        $map[$uuid] = [];
                    }

                    if (\count($map[$uuid]) < UnusedFileScanner::MAX_EVIDENCE_PER_FILE) {
                        $map[$uuid][] = $ref->evidence;
                    }
                }
            }
        }

        return [$map, $totals];
    }
}
