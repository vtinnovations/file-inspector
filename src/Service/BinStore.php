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

namespace Vtinnovations\FileInspector\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Vtinnovations\FileInspector\Dto\BinEntry;
use Vtinnovations\FileInspector\Dto\RestoreResult;

/**
 * The recycle bin.
 *
 * When the cleanup tools delete a file, its bytes are moved into var/fi_bin/
 * (never unlinked) and a tl_fi_bin row records everything needed to bring it
 * back exactly as it was — including a JSON snapshot of the original tl_files row
 * (see {@see DbafsGateway}). Restoring returns the file to its original path and
 * reinstates the original DBAFS row so every content reference resolves again.
 *
 * Entries never expire automatically; operators empty the bin themselves.
 *
 * Restore is deliberately NOT gated behind the paid cleanup entitlement: a user
 * must always be able to recover their own files, even if the licence lapses.
 *
 * Conflicts (a file already occupying the original path, or the original uuid
 * reappearing) are surfaced to the caller so the UI can offer an OS-style
 * replace/skip choice; a {@code replace} decision overwrites, {@code skip} leaves
 * the entry untouched.
 */
final class BinStore
{
    private const TOKEN_BYTES = 16;

    /** original_status of a file that a "replace" restore moved aside. */
    public const STATUS_REPLACED = 'REPLACED';

    public function __construct(
        private readonly Connection $connection,
        private readonly DbafsGateway $dbafs,
        private readonly string $projectDir,
        private readonly string $uploadPath,
    ) {
    }

    /**
     * Move a file's bytes into the bin and record the row needed to restore it.
     *
     * @param array<string, string|null> $snapshot Full tl_files row (see {@see DbafsGateway::snapshot()}).
     *
     * @return int The new tl_fi_bin row id.
     *
     * @throws \RuntimeException if the bytes cannot be moved into the bin.
     */
    public function enqueue(
        array $snapshot,
        string $absPath,
        string $relativePath,
        int $size,
        string $batch,
        string $operator,
        int $scanId,
        string $originalStatus,
    ): int {
        $dir = $this->dir();

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create the recycle-bin storage directory.');
        }

        $token   = bin2hex(random_bytes(self::TOKEN_BYTES));
        $binFile = $dir . \DIRECTORY_SEPARATOR . $token;

        if (!$this->moveFile($absPath, $binFile)) {
            throw new \RuntimeException('Could not move the file into the recycle bin.');
        }

        $uuidHex = (string) ($snapshot['uuid'] ?? '');
        $now     = time();

        $data = [
            'tstamp'          => $now,
            'deleted_at'      => $now,
            'operator'        => $operator,
            'batch'           => $batch,
            'scan_id'         => $scanId,
            'path'            => $relativePath,
            'name'            => (string) ($snapshot['name'] ?? basename($relativePath)),
            'extension'       => (string) ($snapshot['extension'] ?? pathinfo($relativePath, \PATHINFO_EXTENSION)),
            'size'            => $size,
            'hash'            => (string) ($snapshot['hash'] ?? ''),
            'uuid'            => $this->formatUuid($uuidHex),
            'file_row'        => json_encode($snapshot, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE),
            'bin_path'        => $token,
            'status'          => 'pending',
            'original_status' => $originalStatus,
        ];

        try {
            $this->connection->insert('tl_fi_bin', $data);
        } catch (\Throwable $e) {
            // Roll the bytes back to their original location so the caller can
            // treat this as a plain deletion failure and leave the file in place.
            $this->moveFile($binFile, $absPath);
            throw new \RuntimeException('Could not record the recycle-bin entry.', 0, $e);
        }

        return (int) $this->connection->lastInsertId();
    }

    /**
     * List pending (recoverable) bin entries, newest deletion first.
     *
     * @return list<BinEntry>
     */
    public function list(int $limit = 200, int $offset = 0): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM tl_fi_bin WHERE status = ? ORDER BY deleted_at DESC, id DESC LIMIT ? OFFSET ?',
            ['pending', max(1, $limit), max(0, $offset)],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER],
        );

        return array_map(
            fn (array $row): BinEntry => BinEntry::fromRow($row, $this->bytesPresent($row)),
            $rows,
        );
    }

    /** Number of pending entries in the bin. */
    public function count(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM tl_fi_bin WHERE status = ?',
            ['pending'],
        );
    }

    public function get(int $id): ?BinEntry
    {
        $row = $this->fetchRow($id);

        return null === $row ? null : BinEntry::fromRow($row, $this->bytesPresent($row));
    }

    /**
     * Given a set of entry ids, return those whose restore would collide with
     * something currently present (a file at the original path, or the original
     * uuid already registered).
     *
     * @param list<int> $ids
     *
     * @return list<BinEntry>
     */
    public function detectConflicts(array $ids): array
    {
        $conflicts = [];

        foreach ($ids as $id) {
            $row = $this->fetchRow((int) $id);

            if (null === $row || 'pending' !== $row['status']) {
                continue;
            }

            if ($this->hasConflict($row)) {
                $conflicts[] = BinEntry::fromRow($row, $this->bytesPresent($row));
            }
        }

        return $conflicts;
    }

    /**
     * Restore a set of entries.
     *
     * @param list<int>             $ids
     * @param array<int, string>    $decisions Entry id => 'replace' | 'skip' for conflicting entries.
     *                                         Missing entries default to 'skip' when they conflict.
     * @param string                $operator  Recorded on the bin entry of any file a 'replace' displaces.
     */
    public function restore(array $ids, array $decisions = [], string $operator = 'system'): RestoreResult
    {
        $restored = 0;
        $skipped  = 0;
        $failed   = 0;
        $errors   = [];

        foreach ($ids as $id) {
            $id  = (int) $id;
            $row = $this->fetchRow($id);

            if (null === $row || 'pending' !== $row['status']) {
                continue;
            }

            $relativePath = (string) $row['path'];
            $targetAbs    = $this->resolveTarget($relativePath);

            if (null === $targetAbs) {
                ++$failed;
                $errors[$relativePath] = 'Unsafe or invalid restore path.';
                continue;
            }

            $binFile = $this->dir() . \DIRECTORY_SEPARATOR . (string) $row['bin_path'];

            if (!is_file($binFile)) {
                ++$failed;
                $errors[$relativePath] = 'Archived file bytes are missing from the bin.';
                continue;
            }

            $conflict = $this->hasConflict($row);

            if ($conflict) {
                $decision = $decisions[$id] ?? 'skip';

                if ('replace' !== $decision) {
                    ++$skipped;
                    continue;
                }
            }

            try {
                $this->performRestore($row, $binFile, $targetAbs, $conflict, $operator);
                ++$restored;
            } catch (\Throwable $e) {
                ++$failed;
                $errors[$relativePath] = $e->getMessage();
            }
        }

        return new RestoreResult($restored, $skipped, $failed, $errors);
    }

    /**
     * Permanently remove entries: delete the archived bytes and the row.
     *
     * @param list<int> $ids
     *
     * @return int Number of entries removed.
     */
    public function purge(array $ids): int
    {
        $removed = 0;

        foreach ($ids as $id) {
            $row = $this->fetchRow((int) $id);

            if (null === $row) {
                continue;
            }

            $binFile = $this->dir() . \DIRECTORY_SEPARATOR . (string) $row['bin_path'];

            if (is_file($binFile)) {
                @unlink($binFile);
            }

            $this->connection->delete('tl_fi_bin', ['id' => (int) $row['id']]);
            ++$removed;
        }

        return $removed;
    }

    /** Empty the bin: permanently remove every pending entry. */
    public function emptyBin(): int
    {
        $ids = array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->connection->fetchAllAssociative(
                'SELECT id FROM tl_fi_bin WHERE status = ?',
                ['pending'],
            ),
        );

        return $this->purge($ids);
    }

    // ── Internals ──────────────────────────────────────────────────────────────

    /**
     * Move the archived bytes back to the original path and reinstate the DBAFS
     * row. Bytes are moved before the DB is touched; if the reinsert fails the
     * bytes are moved back so the entry stays recoverable.
     *
     * A file that "replace" overwrites is never unlinked: it is moved into the bin
     * first (status {@see STATUS_REPLACED}), so choosing Replace by mistake can be
     * undone. If the restore then fails, it is put back where it was.
     *
     * @param array<string, mixed> $row
     */
    private function performRestore(array $row, string $binFile, string $targetAbs, bool $replace, string $operator): void
    {
        $parent = \dirname($targetAbs);

        if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
            throw new \RuntimeException('Could not create the target directory for restore.');
        }

        $displacedId = null;

        if (is_file($targetAbs)) {
            if (!$replace) {
                throw new \RuntimeException('A file already exists at the target path.');
            }

            $displacedId = $this->enqueue(
                $this->dbafs->snapshot((string) $row['path']) ?? [],
                $targetAbs,
                (string) $row['path'],
                (int) filesize($targetAbs),
                bin2hex(random_bytes(8)),
                $operator,
                0,
                self::STATUS_REPLACED,
            );
        }

        try {
            $this->moveBackAndReinsert($row, $binFile, $targetAbs, $replace);
        } catch (\Throwable $e) {
            if (null !== $displacedId) {
                $this->undoDisplacement($displacedId, $targetAbs);
            }

            throw $e;
        }
    }

    /**
     * The second half of {@see performRestore()}, once the target path is free.
     *
     * @param array<string, mixed> $row
     */
    private function moveBackAndReinsert(array $row, string $binFile, string $targetAbs, bool $replace): void
    {
        if (!$this->moveFile($binFile, $targetAbs)) {
            throw new \RuntimeException('Could not move the file back to its original path.');
        }

        // A file that was never registered in tl_files has an empty snapshot; in that
        // case only the bytes are restored and no DBAFS row is reinstated.
        $snapshot = null;

        try {
            $decoded = json_decode((string) $row['file_row'], true, 512, \JSON_THROW_ON_ERROR);

            if (\is_array($decoded) && [] !== $decoded) {
                $snapshot = $decoded;
            }
        } catch (\Throwable) {
            $snapshot = null;
        }

        if (null !== $snapshot) {
            try {
                // The original folder may have been deleted (or recreated with a new uuid) since.
                $snapshot['pid'] = $this->dbafs->ensureParentFolders((string) $row['path'], $this->uploadPath);
                $this->dbafs->reinsert($snapshot, $replace);
            } catch (\Throwable $e) {
                // Undo the byte move so the entry remains restorable.
                $this->moveFile($targetAbs, $binFile);
                throw new \RuntimeException('Could not reinstate the file record: ' . $e->getMessage(), 0, $e);
            }
        }

        $now = time();
        $this->connection->update(
            'tl_fi_bin',
            ['status' => 'restored', 'restored_at' => $now, 'tstamp' => $now],
            ['id' => (int) $row['id']],
        );

        if (is_file($binFile)) {
            @unlink($binFile);
        }
    }

    /**
     * Put a file displaced by a failed "replace" back at its path and drop its bin entry. Its
     * DBAFS row was never touched (only a successful reinsert removes it), so nothing else to undo.
     */
    private function undoDisplacement(int $id, string $targetAbs): void
    {
        $row = $this->fetchRow($id);

        if (null === $row || is_file($targetAbs)) {
            return; // never overwrite: the entry simply stays restorable from the bin
        }

        if ($this->moveFile($this->dir() . \DIRECTORY_SEPARATOR . (string) $row['bin_path'], $targetAbs)) {
            $this->connection->delete('tl_fi_bin', ['id' => $id]);
        }
    }

    /** @param array<string, mixed> $row */
    private function hasConflict(array $row): bool
    {
        $relativePath = (string) $row['path'];
        $targetAbs    = $this->resolveTarget($relativePath);

        if (null !== $targetAbs && is_file($targetAbs)) {
            return true;
        }

        if ($this->dbafs->pathExists($relativePath)) {
            return true;
        }

        return $this->dbafs->uuidExists($this->uuidHexFromRow($row));
    }

    /** @return array<string, mixed>|null */
    private function fetchRow(int $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_fi_bin WHERE id = ? LIMIT 1', [$id]);

        return false === $row ? null : $row;
    }

    /** @param array<string, mixed> $row */
    private function bytesPresent(array $row): bool
    {
        return is_file($this->dir() . \DIRECTORY_SEPARATOR . (string) ($row['bin_path'] ?? ''));
    }

    /**
     * Recover the hex uuid from a stored row: the display column is dashed, but
     * the authoritative value lives in the snapshot. Falls back to the display
     * column with dashes stripped.
     *
     * @param array<string, mixed> $row
     */
    private function uuidHexFromRow(array $row): string
    {
        try {
            $snapshot = json_decode((string) ($row['file_row'] ?? ''), true, 512, \JSON_THROW_ON_ERROR);

            if (\is_array($snapshot) && '' !== (string) ($snapshot['uuid'] ?? '')) {
                return (string) $snapshot['uuid'];
            }
        } catch (\Throwable) {
            // Fall through.
        }

        return str_replace('-', '', (string) ($row['uuid'] ?? ''));
    }

    /**
     * Validate a stored relative path and return the absolute restore target,
     * or null when the path is unsafe. Mirrors CleanupService's containment
     * rules (upload-path prefix, no traversal, no null byte).
     */
    private function resolveTarget(string $relativePath): ?string
    {
        $normalised = str_replace('\\', '/', $relativePath);
        $prefix     = rtrim(str_replace('\\', '/', $this->uploadPath), '/') . '/';

        if (!str_starts_with($normalised, $prefix)) {
            return null;
        }

        if (str_contains($normalised, '..') || str_contains($normalised, "\0")) {
            return null;
        }

        $uploadBase = realpath($this->projectDir . \DIRECTORY_SEPARATOR . $this->uploadPath);

        if (false === $uploadBase) {
            return null;
        }

        return $this->projectDir . \DIRECTORY_SEPARATOR . str_replace('/', \DIRECTORY_SEPARATOR, $normalised);
    }

    /** Format a 32-char hex uuid as 8-4-4-4-12; return the input unchanged otherwise. */
    private function formatUuid(string $hex): string
    {
        if (32 !== \strlen($hex) || !ctype_xdigit($hex)) {
            return $hex;
        }

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }

    private function dir(): string
    {
        return $this->projectDir . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fi_bin';
    }

    /**
     * Move a file, falling back to copy+unlink when rename() fails across
     * filesystem boundaries.
     */
    private function moveFile(string $src, string $dest): bool
    {
        if (!is_file($src)) {
            return false;
        }

        if (@rename($src, $dest)) {
            return true;
        }

        if (@copy($src, $dest)) {
            @unlink($src);
            return true;
        }

        return false;
    }
}
