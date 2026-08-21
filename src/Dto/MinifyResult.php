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

namespace Vtinnovations\FileInspector\Dto;

/**
 * The outcome of a {@see \Vtinnovations\FileInspector\Service\MinifyService::minifyFiles()} call.
 *
 * Counts always satisfy: minifiedCount + skippedCount + failedCount === processedCount.
 * 'skipped' means the file was already minimal (the minifier produced no smaller output) and was
 * left untouched on disk — never backed up, never rewritten. 'batchId' ties this result to both
 * the entries in var/log/file_inspector/minify.log and any backups under var/fi_minify_backups/.
 */
final readonly class MinifyResult
{
    /**
     * @param array<string, string> $errors Relative path → error message for each failed minify.
     */
    public function __construct(
        public int $processedCount,
        public int $minifiedCount,
        public int $skippedCount,
        public int $failedCount,
        public int $bytesBefore,
        public int $bytesAfter,
        public string $batchId,
        public array $errors = [],
    ) {
    }
}
