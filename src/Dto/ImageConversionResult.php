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
 * The outcome of a {@see \Vtinnovations\FileInspector\Service\ImageOptimizationService::convertFiles()}
 * call.
 *
 * Counts always satisfy: convertedCount + skippedCount + failedCount === processedCount.
 * 'skipped' and 'failed' are kept separate because they mean different things to the operator:
 * a skip means a file already existed at the target path and was deliberately left alone (see
 * $collisions); a failure means the conversion itself broke (see $errors).
 */
final readonly class ImageConversionResult
{
    /**
     * @param array<string, string> $collisions Relative source path → the target path that already existed.
     * @param array<string, string> $errors     Relative source path → error message for each failed conversion.
     */
    public function __construct(
        public string $targetFormat,
        public int $processedCount,
        public int $convertedCount,
        public int $skippedCount,
        public int $failedCount,
        public int $bytesBefore,
        public int $bytesAfter,
        public string $batchId,
        public array $collisions = [],
        public array $errors = [],
    ) {
    }
}
