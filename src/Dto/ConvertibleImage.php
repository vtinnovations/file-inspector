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
 * One image file found under the upload directory, as listed by
 * {@see \Vtinnovations\FileInspector\Service\ImageOptimizationService::listFiles()}.
 */
final readonly class ConvertibleImage
{
    /**
     * @param string     $extension        Lower-cased source extension: jpg|jpeg|png|gif|webp|bmp|svg.
     * @param int|null   $width            Pixel width, or null when it can't be determined (always
     *                                     null for SVG — getimagesize() can't read vector dimensions,
     *                                     and guessing from a possibly-absent viewBox would be worse
     *                                     than an honest blank).
     * @param int|null   $height           Pixel height, same caveats as $width.
     * @param list<string> $availableTargets Target format codes ('webp'|'avif'|'ico') this file could
     *                                     convert to — every candidate target minus this file's own
     *                                     extension. Whether the environment actually supports a given
     *                                     target is a separate question, answered by
     *                                     {@see \Vtinnovations\FileInspector\Service\ImageCapabilities},
     *                                     not baked into this list.
     * @param list<string> $existingTargets Which of the candidate target paths already exist on disk
     *                                     next to this file, so the UI can grey out a collision before
     *                                     the operator even submits, instead of only reporting it after.
     */
    public function __construct(
        public string $relativePath,
        public string $absolutePath,
        public int $size,
        public \DateTimeImmutable $modifiedAt,
        public string $extension,
        public ?int $width,
        public ?int $height,
        public array $availableTargets,
        public array $existingTargets,
    ) {
    }
}
