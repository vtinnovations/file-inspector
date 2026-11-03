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
use Vtinnovations\FileInspector\Service\CleanupService;
use Vtinnovations\FileInspector\Service\EntitlementPolicy;
use Vtinnovations\FileInspector\Service\InUseGuard;

/**
 * Advances an async delete job by exactly one batch and returns the updated job.
 *
 * Each call to tick() is short enough to complete well within a PHP timeout:
 *   validating — one tick (filesystem validation of every submitted path)
 *   deleting   — BATCH_SIZE files per tick (move to bin + purge DBAFS row each)
 *
 * The caller (FileInspectorModule AJAX handler) is responsible for
 * saving the updated job and releasing the lock when the job reaches
 * 'complete' or 'failed'.
 */
final class DeleteJobRunner
{
    /** Files moved to the recycle bin per AJAX tick. */
    private const BATCH_SIZE = 50;

    public function __construct(
        private readonly CleanupService $cleanup,
        private readonly EntitlementPolicy $policy,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?InUseGuard $inUseGuard = null,
    ) {
    }

    /**
     * Process one batch for the current phase and return the mutated job.
     *
     * Callers must save the returned job after each call; the input $job
     * is mutated in-place and returned for convenience (no copies).
     */
    public function tick(DeleteJob $job): DeleteJob
    {
        $this->policy->mustAllow(EntitlementPolicy::CLEANUP);

        return match ($job->phase) {
            'validating' => $this->tickValidating($job),
            'deleting'   => $this->tickDeleting($job),
            default      => $job,
        };
    }

    // ── Phase: validating ────────────────────────────────────────────────────

    /**
     * One tick: validate every submitted path and build the file list.
     *
     * Calls CleanupService::buildSummary() with no batch cap so that all
     * selected files are accepted, then drops files that are in use right now. Generates the audit batch ID and logs
     * batch_start, then transitions to 'deleting'.
     */
    private function tickValidating(DeleteJob $job): DeleteJob
    {
        $this->logger?->info(sprintf(
            'File Inspector: async delete started — %d file(s) submitted (operator: %s).',
            \count($job->rawSelection),
            $job->operator,
        ));

        ['summary' => $summary, 'invalidPaths' => $invalid] = $this->cleanup->buildSummary(
            $job->rawSelection,
            null, // no cap — the AJAX flow handles arbitrarily large selections
        );

        // The results page may be stale: never delete a file that is referenced right now.
        if (null !== $this->inUseGuard) {
            [$summary, $job->inUse] = $this->inUseGuard->withoutFilesInUse($summary);
        }

        if (0 === $summary->totalCount) {
            $job->phase = 'complete';
            $job->error = null;

            return $job;
        }

        $batchId = $this->cleanup->generateBatchId();

        // Log the batch boundary once; individual deletions are logged per-file
        // inside deleteFileSlice(), and batch_end is logged when the job completes.
        $this->cleanup->getDeletionLogger()->logBatchStart(
            $batchId,
            $job->operator,
            $summary->totalCount,
            $summary->totalBytes,
        );

        $job->files          = $summary->files;
        $job->batchId        = $batchId;
        $job->totalItems     = $summary->totalCount;
        $job->processedItems = 0;
        $job->batchOffset    = 0;
        $job->rawSelection   = []; // free memory — no longer needed
        $job->phase          = 'deleting';

        return $job;
    }

    // ── Phase: deleting ──────────────────────────────────────────────────────

    /**
     * One tick: move BATCH_SIZE files into the recycle bin and purge their
     * DBAFS rows. Updates the running counters on the job.
     */
    private function tickDeleting(DeleteJob $job): DeleteJob
    {
        $offset = $job->batchOffset;
        $slice  = \array_slice($job->files, $offset, self::BATCH_SIZE);

        if ([] === $slice) {
            return $this->finish($job);
        }

        $result = $this->cleanup->deleteFileSlice($slice, $job->batchId, $job->operator);

        $job->deletedCount   += $result->deletedCount;
        $job->failedCount    += $result->failedCount;
        $job->bytesFreed     += $result->totalBytesFreed;
        $job->batchOffset    += \count($slice);
        $job->processedItems  = $job->batchOffset;

        foreach ($result->errors as $path => $msg) {
            $job->errors[$path] = $msg;
        }

        // All files processed?
        if ($job->batchOffset >= \count($job->files)) {
            return $this->finish($job);
        }

        return $job;
    }

    // ── Completion ───────────────────────────────────────────────────────────

    private function finish(DeleteJob $job): DeleteJob
    {
        // Log the closing boundary of the audit batch.
        if ('' !== $job->batchId) {
            $this->cleanup->getDeletionLogger()->logBatchEnd(
                $job->batchId,
                $job->deletedCount,
                $job->failedCount,
                $job->bytesFreed,
            );
        }

        $this->logger?->info(sprintf(
            'File Inspector: async delete completed — %s file(s) deleted, %s failed, %s bytes freed (operator: %s).',
            number_format($job->deletedCount),
            number_format($job->failedCount),
            number_format($job->bytesFreed),
            $job->operator,
        ));

        $job->files = []; // free serialised memory
        $job->phase = 'complete';

        return $job;
    }
}
