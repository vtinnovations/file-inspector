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
 * A single regular file discovered on disk while walking the upload directory.
 *
 * @see \Vtinnovations\FileInspector\Scanner\FileSystemScanner
 */
final readonly class FileSystemItem
{
    public function __construct(
        /** Path relative to the project root, e.g. "files/foo/bar.jpg". */
        public string $relativePath,
        public string $absolutePath,
        public int $size,
        public \DateTimeImmutable $modifiedAt,
    ) {
    }
}
