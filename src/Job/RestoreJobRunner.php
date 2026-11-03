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
use Vtinnovations\FileInspector\Service\BinStore;

/**
 * Advances an async restore job by exactly one batch and returns the updated job.
 *
 * Each call to tick() is short enough to complete well within a PHP timeout:
 *   restoring — BATCH_SIZE files per tick (move from bin + reinstate DBAFS row each)
 *
 * Conflict detection runs synchronously in the AJAX start handler BEFORE a
 * job is created. By the time the runner runs, all IDs are conflict-free.
 *
 * The caller (FileInspectorModule AJAX handler) is responsible for
 * saving the updated job and releasing the lock when the job reaches
 * 'complete' or 'failed'.
 */
final class RestoreJobRunner
{
    /** Files restored per AJAX tick. */
    private const BATCH_SIZE = 50;

    public function __construct(
        private readonly BinStore $bin,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Process one batch and return the mutated job.
     *
     * Callers must save the returned job after each call; the input $job
     * is mutated in-place and returned for convenience (no copies).
     */
    public function tick(RestoreJob $job): RestoreJob
    {
        if ('restoring' !== $job->phase) {
            return $job;
        }

        return $this->tickRestoring($job);
    }

    // ── Phase: restoring ────────────────────────────────────────────────────

    private function tickRestoring(RestoreJob $job): RestoreJob
    {
        $offset = $job->offset;
        $slice  = \array_slice($job->ids, $offset, self::BATCH_SIZE);

        if ([] === $slice) {
            return $this->finish($job);
        }

        $result = $this->bin->restore($slice);

        $job->restoredCount  += $result->restoredCount;
        $job->failedCount    += $result->failedCount;
        $job->skippedCount   += $result->skippedCount;
        $job->offset         += \count($slice);
        $job->processedItems  = $job->offset;

        foreach ($result->errors as $path => $msg) {
            $job->errors[$path] = $msg;
        }

        // All IDs processed?
        if ($job->offset >= \count($job->ids)) {
            return $this->finish($job);
        }

        return $job;
    }

    // ── Completion ───────────────────────────────────────────────────────────

    private function finish(RestoreJob $job): RestoreJob
    {
        $this->logger?->info(sprintf(
            'File Inspector: async restore completed — %s file(s) restored, %s failed, %s skipped (operator: %s).',
            number_format($job->restoredCount),
            number_format($job->failedCount),
            number_format($job->skippedCount),
            $job->operator,
        ));

        $job->ids   = []; // free serialised memory
        $job->phase = 'complete';

        return $job;
    }
}
