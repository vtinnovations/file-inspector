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
 * One CSS/JS file found under the upload directory, as listed by
 * {@see \Vtinnovations\FileInspector\Service\MinifyService::listFiles()}.
 *
 * Unlike the unused-file scan, this list is not filtered by usage status — every .css/.js file is
 * included regardless of whether anything references it.
 */
final readonly class MinifiableFile
{
    /**
     * @param string $extension     'css' or 'js', lower-cased.
     * @param bool   $looksMinified True when the filename contains ".min." (e.g. "app.min.css") OR
     *                              this tool has minified — or confirmed minimal — this exact path
     *                              at its current size (see {@see \Vtinnovations\FileInspector\Service\MinifiedFileRegistry}).
     *                              The filename alone can't reflect a file just minified in place,
     *                              since minifying never renames it. Informational only — never a
     *                              hard exclusion, the checkbox always stays selectable.
     */
    public function __construct(
        public string $relativePath,
        public string $absolutePath,
        public int $size,
        public \DateTimeImmutable $modifiedAt,
        public string $extension,
        public bool $looksMinified,
    ) {
    }
}
