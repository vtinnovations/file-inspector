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
 * The outcome of a {@see \Vtinnovations\FileInspector\Service\BinStore::restore()} call.
 *
 * Counts satisfy: restoredCount + skippedCount + failedCount === entries processed.
 */
final readonly class RestoreResult
{
    /**
     * @param array<string, string> $errors Relative path → error message for each failed restore.
     */
    public function __construct(
        public int $restoredCount,
        public int $skippedCount,
        public int $failedCount,
        public array $errors = [],
    ) {
    }
}
