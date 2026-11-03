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

namespace Vtinnovations\FileInspector\Job;

use Psr\Log\LoggerInterface;
use Vtinnovations\FileInspector\Collector\DeepScanCollectorInterface;
use Vtinnovations\FileInspector\Collector\NormalCollectorInterface;
use Vtinnovations\FileInspector\DeepScan\SourceFileIterator;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Dto\ScanReport;
use Vtinnovations\FileInspector\Dto\ScanResult;
use Vtinnovations\FileInspector\Dto\UncertaintyReason;
use Vtinnovations\FileInspector\Enum\FileStatus;
use Vtinnovations\FileInspector\Enum\ScanMode;
use Vtinnovations\FileInspector\Repository\ScanRepository;
use Vtinnovations\FileInspector\Scanner\FileSystemScanner;
use Vtinnovations\FileInspector\Scanner\UncertaintyPatternScanner;
use Vtinnovations\FileInspector\Service\CssDependencyResolver;
use Vtinnovations\FileInspector\Service\EntitlementPolicy;
use Vtinnovations\FileInspector\Service\FileRegistry;
use Vtinnovations\FileInspector\Service\FolderReferenceResolver;
use Vtinnovations\FileInspector\Service\ScanRetentionManager;
use Vtinnovations\FileInspector\Service\UnusedFileScanner;

/**
 * Advances an async scan job by exactly one batch and returns the updated job.
 *
 * Each call to tick() is short enough to complete well within a PHP timeout:
 *   collecting_refs  — one tick (DB queries + filesystem enumeration)
 *   building_css     — one tick (BFS, fast)
 *   scanning_files   — as many items as fit in TICK_SECONDS
 *   analysing_uncertainty:
 *     first tick     — build indices + enumerate source file paths
 *     subsequent     — as many source files as fit in TICK_SECONDS
 *   finalising       — one tick (sort + save)
 *
 * All PHP objects passed across the job boundary are encoded as plain arrays
 * (matching the ScanRepository wire format) so the job file is pure JSON.
 *
 * The caller (FileInspectorModule AJAX handler) is responsible for
 * saving the updated job and releasing the lock when the job reaches
 * 'complete' or 'failed'.
 */
final class ScanJobRunner
{
    /** Upload files classified between two checks of the tick's time budget. */
    private const FILE_BATCH_SIZE = 500;

    /**
     * Seconds of work per AJAX tick (classification and source scanning). A time budget rather
     * than a file count: every tick pays for a Contao boot plus loading and saving the job file,
     * so a small fixed batch (it was 25 source files) turned a 4-second Deep scan of 16,000
     * source files into ~650 requests and 6 minutes. 2 s keeps each request far below any
     * max_execution_time.
     */
    private const TICK_SECONDS = 2.0;

    /** Hard cap on uncertainty reasons per file (mirrors UncertaintyAnalyser). */
    private const MAX_REASONS_PER_FILE = 5;

    /**
     * @param iterable<NormalCollectorInterface>   $normalCollectors
     * @param iterable<DeepScanCollectorInterface> $deepCollectors
     */
    public function __construct(
        private readonly iterable $normalCollectors,
        private readonly iterable $deepCollectors,
        private readonly FileSystemScanner $fileSystemScanner,
        private readonly FileRegistry $fileRegistry,
        private readonly FolderReferenceResolver $folderResolver,
        private readonly CssDependencyResolver $cssResolver,
        private readonly SourceFileIterator $sourceFileIterator,
        private readonly UncertaintyPatternScanner $patternScanner,
        private readonly ScanRepository $scanRepository,
        private readonly ScanRetentionManager $retentionManager,
        private readonly EntitlementPolicy $policy,
        private readonly string $projectDir,
        private readonly string $uploadPath,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Process one batch for the current phase and return the mutated job.
     *
     * Callers must save the returned job after each call; the input $job
     * is mutated in-place and returned for convenience (no copies).
     *
     * Background scanning is a paid capability, and a Deep job needs its own. Both are asked here,
     * at the boundary, so a job that outlives the entitlement that created it stops advancing.
     */
    public function tick(ScanJob $job): ScanJob
    {
        $this->policy->mustAllow(EntitlementPolicy::BACKGROUND);

        if (ScanMode::Deep === $job->mode) {
            $this->policy->mustAllow(EntitlementPolicy::DEEP_SCAN);
        }

        return match ($job->phase) {
            'collecting_refs'       => $this->tickCollectingRefs($job),
            'building_css'          => $this->tickBuildingCss($job),
            'scanning_files'        => $this->tickScanningFiles($job),
            'analysing_uncertainty' => $this->tickAnalysingUncertainty($job),
            'finalising'            => $this->tickFinalising($job),
            default                 => $job,
        };
    }

    // ── Phase: collecting_refs ────────────────────────────────────────────────

    /**
     * One tick: drain all collectors and enumerate the full upload directory.
     *
     * This is the longest single-tick operation — it runs every collector
     * (DB queries) and drains the filesystem generator into memory. On typical
     * sites this completes in under five seconds.
     */
    private function tickCollectingRefs(ScanJob $job): ScanJob
    {
        $this->logger?->info(sprintf('File Inspector: %s scan started.', $job->mode->label()));

        $evidenceMap    = [];
        $evidenceTotals = [];
        $seen           = [];

        $collectorSets = [$this->normalCollectors];

        if (ScanMode::Deep === $job->mode) {
            $collectorSets[] = $this->deepCollectors;
        }

        foreach ($collectorSets as $set) {
            foreach ($set as $collector) {
                foreach ($collector->collect() as $ref) {
                    $uuid = strtolower($ref->uuid);

                    // Skip duplicate evidence pointing at the same location.
                    $sig = $ref->evidence->signature();
                    if (isset($seen[$uuid][$sig])) {
                        continue;
                    }
                    $seen[$uuid][$sig] = true;

                    $evidenceTotals[$uuid] = ($evidenceTotals[$uuid] ?? 0) + 1;

                    if (!isset($evidenceMap[$uuid])) {
                        $evidenceMap[$uuid] = [];
                    }

                    if (\count($evidenceMap[$uuid]) < UnusedFileScanner::MAX_EVIDENCE_PER_FILE) {
                        $evidenceMap[$uuid][] = $this->encodeEvidence($ref->evidence);
                    }
                }
            }
        }

        // Resolve folder UUIDs: when a DCA field references a folder, propagate
        // the evidence to every file inside that folder.
        [$evidenceMap, $evidenceTotals] = $this->folderResolver->resolveEncoded($evidenceMap, $evidenceTotals);

        // Buffer all upload-directory items (needed for multi-tick classification).
        $allItems = [];

        foreach ($this->fileSystemScanner->scan() as $item) {
            $allItems[] = [
                'rp' => $item->relativePath,
                'sz' => $item->size,
                'mt' => $item->modifiedAt->format(\DateTimeInterface::ATOM),
            ];
        }

        $job->evidenceMap    = $evidenceMap;
        $job->evidenceTotals = $evidenceTotals;
        $job->allItems       = $allItems;
        $job->totalItems     = \count($allItems);
        $job->processedItems = 0;
        $job->batchOffset    = 0;
        // CSS dependency resolution runs for both Normal and Deep modes: fonts,
        // background images, and other assets referenced via CSS url()/@import
        // must be resolved regardless of scan depth.
        $job->phase          = 'building_css';

        return $job;
    }

    // ── Phase: building_css ───────────────────────────────────────────────────

    /**
     * One tick: resolve CSS transitive dependencies via BFS.
     *
     * CssDependencyResolver::resolveWithUncertainty() never reads existing evidence items —
     * it only counts them and appends new ReferenceEvidence instances — so the
     * stored (already-encoded) arrays are passed through untouched, and only
     * the newly-appended objects need encoding afterwards. This avoids
     * decoding and re-encoding every evidence item in the scan just to add a
     * handful of CSS-dependency entries.
     */
    private function tickBuildingCss(ScanJob $job): ScanJob
    {
        [$resolvedMap, $cssUncertainty] = $this->cssResolver->resolveWithUncertainty($job->evidenceMap);

        // Unreferenced stylesheets and what only they load: UNCERTAIN, in the same wire
        // format the Deep phase uses (it merges into this map rather than replacing it).
        foreach ($cssUncertainty as $uuid => $reasons) {
            $job->uncertaintyMap[$uuid] = array_map(static fn (UncertaintyReason $r): array => [
                'reasonType'     => $r->reasonType,
                'location'       => $r->location,
                'snippet'        => $r->snippet,
                'explanation'    => $r->explanation,
                'candidateCount' => $r->candidateCount,
            ], $reasons);
        }

        foreach ($resolvedMap as $uuid => $items) {
            foreach ($items as $i => $item) {
                if ($item instanceof ReferenceEvidence) {
                    $items[$i] = $this->encodeEvidence($item);
                }
            }

            $resolvedMap[$uuid] = $items;
        }

        $job->evidenceMap = $resolvedMap;
        $job->phase       = 'scanning_files';

        return $job;
    }

    // ── Phase: scanning_files ─────────────────────────────────────────────────

    /**
     * One tick: classify upload items for up to TICK_SECONDS, checking the
     * clock every FILE_BATCH_SIZE items.
     *
     * Stamps 'uuid', 'status', and 'tec' (total evidence count) onto each
     * item in $job->allItems so that finalising can build ScanResult objects
     * without touching the database again.
     */
    private function tickScanningFiles(ScanJob $job): ScanJob
    {
        $pathToUuid = $this->fileRegistry->getPathToUuidMap();
        $offset     = $job->batchOffset;
        $end        = \count($job->allItems);
        $deadline   = microtime(true) + self::TICK_SECONDS;

        for ($i = $offset; $i < $end; ++$i) {
            if ($i > $offset && 0 === ($i - $offset) % self::FILE_BATCH_SIZE && microtime(true) >= $deadline) {
                $end = $i;
                break;
            }

            $item = $job->allItems[$i];
            $uuid  = $pathToUuid[$item['rp']] ?? null;
            $evid  = null !== $uuid ? ($job->evidenceMap[$uuid] ?? []) : [];
            $total = null !== $uuid ? ($job->evidenceTotals[$uuid] ?? \count($evid)) : 0;

            $job->allItems[$i]['uuid']   = $uuid;
            $job->allItems[$i]['status'] = match (true) {
                [] !== $evid                                        => FileStatus::Referenced->value,
                null !== $uuid && isset($job->uncertaintyMap[$uuid]) => FileStatus::Uncertain->value,
                default                                             => FileStatus::NoReferencesFound->value,
            };
            $job->allItems[$i]['tec']    = $total;
        }

        $job->batchOffset    = $end;
        $job->processedItems = $end;

        if ($end >= \count($job->allItems)) {
            // All items classified; advance to the next phase.
            if (ScanMode::Deep === $job->mode) {
                $job->phase          = 'analysing_uncertainty';
                $job->batchOffset    = 0;
                $job->processedItems = 0;
                $job->totalItems     = 0;
            } else {
                $job->phase = 'finalising';
            }
        }

        return $job;
    }

    // ── Phase: analysing_uncertainty ──────────────────────────────────────────

    /**
     * Multiple ticks for deep-scan uncertainty analysis:
     *
     *   First tick (sourceFiles === []):
     *     Build basename + partial-path indices from unreferenced items, then
     *     enumerate all source file paths (without reading content yet) and
     *     capture skip stats from the iterator.
     *
     *   Subsequent ticks:
     *     Process source files for up to TICK_SECONDS — read content, match patterns,
     *     accumulate rawReasons.
     *
     *   Final tick (batchOffset >= |sourceFiles|):
     *     Convert rawReasons → uncertaintyMap, upgrade NO_REFERENCES_FOUND items
     *     that have reasons to UNCERTAIN, clear rawReasons to free memory.
     */
    private function tickAnalysingUncertainty(ScanJob $job): ScanJob
    {
        if ([] === $job->sourceFiles) {
            return $this->buildUncertaintySetup($job);
        }

        $total = \count($job->sourceFiles);

        if ($job->batchOffset < $total) {
            $deadline = microtime(true) + self::TICK_SECONDS;

            // At least one file per tick, so progress is guaranteed even on a slow disk.
            do {
                $this->accumulateUncertaintyHits($job, $job->sourceFiles[$job->batchOffset]);
                ++$job->batchOffset;
            } while ($job->batchOffset < $total && microtime(true) < $deadline);

            $job->processedItems = $job->batchOffset;

            return $job;
        }

        // All source files processed — convert and promote.
        $this->convertRawReasons($job);

        foreach ($job->allItems as &$item) {
            if (FileStatus::NoReferencesFound->value === ($item['status'] ?? '')
                && null !== ($item['uuid'] ?? null)
                && isset($job->uncertaintyMap[$item['uuid']])
            ) {
                $item['status'] = FileStatus::Uncertain->value;
            }
        }

        unset($item);

        $job->rawReasons     = [];  // free serialised memory
        $job->candidatePaths = [];
        $job->phase          = 'finalising';

        return $job;
    }

    /**
     * First tick of analysing_uncertainty: build lookup indices and collect
     * the list of source files to scan in subsequent ticks.
     */
    private function buildUncertaintySetup(ScanJob $job): ScanJob
    {
        $uploadPrefix  = rtrim($this->uploadPath, '/') . '/';
        $candidates    = [];

        // Collect unreferenced items that have a known UUID.
        foreach ($job->allItems as $item) {
            if (FileStatus::NoReferencesFound->value === ($item['status'] ?? '')
                && null !== ($item['uuid'] ?? null)
            ) {
                // Path stored in DBAFS format: uploadPath + '/' + relativePath
                $candidates[$item['uuid']] = $item['rp'];
            }
        }

        if ([] === $candidates) {
            // Nothing to analyse.
            $job->phase = 'finalising';

            return $job;
        }

        // Build basename and partial-path indices (mirrors UncertaintyAnalyser).
        $basenameIndex = [];
        $partialIndex  = [];

        foreach ($candidates as $uuid => $path) {
            $basename = strtolower(basename($path));
            $basenameIndex[$basename][] = $uuid;

            // Partial-path index: strip uploadPath prefix if present.
            if (str_starts_with($path, $uploadPrefix)) {
                $relative = strtolower(substr($path, \strlen($uploadPrefix)));
                $partialIndex[$relative] = $uuid;
            } else {
                // path is already relative (e.g. "files/img.jpg" with uploadPath="files")
                $partialIndex[strtolower($path)] = $uuid;
            }
        }

        $job->basenameIndex  = $basenameIndex;
        $job->partialIndex   = $partialIndex;
        $job->candidatePaths = $candidates;

        // Enumerate source file paths without reading content.
        $sourceFiles = [];

        foreach ($this->sourceFileIterator->iterate() as $file) {
            $sourceFiles[] = $file->getPathname();
        }

        $job->sourceFiles        = $sourceFiles;
        $job->skippedSourceFiles = $this->sourceFileIterator->getSkippedFiles();
        $job->skippedSourceBytes = $this->sourceFileIterator->getSkippedBytes();
        $job->totalItems         = \count($sourceFiles);
        $job->processedItems     = 0;
        $job->batchOffset        = 0;

        return $job;
    }

    /**
     * Scan one source file and append any pattern hits to $job->rawReasons.
     * Mirrors the inner loop of UncertaintyAnalyser::analyse().
     */
    private function accumulateUncertaintyHits(ScanJob $job, string $filePath): void
    {
        $content = $this->safeRead($filePath);

        if (null === $content) {
            return;
        }

        $base    = rtrim(str_replace('\\', '/', $this->projectDir), '/') . '/';
        $absPath = str_replace('\\', '/', $filePath);
        $relPath = str_starts_with($absPath, $base)
            ? substr($absPath, \strlen($base))
            : $absPath;

        foreach ($this->patternScanner->scan($content) as $hit) {
            // Basename lookup — may match multiple files (ambiguity detection).
            $matchedUuids = $job->basenameIndex[$hit['basename']] ?? [];

            // Partial-path lookup — more specific, single match only.
            $partialUuid = $job->partialIndex[strtolower($hit['matched'])] ?? null;

            if (null !== $partialUuid && !\in_array($partialUuid, $matchedUuids, true)) {
                $matchedUuids[] = $partialUuid;
            }

            foreach ($matchedUuids as $uuid) {
                if (!isset($job->rawReasons[$uuid])) {
                    $job->rawReasons[$uuid] = [];
                }

                if (\count($job->rawReasons[$uuid]) < self::MAX_REASONS_PER_FILE) {
                    $job->rawReasons[$uuid][] = [
                        'location' => $relPath . ':' . $hit['line'],
                        'snippet'  => $hit['snippet'],
                        'type'     => $hit['type'],
                    ];
                }
            }
        }

        unset($content);
    }

    /**
     * Convert rawReasons into typed UncertaintyReason arrays stored in
     * $job->uncertaintyMap (mirrors UncertaintyAnalyser::buildReasons()).
     */
    private function convertRawReasons(ScanJob $job): void
    {
        // Keep what the CSS phase already recorded; source-code reasons are added to it.
        $uncertaintyMap = $job->uncertaintyMap;

        foreach ($job->rawReasons as $uuid => $hits) {
            if ([] === $hits) {
                continue;
            }

            $path           = $job->candidatePaths[$uuid] ?? '';
            $filename       = basename($path);
            $basename       = strtolower($filename);
            $candidateCount = \count($job->basenameIndex[$basename] ?? [$uuid]);
            $isAmbiguous    = $candidateCount > 1;

            $reasons = [];

            foreach ($hits as $hit) {
                $finalType = $isAmbiguous ? 'ambiguous_match' : $hit['type'];
                $reasons[] = [
                    'reasonType'     => $finalType,
                    'location'       => $hit['location'],
                    'snippet'        => $hit['snippet'],
                    'explanation'    => $this->buildExplanation($finalType, $filename, $candidateCount),
                    'candidateCount' => $candidateCount,
                ];
            }

            $uncertaintyMap[$uuid] = array_merge($uncertaintyMap[$uuid] ?? [], $reasons);
        }

        $job->uncertaintyMap = $uncertaintyMap;
    }

    // ── Phase: finalising ─────────────────────────────────────────────────────

    /**
     * One tick: build ScanResult objects, sort, save, mark complete.
     *
     * The evidence and uncertainty data are decoded from the stored arrays back
     * to typed DTOs only here, where they are consumed by ScanRepository.
     */
    private function tickFinalising(ScanJob $job): ScanJob
    {
        $results           = [];
        $referencedCount   = 0;
        $uncertainCount    = 0;
        $unreferencedBytes = 0;

        foreach ($job->allItems as $item) {
            $uuid     = $item['uuid'] ?? null;
            $status   = FileStatus::tryFrom($item['status'] ?? '') ?? FileStatus::NoReferencesFound;
            $evidence = null !== $uuid
                ? array_map($this->decodeEvidence(...), $job->evidenceMap[$uuid] ?? [])
                : [];
            $reasons  = null !== $uuid
                ? $this->decodeReasons($job->uncertaintyMap[$uuid] ?? [])
                : [];
            $total    = (int) ($item['tec'] ?? \count($evidence));

            switch ($status) {
                case FileStatus::Referenced:
                    ++$referencedCount;
                    break;
                case FileStatus::Uncertain:
                    ++$uncertainCount;
                    break;
                default:
                    $unreferencedBytes += (int) ($item['sz'] ?? 0);
            }

            $results[] = new ScanResult(
                (string) ($item['rp'] ?? ''),
                (int) ($item['sz'] ?? 0),
                new \DateTimeImmutable((string) ($item['mt'] ?? 'now')),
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

        $total      = \count($results);
        $startedAt  = new \DateTimeImmutable($job->startedAt);
        $finishedAt = new \DateTimeImmutable();
        $duration   = (float) ($finishedAt->getTimestamp() - $startedAt->getTimestamp());

        $report = new ScanReport(
            $results,
            $total,
            $referencedCount,
            $uncertainCount,
            $total - $referencedCount - $uncertainCount,
            $finishedAt,
            $duration,
            $job->mode,
            $unreferencedBytes,
            $job->skippedSourceFiles,
            $job->skippedSourceBytes,
        );

        // Saving history is best-effort — a failure here must not fail the scan itself — but the id
        // is recorded the moment it exists. The browser redirects to the results using it, so
        // letting a later step discard it turns a finished scan into an apparent no-op.
        try {
            $job->savedScanId = $this->scanRepository->save($report, $job->operator);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf(
                'File Inspector: the completed %s scan could not be saved to history: %s',
                $job->mode->label(),
                $e->getMessage(),
            ));
        }

        // Housekeeping, deliberately after the id has been recorded and in its own guard: retention
        // is unrelated to whether this scan is retrievable.
        try {
            $this->retentionManager->cleanup();
        } catch (\Throwable $e) {
            $this->logger?->error('File Inspector: scan retention cleanup failed: ' . $e->getMessage());
        }

        $this->logger?->info(sprintf(
            'File Inspector: %s scan completed — %s files scanned, %s referenced, %s uncertain, %s with no references%s.',
            $job->mode->label(),
            number_format($total),
            number_format($referencedCount),
            number_format($uncertainCount),
            number_format($total - $referencedCount - $uncertainCount),
            null !== $job->savedScanId ? ' — saved as scan #' . $job->savedScanId : '',
        ));

        $job->phase = 'complete';

        return $job;
    }

    // ── Serialisation helpers ─────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function encodeEvidence(ReferenceEvidence $e): array
    {
        return [
            'table'        => $e->table,
            'column'       => $e->column,
            'recordId'     => $e->recordId,
            'matchedValue' => $e->matchedValue,
            'matchType'    => $e->matchType,
        ];
    }

    /** @param array<string, mixed> $e */
    private function decodeEvidence(array $e): ReferenceEvidence
    {
        return new ReferenceEvidence(
            (string) ($e['table'] ?? ''),
            (string) ($e['column'] ?? ''),
            $e['recordId'] ?? '?',
            (string) ($e['matchedValue'] ?? ''),
            (string) ($e['matchType'] ?? ''),
        );
    }

    /**
     * @param list<array<string, mixed>> $reasons
     * @return list<UncertaintyReason>
     */
    private function decodeReasons(array $reasons): array
    {
        return array_map(
            static fn (array $r): UncertaintyReason => new UncertaintyReason(
                (string) ($r['reasonType'] ?? ''),
                (string) ($r['location'] ?? ''),
                (string) ($r['snippet'] ?? ''),
                (string) ($r['explanation'] ?? ''),
                (int) ($r['candidateCount'] ?? 1),
            ),
            $reasons,
        );
    }

    private function buildExplanation(string $reasonType, string $filename, int $candidateCount): string
    {
        return match ($reasonType) {
            'ambiguous_match' => sprintf(
                'The filename "%s" appears in source code, but %d files with this name exist under the upload directory. All candidates are marked UNCERTAIN.',
                $filename,
                $candidateCount,
            ),
            'dynamic_construction' => sprintf(
                'The filename "%s" appears in source code adjacent to a string-concatenation or interpolation operator, suggesting the full path is assembled at runtime.',
                $filename,
            ),
            'partial_path' => sprintf(
                'A partial path ending in "%s" appears in source code without the upload-directory prefix.',
                $filename,
            ),
            'bare_filename' => sprintf(
                'The filename "%s" appears as a standalone string literal in source code.',
                $filename,
            ),
            default => sprintf('The filename "%s" was found in source code in an uncertain context.', $filename),
        };
    }

    private function safeRead(string $path): ?string
    {
        $content = @file_get_contents($path);

        if (false === $content || '' === $content) {
            return null;
        }

        // Detect binary files via null-byte check on the first 8 KiB.
        if (str_contains(substr($content, 0, 8192), "\0")) {
            return null;
        }

        return $content;
    }
}
