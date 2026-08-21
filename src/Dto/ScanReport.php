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

use Vtinnovations\FileInspector\Enum\ScanMode;

/**
 * Aggregated result of a full scan run, ready to be rendered in the backend.
 *
 * The three counts are mutually exclusive and always satisfy:
 *   referencedCount + uncertainCount + unreferencedCount === totalFiles
 *
 * unreferencedBytes is the sum of sizes of all NO_REFERENCES_FOUND files,
 * shown to operators as "potential savings" before they decide to delete.
 *
 * skippedSourceFiles / skippedSourceBytes track source files that were skipped
 * during Deep Scan because they exceeded the configured size limit. Always 0
 * for Normal scans.
 */
final readonly class ScanReport
{
    /**
     * @param list<ScanResult> $results
     */
    public function __construct(
        public array $results,
        public int $totalFiles,
        public int $referencedCount,
        public int $uncertainCount,
        public int $unreferencedCount,
        public \DateTimeImmutable $scannedAt,
        public float $durationSeconds,
        public ScanMode $scanMode = ScanMode::Normal,
        public int $unreferencedBytes = 0,
        public int $skippedSourceFiles = 0,
        public int $skippedSourceBytes = 0,
    ) {
    }
}
