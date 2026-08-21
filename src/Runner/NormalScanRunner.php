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

use Vtinnovations\FileInspector\Collector\NormalCollectorInterface;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Dto\ScanReport;
use Vtinnovations\FileInspector\Dto\ScanResult;
use Vtinnovations\FileInspector\Enum\FileStatus;
use Vtinnovations\FileInspector\Enum\ScanMode;
use Vtinnovations\FileInspector\Scanner\FileSystemScanner;
use Vtinnovations\FileInspector\Service\FileRegistry;
use Vtinnovations\FileInspector\Service\UnusedFileScanner;

/**
 * Executes a Normal (database-only) scan.
 *
 * The Normal scan collects file references exclusively from DCA file-picker
 * fields and text/HTML content columns — both of which are streamed from the
 * database row-by-row.  No source-file traversal, no CSS dependency graph, and
 * no uncertainty analysis are performed.
 *
 * Memory profile:
 *   • $evidenceMap   — one entry per referenced UUID (bounded by DBAFS size)
 *   • $evidenceTotals — parallel counter map (same size)
 *   • $pathToUuid    — full FileRegistry map (one entry per tl_files row)
 *   • $results       — one ScanResult per file (collected during the single pass)
 *
 * Unlike DeepScanRunner, this runner does NOT materialise the full filesystem
 * list before classification: each FileSystemItem is processed and discarded
 * within the same loop iteration, so peak memory is proportional to the
 * evidence map rather than the total file count.
 */
final class NormalScanRunner
{
    /**
     * @param iterable<NormalCollectorInterface> $collectors Tagged fi.collector.normal
     */
    public function __construct(
        private readonly FileSystemScanner $fileSystemScanner,
        private readonly FileRegistry $fileRegistry,
        private readonly iterable $collectors,
    ) {
    }

    public function run(): ScanReport
    {
        $startedAt = microtime(true);

        [$evidenceMap, $evidenceTotals] = $this->collectReferences();

        $pathToUuid = $this->fileRegistry->getPathToUuidMap();

        $results         = [];
        $referencedCount = 0;
        $unreferencedBytes = 0;

        // Single pass — no iterator_to_array.
        foreach ($this->fileSystemScanner->scan() as $item) {
            $uuid     = $pathToUuid[$item->relativePath] ?? null;
            $evidence = null !== $uuid ? ($evidenceMap[$uuid] ?? []) : [];
            $total    = null !== $uuid ? ($evidenceTotals[$uuid] ?? \count($evidence)) : 0;

            if ([] !== $evidence) {
                $status = FileStatus::Referenced;
                ++$referencedCount;
            } else {
                $status = FileStatus::NoReferencesFound;
                $unreferencedBytes += $item->size;
            }

            $results[] = new ScanResult(
                $item->relativePath,
                $item->size,
                $item->modifiedAt,
                $status,
                $uuid,
                $evidence,
                [],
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
            0,
            $total - $referencedCount,
            new \DateTimeImmutable(),
            microtime(true) - $startedAt,
            ScanMode::Normal,
            $unreferencedBytes,
        );
    }

    /**
     * Drain all Normal collectors into a UUID-keyed evidence map.
     *
     * Returns two parallel maps:
     *   [0] uuid → capped evidence list (max UnusedFileScanner::MAX_EVIDENCE_PER_FILE items)
     *   [1] uuid → total reference count before the cap was applied
     *
     * @return array{array<string, list<ReferenceEvidence>>, array<string, int>}
     */
    private function collectReferences(): array
    {
        $map    = [];
        $totals = [];
        $seen   = [];

        foreach ($this->collectors as $collector) {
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

        return [$map, $totals];
    }
}
