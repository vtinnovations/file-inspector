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
 * File-based persistence for async delete jobs.
 *
 * Each job is stored as a JSON file in var/fi_delete_jobs/{id}.json.
 * Follows the same locking pattern as {@see ScanJobStore}: flock() on the
 * file handle within a tick, and a running.lock file to prevent concurrent
 * delete operations.
 *
 * Delete jobs are independent of scan jobs — both can exist, but only one
 * delete job can run at a time.
 */
final class DeleteJobStore
{
    private const JOBS_DIR         = 'var/fi_delete_jobs';
    private const LOCK_FILENAME    = 'running.lock';
    private const MAX_JOB_AGE_SEC  = 7200;   // 2 hours
    private const MAX_LOCK_AGE_SEC = 1800;   // 30 min — stale-lock threshold

    public function __construct(private readonly string $projectDir)
    {
    }

    /** Allocate a new delete job (not yet saved or locked). */
    public function create(string $operator, string $scanMode): DeleteJob
    {
        return new DeleteJob(
            id:             bin2hex(random_bytes(16)),
            phase:          'validating',
            processedItems: 0,
            totalItems:     0,
            operator:       $operator,
            startedAt:      (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            scanMode:       $scanMode,
        );
    }

    /**
     * Persist the job state to disk with an exclusive lock.
     *
     * @throws \RuntimeException if the file cannot be opened.
     */
    public function save(DeleteJob $job): void
    {
        $dir  = $this->ensureDir();
        $path = $dir . '/' . $this->safeId($job->id) . '.json';

        $fp = @fopen($path, 'c');

        if (false === $fp) {
            throw new \RuntimeException('DeleteJobStore: cannot open job file ' . $path);
        }

        try {
            flock($fp, \LOCK_EX);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($job->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
        } finally {
            flock($fp, \LOCK_UN);
            fclose($fp);
        }

        $this->refreshLock($job->id);
    }

    /**
     * Saving happens after every progress step, so a job that is still working keeps its
     * lock fresh. Without this a run longer than the stale-lock age looks abandoned, and a
     * second run could start alongside it.
     */
    private function refreshLock(string $jobId): void
    {
        $lockPath = $this->lockPath();

        if (is_file($lockPath) && trim((string) @file_get_contents($lockPath)) === $jobId) {
            @touch($lockPath);
        }
    }

    /**
     * Load a job by ID. Returns null if the file does not exist or is unreadable.
     */
    public function load(string $jobId): ?DeleteJob
    {
        $path = $this->jobPath($jobId);

        if (!file_exists($path)) {
            return null;
        }

        $fp = @fopen($path, 'r');

        if (false === $fp) {
            return null;
        }

        try {
            flock($fp, \LOCK_SH);
            $content = stream_get_contents($fp);
        } finally {
            flock($fp, \LOCK_UN);
            fclose($fp);
        }

        if (false === $content || '' === $content) {
            return null;
        }

        try {
            $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

            return \is_array($data) ? DeleteJob::fromArray($data) : null;
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Attempt to acquire the global delete lock for $jobId.
     *
     * Returns false if a different job is already holding the lock and it is
     * not yet stale. The same job re-acquiring its own lock is always allowed.
     */
    public function acquireLock(string $jobId): bool
    {
        $lockPath = $this->lockPath();

        if (file_exists($lockPath)) {
            $mtime   = @filemtime($lockPath);
            $current = (string) @file_get_contents($lockPath);

            $isStale = (false !== $mtime) && ((time() - $mtime) > self::MAX_LOCK_AGE_SEC);

            if ($isStale) {
                @unlink($lockPath);
            } elseif (trim($current) !== $jobId) {
                return false;
            }
        }

        return false !== @file_put_contents($lockPath, $jobId);
    }

    /** Release the lock only if it belongs to $jobId. */
    public function releaseLock(string $jobId): void
    {
        $lockPath = $this->lockPath();

        if (!file_exists($lockPath)) {
            return;
        }

        $current = (string) @file_get_contents($lockPath);

        if (trim($current) === $jobId) {
            @unlink($lockPath);
        }
    }

    /**
     * Return the job ID currently holding the lock, or null if the lock is
     * absent or stale.
     */
    public function getRunningJobId(): ?string
    {
        $lockPath = $this->lockPath();

        if (!file_exists($lockPath)) {
            return null;
        }

        $mtime = @filemtime($lockPath);

        if (false !== $mtime && (time() - $mtime) > self::MAX_LOCK_AGE_SEC) {
            @unlink($lockPath);

            return null;
        }

        $content = (string) @file_get_contents($lockPath);
        $id      = trim($content);

        return '' !== $id ? $id : null;
    }

    /** Delete the job file and release its lock (if held). */
    public function delete(string $jobId): void
    {
        $path = $this->jobPath($jobId);

        if (file_exists($path)) {
            @unlink($path);
        }

        $this->releaseLock($jobId);
    }

    /**
     * Remove job files older than MAX_JOB_AGE_SEC.
     */
    public function purgeStale(): void
    {
        $dir = $this->projectDir . '/' . self::JOBS_DIR;

        if (!is_dir($dir)) {
            return;
        }

        $cutoff = time() - self::MAX_JOB_AGE_SEC;

        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $mtime = @filemtime($file);

            if (false !== $mtime && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function ensureDir(): string
    {
        $dir = $this->projectDir . '/' . self::JOBS_DIR;

        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        return $dir;
    }

    private function jobPath(string $jobId): string
    {
        return $this->projectDir . '/' . self::JOBS_DIR . '/' . $this->safeId($jobId) . '.json';
    }

    private function lockPath(): string
    {
        $this->ensureDir();

        return $this->projectDir . '/' . self::JOBS_DIR . '/' . self::LOCK_FILENAME;
    }

    /** Strip any non-hex characters to prevent path traversal via a crafted job ID. */
    private function safeId(string $jobId): string
    {
        return preg_replace('/[^a-f0-9]/i', '', $jobId);
    }
}
