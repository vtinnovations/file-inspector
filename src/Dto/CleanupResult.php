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
 * The outcome of a {@see \Vtinnovations\FileInspector\Service\CleanupService::deleteFiles()} call.
 *
 * Counts are always non-negative and satisfy:
 *   deletedCount + failedCount === total files passed in
 */
final readonly class CleanupResult
{
    /**
     * @param array<string, string> $errors  Relative path → error message for each failed deletion.
     */
    public function __construct(
        public int $deletedCount,
        public int $failedCount,
        public int $totalBytesFreed,
        public array $errors = [],
    ) {
    }
}
