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

namespace Vtinnovations\FileInspector\Service;

/**
 * Structured audit log for all file-deletion activity performed by the cleanup tools.
 *
 * Log location: {project_dir}/var/log/file_inspector/deletions.log
 *
 * Format: newline-delimited JSON (JSONL). Each line is a self-contained JSON object.
 * A batch of deletions produces the following sequence of entries:
 *
 *   {"time":"…","action":"batch_start","batch":"…","operator":"…","file_count":N,"total_bytes":N}
 *   {"time":"…","action":"deleted",    "batch":"…","path":"…","size":N,"uuid":"…"}
 *   {"time":"…","action":"failed",     "batch":"…","path":"…","reason":"…"}   // if any
 *   {"time":"…","action":"batch_end",  "batch":"…","deleted":N,"failed":N,"bytes_freed":N}
 *
 * This format can be ingested by log aggregators (Loki, Elastic, etc.) and is trivially
 * parseable with `json_decode()` for a future admin log viewer.
 *
 * Directory creation is attempted lazily. If the log directory cannot be created (e.g. permission
 * denied on the deployment), log writes fail silently so that they never break the deletion flow.
 */
final class DeletionLogger
{
    private readonly string $logFile;

    public function __construct(string $projectDir)
    {
        $logDir = $projectDir
            . \DIRECTORY_SEPARATOR . 'var'
            . \DIRECTORY_SEPARATOR . 'log'
            . \DIRECTORY_SEPARATOR . 'file_inspector';

        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }

        $this->logFile = $logDir . \DIRECTORY_SEPARATOR . 'deletions.log';
    }

    public function logBatchStart(string $batchId, string $operator, int $fileCount, int $totalBytes): void
    {
        $this->write([
            'action'      => 'batch_start',
            'batch'       => $batchId,
            'operator'    => $operator,
            'file_count'  => $fileCount,
            'total_bytes' => $totalBytes,
        ]);
    }

    public function logDeleted(string $batchId, string $path, int $size, ?string $uuid, string $note = ''): void
    {
        $entry = [
            'action' => 'deleted',
            'batch'  => $batchId,
            'path'   => $path,
            'size'   => $size,
            'uuid'   => $uuid,
        ];

        if ('' !== $note) {
            $entry['note'] = $note;
        }

        $this->write($entry);
    }

    public function logFailed(string $batchId, string $path, string $reason): void
    {
        $this->write([
            'action' => 'failed',
            'batch'  => $batchId,
            'path'   => $path,
            'reason' => $reason,
        ]);
    }

    public function logBatchEnd(string $batchId, int $deleted, int $failed, int $bytesFreed): void
    {
        $this->write([
            'action'      => 'batch_end',
            'batch'       => $batchId,
            'deleted'     => $deleted,
            'failed'      => $failed,
            'bytes_freed' => $bytesFreed,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function write(array $data): void
    {
        $logDir = \dirname($this->logFile);

        if (!is_dir($logDir)) {
            return; // Directory could not be created; skip silently.
        }

        $data['time'] = (new \DateTimeImmutable())->format(\DATE_ATOM);
        $line = json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n";

        @file_put_contents($this->logFile, $line, \FILE_APPEND | \LOCK_EX);
    }
}
