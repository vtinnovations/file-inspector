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
 * Validated snapshot of a user's minify selection.
 *
 * Built by {@see \Vtinnovations\FileInspector\Service\MinifyService::buildSelection()} from raw POST
 * input. Only paths that pass the upload-directory containment check, exist on disk as regular
 * files, are not symlinks, and have a .css/.js extension survive into $files.
 */
final readonly class MinifySelectionSummary
{
    /**
     * @param list<array{path: string, absolutePath: string, size: int, extension: string}> $files
     */
    public function __construct(
        public int $totalCount,
        public int $totalBytes,
        public array $files,
    ) {
    }
}
