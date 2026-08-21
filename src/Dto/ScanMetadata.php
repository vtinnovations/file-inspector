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
 * Immutable snapshot of the scan configuration at the moment a scan was started.
 *
 * Stored as JSON in the metadata_json column of tl_fi_scan so that historical
 * scans can be understood correctly even if the active configuration has changed.
 */
final readonly class ScanMetadata
{
    /**
     * @param string[] $ignoredFolderSuffixes Upload-relative folder names excluded from the scan.
     * @param string[] $ignoredExtensions      Lowercase extensions excluded from the scan.
     * @param int      $maxSourceFileSizeBytes Maximum source-file size for Deep Scan (0 for Normal).
     */
    public function __construct(
        public ScanMode $mode,
        public array $ignoredFolderSuffixes,
        public array $ignoredExtensions,
        public int $maxSourceFileSizeBytes,
        public \DateTimeImmutable $startedAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'mode'                   => $this->mode->value,
            'ignoredFolderSuffixes'  => $this->ignoredFolderSuffixes,
            'ignoredExtensions'      => $this->ignoredExtensions,
            'maxSourceFileSizeBytes' => $this->maxSourceFileSizeBytes,
            'startedAt'              => $this->startedAt->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            ScanMode::tryFrom((string) ($data['mode'] ?? '')) ?? ScanMode::Normal,
            array_values(array_filter((array) ($data['ignoredFolderSuffixes'] ?? []), 'is_string')),
            array_values(array_filter((array) ($data['ignoredExtensions'] ?? []), 'is_string')),
            (int) ($data['maxSourceFileSizeBytes'] ?? 0),
            new \DateTimeImmutable((string) ($data['startedAt'] ?? 'now')),
        );
    }
}
