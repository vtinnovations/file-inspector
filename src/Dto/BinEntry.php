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
 * A single recycle-bin entry: one deleted file that can be restored.
 *
 * Mirrors a tl_fi_bin row, minus the heavy {@code file_row} snapshot which is
 * only needed at restore time and is loaded separately by the store.
 */
final readonly class BinEntry
{
    public function __construct(
        public int $id,
        public string $path,
        public string $name,
        public string $extension,
        public int $size,
        public string $hash,
        public string $uuid,
        public int $deletedAt,
        public string $operator,
        public int $scanId,
        public string $originalStatus,
        public string $status,
        /** Whether the archived bytes are still present in var/fi_bin/. */
        public bool $bytesPresent = true,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row, bool $bytesPresent = true): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['path'] ?? ''),
            (string) ($row['name'] ?? ''),
            (string) ($row['extension'] ?? ''),
            (int) ($row['size'] ?? 0),
            (string) ($row['hash'] ?? ''),
            (string) ($row['uuid'] ?? ''),
            (int) ($row['deleted_at'] ?? 0),
            (string) ($row['operator'] ?? ''),
            (int) ($row['scan_id'] ?? 0),
            (string) ($row['original_status'] ?? ''),
            (string) ($row['status'] ?? 'pending'),
            $bytesPresent,
        );
    }
}
