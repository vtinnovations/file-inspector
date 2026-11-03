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

/**
 * Mutable value object holding all state for an in-progress async delete job.
 *
 * Every property is a plain scalar or array so the job serialises cleanly to
 * JSON between AJAX ticks. Mirrors the ScanJob pattern.
 *
 * Phases: validating → deleting → complete
 *
 *   validating — one tick: validate raw selection via CleanupService::buildSummary(),
 *                log batch_start, transition to deleting.
 *   deleting   — BATCH_SIZE files per tick: move each file into the recycle bin,
 *                purge DBAFS row, log individually.
 *   complete   — terminal: log batch_end. The job's counters hold the full result.
 *   failed     — terminal: set on unrecoverable errors.
 */
final class DeleteJob
{
    /**
     * @param string                              $id              32-char hex token, unguessable
     * @param string                              $phase           Current phase key
     * @param int                                 $processedItems  Files processed in current phase
     * @param int                                 $totalItems      Total files to process
     * @param string                              $operator        Backend username that started the job
     * @param string                              $startedAt       ISO-8601 timestamp
     * @param string                              $scanMode        ScanMode value for redirect after delete
     * @param array<string, string>               $rawSelection    fi_sel POST array (path → status), consumed in validating
     * @param list<array<string, mixed>>          $files           Validated file entries from buildSummary
     * @param string                              $batchId         Audit batch ID (set in validating, shared across all ticks)
     * @param int                                 $deletedCount    Running total of files successfully deleted
     * @param int                                 $failedCount     Running total of files that could not be deleted
     * @param int                                 $bytesFreed      Running total of bytes freed
     * @param array<string, string>               $errors          path → error message for each failed deletion
     * @param int                                 $batchOffset     Next file index to process
     * @param string|null                         $error           Set when phase === 'failed'
     */
    public function __construct(
        public readonly string $id,
        public string $phase,
        public int $processedItems,
        public int $totalItems,
        public string $operator,
        public string $startedAt,
        public string $scanMode,
        public array $rawSelection = [],
        public array $files = [],
        public string $batchId = '',
        public int $deletedCount = 0,
        public int $failedCount = 0,
        public int $bytesFreed = 0,
        public array $errors = [],
        public int $batchOffset = 0,
        public ?string $error = null,
        /** @var array<string, string> selected files kept because they are in use now: path => where */
        public array $inUse = [],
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
        return match ($this->phase) {
            'validating' => 5.0,
            'deleting'   => $this->totalItems > 0
                ? 5.0 + 90.0 * min(1.0, $this->processedItems / $this->totalItems)
                : 5.0,
            'complete'   => 100.0,
            default      => 0.0,
        };
    }

    /** Translation-key string for the current phase (resolved by JS from FI_LANG). */
    public function phaseKey(): string
    {
        return $this->phase;
    }

    /** English fallback label for the current phase. */
    public function phaseLabel(): string
    {
        return match ($this->phase) {
            'validating' => 'Validating selection',
            'deleting'   => 'Moving files to recycle bin',
            'complete'   => 'Complete',
            'failed'     => 'Failed',
            default      => $this->phase,
        };
    }

    /** 1-based phase number shown in the UI. */
    public function phaseNumber(): int
    {
        return match ($this->phase) {
            'validating'             => 1,
            'deleting'               => 2,
            'complete'               => 2,
            default                  => 0,
        };
    }

    /** Total number of named phases for progress display. */
    public function totalPhases(): int
    {
        return 2;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'phase'          => $this->phase,
            'processedItems' => $this->processedItems,
            'totalItems'     => $this->totalItems,
            'operator'       => $this->operator,
            'startedAt'      => $this->startedAt,
            'scanMode'       => $this->scanMode,
            'rawSelection'   => $this->rawSelection,
            'files'          => $this->files,
            'batchId'        => $this->batchId,
            'deletedCount'   => $this->deletedCount,
            'failedCount'    => $this->failedCount,
            'bytesFreed'     => $this->bytesFreed,
            'errors'         => $this->errors,
            'batchOffset'    => $this->batchOffset,
            'error'          => $this->error,
            'inUse'          => $this->inUse,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id:             (string) ($data['id'] ?? ''),
            phase:          (string) ($data['phase'] ?? 'validating'),
            processedItems: (int) ($data['processedItems'] ?? 0),
            totalItems:     (int) ($data['totalItems'] ?? 0),
            operator:       (string) ($data['operator'] ?? ''),
            startedAt:      (string) ($data['startedAt'] ?? ''),
            scanMode:       (string) ($data['scanMode'] ?? 'normal'),
            rawSelection:   \is_array($data['rawSelection'] ?? null) ? $data['rawSelection'] : [],
            files:          \is_array($data['files'] ?? null) ? $data['files'] : [],
            batchId:        (string) ($data['batchId'] ?? ''),
            deletedCount:   (int) ($data['deletedCount'] ?? 0),
            failedCount:    (int) ($data['failedCount'] ?? 0),
            bytesFreed:     (int) ($data['bytesFreed'] ?? 0),
            errors:         \is_array($data['errors'] ?? null) ? $data['errors'] : [],
            batchOffset:    (int) ($data['batchOffset'] ?? 0),
            error:          isset($data['error']) && \is_string($data['error']) ? $data['error'] : null,
            inUse:          \is_array($data['inUse'] ?? null) ? $data['inUse'] : [],
        );
    }
}
