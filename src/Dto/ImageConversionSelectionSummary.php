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
 * Validated snapshot of a user's image-conversion selection.
 *
 * Built by {@see \Vtinnovations\FileInspector\Service\ImageOptimizationService::buildSelection()}
 * from raw POST input. Every file in the batch converts to the same $targetFormat — this bundle
 * deliberately offers one target per batch rather than a per-file format matrix.
 */
final readonly class ImageConversionSelectionSummary
{
    /**
     * @param string $targetFormat 'webp'|'avif'|'ico'.
     * @param list<array{path: string, absolutePath: string, size: int, extension: string, width: int|null, height: int|null}> $files
     */
    public function __construct(
        public string $targetFormat,
        public int $totalCount,
        public int $totalBytes,
        public array $files,
    ) {
    }
}
