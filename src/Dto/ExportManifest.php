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
 * Manifest describing a set of files selected for export before deletion.
 *
 * A manifest JSON file is stored alongside the ZIP archive to enable:
 *   - Re-inspection of what was exported and why.
 *   - Audit trails correlated with the originating scan ID.
 *
 * The recovery path for a deleted file is the recycle bin (see BinStore), not
 * this export; the export is an off-server copy the operator downloads.
 */
final readonly class ExportManifest
{
    /**
     * @param list<string> $files Relative paths inside the upload directory (e.g. "files/images/logo.svg").
     */
    public function __construct(
        public \DateTimeImmutable $createdAt,
        /** ID of the scan that identified these files (0 when created outside a saved scan context). */
        public int $scanId,
        public array $files,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
            'scanId'    => $this->scanId,
            'files'     => $this->files,
        ];
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT,
        );
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            new \DateTimeImmutable((string) ($data['createdAt'] ?? 'now')),
            (int) ($data['scanId'] ?? 0),
            array_values(array_filter((array) ($data['files'] ?? []), 'is_string')),
        );
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        return self::fromArray(\is_array($data) ? $data : []);
    }
}
