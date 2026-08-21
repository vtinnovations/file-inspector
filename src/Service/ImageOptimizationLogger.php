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
 * Structured audit log for all image-conversion activity.
 *
 * Log location: {project_dir}/var/log/file_inspector/image_optimization.log
 *
 * Format: newline-delimited JSON (JSONL). Each line is a self-contained JSON object.
 * A batch of conversions produces the following sequence of entries:
 *
 *   {"time":"…","action":"batch_start","batch":"…","operator":"…","file_count":N,"target":"webp"}
 *   {"time":"…","action":"converted",  "batch":"…","path":"…","target_path":"…","size_before":N,"size_after":N}
 *   {"time":"…","action":"skipped",    "batch":"…","path":"…","reason":"…"}   // target already existed
 *   {"time":"…","action":"failed",     "batch":"…","path":"…","reason":"…"}   // if any
 *   {"time":"…","action":"batch_end",  "batch":"…","converted":N,"skipped":N,"failed":N,"bytes_before":N,"bytes_after":N}
 *
 * Directory creation is attempted lazily. If the log directory cannot be created (e.g. permission
 * denied on the deployment), log writes fail silently so that they never break the conversion flow.
 */
final class ImageOptimizationLogger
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

        $this->logFile = $logDir . \DIRECTORY_SEPARATOR . 'image_optimization.log';
    }

    public function logBatchStart(string $batchId, string $operator, int $fileCount, string $targetFormat): void
    {
        $this->write([
            'action'     => 'batch_start',
            'batch'      => $batchId,
            'operator'   => $operator,
            'file_count' => $fileCount,
            'target'     => $targetFormat,
        ]);
    }

    public function logConverted(string $batchId, string $path, string $targetPath, int $sizeBefore, int $sizeAfter): void
    {
        $this->write([
            'action'      => 'converted',
            'batch'       => $batchId,
            'path'        => $path,
            'target_path' => $targetPath,
            'size_before' => $sizeBefore,
            'size_after'  => $sizeAfter,
        ]);
    }

    public function logSkipped(string $batchId, string $path, string $reason): void
    {
        $this->write([
            'action' => 'skipped',
            'batch'  => $batchId,
            'path'   => $path,
            'reason' => $reason,
        ]);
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

    public function logBatchEnd(string $batchId, int $converted, int $skipped, int $failed, int $bytesBefore, int $bytesAfter): void
    {
        $this->write([
            'action'       => 'batch_end',
            'batch'        => $batchId,
            'converted'    => $converted,
            'skipped'      => $skipped,
            'failed'       => $failed,
            'bytes_before' => $bytesBefore,
            'bytes_after'  => $bytesAfter,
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
