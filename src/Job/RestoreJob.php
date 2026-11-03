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
 * Mutable value object holding all state for an in-progress async restore job.
 *
 * Every property is a plain scalar or array so the job serialises cleanly to
 * JSON between AJAX ticks. Mirrors the DeleteJob pattern.
 *
 * Phases: restoring → complete
 *
 *   restoring  — BATCH_SIZE files per tick: move each file back from the bin
 *                and reinstating its DBAFS row.
 *   complete   — terminal: the job's counters hold the full result.
 *   failed     — terminal: set on unrecoverable errors.
 *
 * Conflict detection runs synchronously in the AJAX start handler BEFORE a
 * job is created. If conflicts exist, the handler returns them immediately
 * and no job is allocated — the existing conflict resolution UI handles
 * the rest.
 */
final class RestoreJob
{
    /**
     * @param string                     $id              32-char hex token, unguessable
     * @param string                     $phase           Current phase key
     * @param int                        $processedItems  Files processed so far
     * @param int                        $totalItems      Total files to restore
     * @param string                     $operator        Backend username that started the job
     * @param string                     $startedAt       ISO-8601 timestamp
     * @param list<int>                  $ids             Bin entry IDs to restore (consumed in batches)
     * @param int                        $restoredCount   Running total of files successfully restored
     * @param int                        $failedCount     Running total of files that could not be restored
     * @param int                        $skippedCount    Running total of files skipped (conflicts, etc.)
     * @param array<string, string>      $errors          path → error message for each failed restore
     * @param int                        $offset          Next index into $ids to process
     * @param string|null                $error           Set when phase === 'failed'
     */
    public function __construct(
        public readonly string $id,
        public string $phase,
        public int $processedItems,
        public int $totalItems,
        public string $operator,
        public string $startedAt,
        public array $ids = [],
        public int $restoredCount = 0,
        public int $failedCount = 0,
        public int $skippedCount = 0,
        public array $errors = [],
        public int $offset = 0,
        public ?string $error = null,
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
            'restoring' => $this->totalItems > 0
                ? 5.0 + 90.0 * min(1.0, $this->processedItems / $this->totalItems)
                : 5.0,
            'complete'  => 100.0,
            default     => 0.0,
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
            'restoring' => 'Restoring files',
            'complete'  => 'Complete',
            'failed'    => 'Failed',
            default     => $this->phase,
        };
    }

    /** 1-based phase number shown in the UI. */
    public function phaseNumber(): int
    {
        return match ($this->phase) {
            'restoring'  => 1,
            'complete'   => 1,
            default      => 0,
        };
    }

    /** Total number of named phases for progress display. */
    public function totalPhases(): int
    {
        return 1;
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
            'ids'            => $this->ids,
            'restoredCount'  => $this->restoredCount,
            'failedCount'    => $this->failedCount,
            'skippedCount'   => $this->skippedCount,
            'errors'         => $this->errors,
            'offset'         => $this->offset,
            'error'          => $this->error,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id:             (string) ($data['id'] ?? ''),
            phase:          (string) ($data['phase'] ?? 'restoring'),
            processedItems: (int) ($data['processedItems'] ?? 0),
            totalItems:     (int) ($data['totalItems'] ?? 0),
            operator:       (string) ($data['operator'] ?? ''),
            startedAt:      (string) ($data['startedAt'] ?? ''),
            ids:            \is_array($data['ids'] ?? null) ? array_map('intval', $data['ids']) : [],
            restoredCount:  (int) ($data['restoredCount'] ?? 0),
            failedCount:    (int) ($data['failedCount'] ?? 0),
            skippedCount:   (int) ($data['skippedCount'] ?? 0),
            errors:         \is_array($data['errors'] ?? null) ? $data['errors'] : [],
            offset:         (int) ($data['offset'] ?? 0),
            error:          isset($data['error']) && \is_string($data['error']) ? $data['error'] : null,
        );
    }
}
