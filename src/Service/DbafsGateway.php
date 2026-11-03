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
use Doctrine\DBAL\Types\BinaryType;
use Doctrine\DBAL\Types\BlobType;

/**
 * Single point of access to Contao's DBAFS table (tl_files) for the cleanup and
 * recycle-bin workflows.
 *
 * Contao content references files by their binary {@code uuid}, never by path or
 * numeric id. A faithful restore therefore has to reinstate the exact original
 * row — same uuid, same parent (pid), same meta and important-part — so that
 * every content element that pointed at the file keeps resolving. Letting Contao
 * re-sync the file instead would mint a fresh uuid and orphan those references.
 *
 * {@see snapshot()} captures the whole row (binary columns hex-encoded) before a
 * file is deleted; {@see reinsert()} writes it back verbatim on restore. Column
 * discovery is dynamic, so custom columns added to tl_files round-trip too.
 */
final class DbafsGateway
{
    /** Fallback set of binary columns when schema introspection is unavailable. */
    private const KNOWN_BINARY_COLUMNS = ['uuid', 'pid'];

    /** @var list<string>|null Memoised binary-column names for tl_files. */
    private ?array $binaryColumns = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Capture a complete tl_files row for a file path.
     *
     * Binary columns (uuid, pid, …) are returned hex-encoded so the snapshot is
     * JSON-serialisable; {@see reinsert()} decodes them back. Returns null when
     * no file row exists at the path.
     *
     * @return array<string, string|null>|null
     */
    public function snapshot(string $relativePath): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT * FROM tl_files WHERE path = ? AND type = 'file' LIMIT 1",
            [$relativePath],
        );

        if (false === $row) {
            return null;
        }

        $binary = $this->binaryColumns();
        $result = [];

        foreach ($row as $column => $value) {
            if (null === $value) {
                $result[$column] = null;
                continue;
            }

            // Compare case-insensitively: DBAL lowercases schema column names, while
            // SELECT * preserves the real (possibly camelCase) case.
            $result[$column] = \in_array(strtolower((string) $column), $binary, true)
                ? bin2hex((string) $value)
                : (string) $value;
        }

        return $result;
    }

    /**
     * Reinstate a previously captured row (see {@see snapshot()}).
     *
     * The numeric id is never reused (auto-increment assigns a fresh one) so a
     * restore can never collide with an existing primary key; every other column
     * — crucially uuid, pid, meta, importantPart* and hash — is written back
     * exactly as captured. Only columns that still exist in tl_files are used.
     *
     * When $replace is true any row currently occupying the same path or uuid is
     * removed first, all inside one transaction.
     *
     * @param array<string, string|null> $snapshot
     */
    public function reinsert(array $snapshot, bool $replace): void
    {
        $binary       = $this->binaryColumns();
        // DBAL lowercases schema column names; normalise so the membership tests below
        // still match real-case column names coming from a SELECT * snapshot.
        $liveColumns  = array_map('strtolower', array_keys($this->columns()));
        $path         = (string) ($snapshot['path'] ?? '');
        $uuidHex      = (string) ($snapshot['uuid'] ?? '');

        $insert = [];
        $types  = [];

        foreach ($snapshot as $column => $value) {
            $lower = strtolower((string) $column);

            if ('id' === $lower || !\in_array($lower, $liveColumns, true)) {
                continue;
            }

            $isBinary = \in_array($lower, $binary, true);

            if ($isBinary) {
                // Bind binary columns explicitly so drivers (notably SQLite/PDO) do
                // not truncate a uuid/pid at its first null byte.
                $types[$column] = ParameterType::BINARY;
            }

            if (null === $value) {
                $insert[$column] = null;
                continue;
            }

            $insert[$column] = $isBinary ? hex2bin((string) $value) : $value;
        }

        if ([] === $insert) {
            throw new \RuntimeException('Cannot reinsert an empty tl_files snapshot.');
        }

        $this->connection->transactional(function (Connection $conn) use ($insert, $types, $replace, $path, $uuidHex, $binary): void {
            if ($replace) {
                if ('' !== $path) {
                    $conn->executeStatement('DELETE FROM tl_files WHERE path = ?', [$path]);
                }

                if ('' !== $uuidHex && \in_array('uuid', $binary, true)) {
                    $conn->executeStatement(
                        'DELETE FROM tl_files WHERE uuid = ?',
                        [hex2bin($uuidHex)],
                        [ParameterType::BINARY],
                    );
                }
            }

            $columns      = array_keys($insert);
            $placeholders = array_map(static fn (string $c): string => ':' . $c, $columns);
            $quoted       = array_map(static fn (string $c): string => $conn->quoteIdentifier($c), $columns);

            $conn->executeStatement(
                sprintf(
                    'INSERT INTO tl_files (%s) VALUES (%s)',
                    implode(', ', $quoted),
                    implode(', ', $placeholders),
                ),
                $insert,
                $types,
            );
        });
    }

    /**
     * Delete a file's row from tl_files. Best-effort: a failure is swallowed
     * because the file is already gone from disk and a stale row is harmless.
     */
    public function purge(string $relativePath): void
    {
        try {
            $this->connection->executeStatement(
                "DELETE FROM tl_files WHERE path = ? AND type = 'file'",
                [$relativePath],
            );
        } catch (\Throwable) {
            // Non-fatal.
        }
    }

    /**
     * Make sure every folder above $relativePath has a tl_files row, creating the missing ones,
     * and return the hex uuid of the immediate parent (null when the parent is the upload root,
     * whose children have no pid).
     *
     * A file restored after its folder was deleted would otherwise point at a folder uuid that no
     * longer exists, and Contao's file manager never shows it. Created folders get an empty hash;
     * Contao recomputes it on the next synchronisation.
     */
    public function ensureParentFolders(string $relativePath, string $uploadPath): ?string
    {
        $root   = trim(str_replace('\\', '/', $uploadPath), '/');
        $parent = \dirname(str_replace('\\', '/', $relativePath));

        if ($parent === $root || !str_starts_with($parent . '/', $root . '/')) {
            return null;
        }

        $live   = array_map('strtolower', array_keys($this->columns()));
        $path   = $root;
        $pidHex = null;

        foreach (explode('/', substr($parent, \strlen($root) + 1)) as $segment) {
            $path .= '/' . $segment;

            $uuid = $this->connection->fetchOne(
                "SELECT uuid FROM tl_files WHERE path = ? AND type = 'folder' LIMIT 1",
                [$path],
            );

            if (false === $uuid || null === $uuid) {
                $uuid = $this->newUuid();
                $row  = array_intersect_key([
                    'pid'       => null === $pidHex ? null : hex2bin($pidHex),
                    'tstamp'    => time(),
                    'uuid'      => $uuid,
                    'type'      => 'folder',
                    'path'      => $path,
                    'hash'      => '',
                    'name'      => $segment,
                    'extension' => '',
                    'found'     => '1',
                ], array_flip($live));

                $this->connection->insert('tl_files', $row, array_intersect_key(
                    ['pid' => ParameterType::BINARY, 'uuid' => ParameterType::BINARY],
                    $row,
                ));
            }

            $pidHex = bin2hex((string) $uuid);
        }

        return $pidHex;
    }

    /** Whether any tl_files row (file or folder) currently occupies a path. */
    public function pathExists(string $relativePath): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM tl_files WHERE path = ? LIMIT 1',
            [$relativePath],
        );
    }

    /** Whether a tl_files row with the given hex uuid currently exists. */
    public function uuidExists(string $uuidHex): bool
    {
        if ('' === $uuidHex || !\in_array('uuid', $this->binaryColumns(), true)) {
            return false;
        }

        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM tl_files WHERE uuid = ? LIMIT 1',
            [hex2bin($uuidHex)],
            [ParameterType::BINARY],
        );
    }

    // ── Internals ──────────────────────────────────────────────────────────────

    /** Random RFC 4122 v4 uuid, 16 raw bytes — tl_files only needs uniqueness. */
    private function newUuid(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return $bytes;
    }

    /** @return list<string> */
    private function binaryColumns(): array
    {
        if (null !== $this->binaryColumns) {
            return $this->binaryColumns;
        }

        try {
            $binary = [];

            foreach ($this->columns() as $name => $column) {
                $type = $column->getType();

                if ($type instanceof BinaryType || $type instanceof BlobType) {
                    $binary[] = $name;
                }
            }

            if ([] !== $binary) {
                return $this->binaryColumns = $binary;
            }
        } catch (\Throwable) {
            // Fall through to the known set.
        }

        return $this->binaryColumns = self::KNOWN_BINARY_COLUMNS;
    }

    /** @return array<string, \Doctrine\DBAL\Schema\Column> */
    private function columns(): array
    {
        return $this->connection->createSchemaManager()->listTableColumns('tl_files');
    }
}
