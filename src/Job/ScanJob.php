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

use Vtinnovations\FileInspector\Enum\ScanMode;

/**
 * Mutable value object holding all state for an in-progress async scan job.
 *
 * Every property is a plain scalar or array so the job serialises cleanly to
 * JSON between AJAX ticks. PHP objects (ReferenceEvidence, UncertaintyReason,
 * FileSystemItem) are encoded as associative arrays matching the ScanRepository
 * wire format; ScanJobRunner decodes them only when passing to typed APIs.
 *
 * Phases for Normal scan:  collecting_refs → building_css → scanning_files
 *                           → finalising → complete
 * Phases for Deep scan:    collecting_refs → building_css → scanning_files
 *                           → analysing_uncertainty → finalising → complete
 *
 * building_css runs in both modes: assets reachable only through a CSS url()
 * or @import (fonts, background images) must be resolved regardless of depth,
 * or they are reported as unreferenced and deleting them breaks the site.
 *
 * The 'failed' phase is set on unrecoverable errors; it is terminal.
 */
final class ScanJob
{
    /**
     * @param string                              $id               32-char hex token, unguessable
     * @param ScanMode                            $mode             Normal or Deep
     * @param string                              $phase            Current phase key
     * @param int                                 $processedItems   Items completed in current batch phase
     * @param int                                 $totalItems       Total items in current batch phase
     * @param string                              $operator         Backend username that started the job
     * @param string                              $startedAt        ISO-8601 timestamp
     * @param string|null                         $error            Set when phase === 'failed'
     * @param int|null                            $savedScanId      tl_fi_scan ID, set after finalising
     * @param array<string, list<array<string, mixed>>> $evidenceMap uuid → encoded ReferenceEvidence[]
     * @param array<string, int>                  $evidenceTotals   uuid → total reference count
     * @param list<array<string, mixed>>          $allItems         Encoded FileSystemItem with status fields
     * @param list<string>                        $sourceFiles      Absolute paths of source files (deep scan)
     * @param array<string, list<string>>         $basenameIndex    lowercase basename → [uuid, …]
     * @param array<string, string>               $partialIndex     lowercase partial-path → uuid
     * @param array<string, string>               $candidatePaths   uuid → DBAFS path, for uncertainty reason building
     * @param array<string, list<array<string, mixed>>> $rawReasons uuid → raw hit arrays before conversion
     * @param array<string, list<array<string, mixed>>> $uncertaintyMap uuid → encoded UncertaintyReason[]
     * @param int                                 $skippedSourceFiles Source files skipped due to size cap
     * @param int                                 $skippedSourceBytes Total bytes of those skipped files
     * @param int                                 $batchOffset      Next item index to process
     */
    public function __construct(
        public readonly string $id,
        public ScanMode $mode,
        public string $phase,
        public int $processedItems,
        public int $totalItems,
        public string $operator,
        public string $startedAt,
        public ?string $error = null,
        public ?int $savedScanId = null,
        public array $evidenceMap = [],
        public array $evidenceTotals = [],
        public array $allItems = [],
        public array $sourceFiles = [],
        public array $basenameIndex = [],
        public array $partialIndex = [],
        public array $candidatePaths = [],
        public array $rawReasons = [],
        public array $uncertaintyMap = [],
        public int $skippedSourceFiles = 0,
        public int $skippedSourceBytes = 0,
        public int $batchOffset = 0,
    ) {
    }

    public function isComplete(): bool
    {
        return 'complete' === $this->phase;
    }

    public function isFailed(): bool
    {
        return 'failed' === $this->phase;
    }

    /** Estimated completion percentage (0–100). */
    public function progressPercent(): float
    {
        $deep = ScanMode::Deep === $this->mode;

        return match ($this->phase) {
            'collecting_refs'       => $deep ? 5.0  : 8.0,
            'building_css'          => $deep ? 18.0 : 12.0,
            'scanning_files'        => $this->batchProgress($deep ? 20.0 : 15.0, $deep ? 50.0 : 85.0),
            'analysing_uncertainty' => $this->batchProgress(50.0, 90.0),
            'finalising'            => $deep ? 92.0 : 88.0,
            'complete'              => 100.0,
            default                 => 0.0,
        };
    }

    /** Translation-key string for the current phase (resolved by JS from FI_LANG.phases). */
    public function phaseKey(): string
    {
        return $this->phase;
    }

    /** English fallback label for the current phase. */
    public function phaseLabel(): string
    {
        return match ($this->phase) {
            'collecting_refs'       => 'Collecting references',
            'building_css'          => 'Building CSS dependency graph',
            'scanning_files'        => 'Scanning upload directory',
            'analysing_uncertainty' => 'Analysing uncertainty',
            'finalising'            => 'Saving results',
            'complete'              => 'Complete',
            'failed'                => 'Failed',
            default                 => $this->phase,
        };
    }

    /** 1-based phase number shown in the UI. */
    public function phaseNumber(): int
    {
        if (ScanMode::Deep === $this->mode) {
            return match ($this->phase) {
                'collecting_refs'       => 1,
                'building_css'          => 2,
                'scanning_files'        => 3,
                'analysing_uncertainty' => 4,
                'finalising', 'complete' => 5,
                default                 => 0,
            };
        }

        return match ($this->phase) {
            'collecting_refs'        => 1,
            'scanning_files'         => 2,
            'finalising', 'complete' => 3,
            default                  => 0,
        };
    }

    /** Total number of named phases for progress display. */
    public function totalPhases(): int
    {
        return ScanMode::Deep === $this->mode ? 5 : 3;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'mode'               => $this->mode->value,
            'phase'              => $this->phase,
            'processedItems'     => $this->processedItems,
            'totalItems'         => $this->totalItems,
            'operator'           => $this->operator,
            'startedAt'          => $this->startedAt,
            'error'              => $this->error,
            'savedScanId'        => $this->savedScanId,
            'evidenceMap'        => $this->evidenceMap,
            'evidenceTotals'     => $this->evidenceTotals,
            'allItems'           => $this->allItems,
            'sourceFiles'        => $this->sourceFiles,
            'basenameIndex'      => $this->basenameIndex,
            'partialIndex'       => $this->partialIndex,
            'candidatePaths'     => $this->candidatePaths,
            'rawReasons'         => $this->rawReasons,
            'uncertaintyMap'     => $this->uncertaintyMap,
            'skippedSourceFiles' => $this->skippedSourceFiles,
            'skippedSourceBytes' => $this->skippedSourceBytes,
            'batchOffset'        => $this->batchOffset,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id:                 (string) ($data['id'] ?? ''),
            mode:               ScanMode::tryFrom((string) ($data['mode'] ?? '')) ?? ScanMode::Normal,
            phase:              (string) ($data['phase'] ?? 'collecting_refs'),
            processedItems:     (int) ($data['processedItems'] ?? 0),
            totalItems:         (int) ($data['totalItems'] ?? 0),
            operator:           (string) ($data['operator'] ?? ''),
            startedAt:          (string) ($data['startedAt'] ?? ''),
            error:              isset($data['error']) && \is_string($data['error']) ? $data['error'] : null,
            savedScanId:        isset($data['savedScanId']) ? (int) $data['savedScanId'] : null,
            evidenceMap:        \is_array($data['evidenceMap'] ?? null)    ? $data['evidenceMap']    : [],
            evidenceTotals:     \is_array($data['evidenceTotals'] ?? null) ? $data['evidenceTotals'] : [],
            allItems:           \is_array($data['allItems'] ?? null)       ? $data['allItems']       : [],
            sourceFiles:        \is_array($data['sourceFiles'] ?? null)    ? $data['sourceFiles']    : [],
            basenameIndex:      \is_array($data['basenameIndex'] ?? null)  ? $data['basenameIndex']  : [],
            partialIndex:       \is_array($data['partialIndex'] ?? null)   ? $data['partialIndex']   : [],
            candidatePaths:     \is_array($data['candidatePaths'] ?? null) ? $data['candidatePaths'] : [],
            rawReasons:         \is_array($data['rawReasons'] ?? null)     ? $data['rawReasons']     : [],
            uncertaintyMap:     \is_array($data['uncertaintyMap'] ?? null) ? $data['uncertaintyMap'] : [],
            skippedSourceFiles: (int) ($data['skippedSourceFiles'] ?? 0),
            skippedSourceBytes: (int) ($data['skippedSourceBytes'] ?? 0),
            batchOffset:        (int) ($data['batchOffset'] ?? 0),
        );
    }

    private function batchProgress(float $phaseStart, float $phaseEnd): float
    {
        if ($this->totalItems <= 0) {
            return $phaseStart;
        }

        $fraction = min(1.0, $this->processedItems / $this->totalItems);

        return $phaseStart + $fraction * ($phaseEnd - $phaseStart);
    }
}
