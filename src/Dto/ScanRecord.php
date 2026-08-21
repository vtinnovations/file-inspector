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
 * Summary row for one completed scan, as stored in tl_fi_scan.
 *
 * Full scan results (the list of ScanResult objects) are stored separately as
 * a JSON file at var/fi_scans/{id}.json and loaded on demand by ScanRepository.
 */
final readonly class ScanRecord
{
    public function __construct(
        public int $id,
        public ScanMode $mode,
        public \DateTimeImmutable $createdAt,
        public int $durationMs,
        public int $totalFiles,
        public int $referencedCount,
        public int $uncertainCount,
        public int $unreferencedCount,
        public int $unreferencedBytes,
        public string $operator,
        /** 'complete' | 'failed' | 'running' */
        public string $status,
        public int $skippedSourceFiles = 0,
        public int $skippedSourceBytes = 0,
    ) {
    }

    public function hasStoredResults(string $projectDir): bool
    {
        return file_exists($projectDir . '/var/fi_scans/' . $this->id . '.json');
    }
}
