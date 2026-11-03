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

namespace Vtinnovations\FileInspector\Collector;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Type;
use Vtinnovations\FileInspector\Dto\FileReference;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Scanner\ContentScanner;
use Vtinnovations\FileInspector\Service\FileReferenceFieldDiscovery;
use Vtinnovations\FileInspector\Service\FileRegistry;
use Vtinnovations\FileInspector\Service\TextFieldDiscovery;

/**
 * Collects files referenced by their *path* or their *UUID* from database
 * columns that no other collector reads.
 *
 * ContentFileReferenceCollector only reads the columns TextFieldDiscovery picks
 * from the DCA (textarea, RTE, link-picker fields), and DcaFileReferenceCollector
 * only reads columns the DCA declares as file pickers. Anything stored elsewhere
 * — a plain text field, a serialized wizard value, a JSON column such as
 * RockSolid's rsce_data, a custom table with no DCA at all — would otherwise make
 * its file look unreferenced, and Normal mode results are what operators delete from.
 *
 * Every string-like column of every table is considered; LIKE/LENGTH filters keep
 * the database doing the work, so only rows that could hold a reference are ever
 * transferred. Tables that only hold logs, history or session state are skipped:
 * a reference there does not keep a file in use.
 *
 * UUIDs are recognised in every form an extension might store them — 8-4-4-4-12
 * text, 32 hex digits, or 16 raw bytes — as a whole column value or as a leaf of
 * a JSON / serialized value. Only UUIDs of an existing tl_files row (file or
 * folder) count, so arbitrary UUID-shaped data cannot produce a reference.
 */
final class DatabasePathReferenceCollector implements NormalCollectorInterface
{
    /** Tables whose contents are logs, history, caches or session state — never live references. */
    private const SKIP_TABLE_RE = '/^(?:tl_files|tl_fi_|tl_log|tl_undo|tl_version|tl_search|tl_crawl_queue|tl_cron_job'
        . '|tl_remember_me|tl_opt_in|tl_trusted_device|messenger_messages|doctrine_migration_versions)/i';

    /** Columns holding per-user backend/frontend session state (e.g. the file manager's open folder). */
    private const SKIP_COLUMNS = ['session'];

    /** Doctrine type names whose values can hold a path or a UUID. */
    private const STRING_TYPES = ['string', 'text', 'blob', 'binary', 'json', 'ascii_string', 'simple_array'];

    private const UUID_RE = '/(?<![0-9a-f])[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?![0-9a-f])/i';

    public function __construct(
        private readonly Connection $connection,
        private readonly TextFieldDiscovery $textFieldDiscovery,
        private readonly FileReferenceFieldDiscovery $fileFieldDiscovery,
        private readonly ContentScanner $contentScanner,
        private readonly FileRegistry $fileRegistry,
        private readonly string $uploadPath,
    ) {
    }

    public function collect(): iterable
    {
        $pathToUuid = $this->fileRegistry->getPathToUuidMap();
        $knownUuids = $this->loadKnownUuids();

        if ([] === $pathToUuid && [] === $knownUuids) {
            return;
        }

        // Columns ContentFileReferenceCollector already scans with the same ContentScanner.
        $textCovered = [];
        foreach ($this->textFieldDiscovery->discover() as $field) {
            $textCovered[strtolower($field->table . '.' . $field->column)] = true;
        }

        // Columns DcaFileReferenceCollector already reads UUIDs from.
        $pickerCovered = [];
        foreach ($this->fileFieldDiscovery->discover() as $field) {
            $pickerCovered[strtolower($field->table . '.' . $field->column)] = true;
        }

        $uploadDir = rtrim($this->uploadPath, '/') . '/';
        $schema    = $this->connection->createSchemaManager();

        // json_encode() writes "files\/…", so the escaped form has to pass the pre-filter too.
        $needles = [$uploadDir, str_replace('/', '\\/', $uploadDir)];

        foreach ($schema->listTableNames() as $table) {
            if (preg_match(self::SKIP_TABLE_RE, $table)) {
                continue;
            }

            $pathColumns = [];
            $uuidColumns = []; // column => whether ContentScanner already reports its insert-tag UUIDs
            $hasId       = false;

            foreach ($schema->listTableColumns($table) as $column) {
                $name = $column->getName();
                $key  = strtolower($table . '.' . $name);

                if ('id' === strtolower($name)) {
                    $hasId = true;
                    continue;
                }

                if (\in_array(strtolower($name), self::SKIP_COLUMNS, true) || !$this->isStringType($column)) {
                    continue;
                }

                if (!isset($textCovered[$key]) && [] !== $pathToUuid) {
                    $pathColumns[] = $name;
                }

                if (!isset($pickerCovered[$key]) && [] !== $knownUuids) {
                    $uuidColumns[$name] = isset($textCovered[$key]);
                }
            }

            if ([] !== $pathColumns || [] !== $uuidColumns) {
                yield from $this->collectFromTable($table, $pathColumns, $uuidColumns, $hasId, $needles, $pathToUuid, $knownUuids);
            }
        }
    }

    /**
     * @param list<string>          $pathColumns columns to search for upload paths
     * @param array<string, bool>   $uuidColumns columns to search for UUIDs => insert tags covered elsewhere
     * @param list<string>          $needles     the upload dir, plain and JSON-escaped
     * @param array<string, string> $pathToUuid
     * @param array<string, true>   $knownUuids
     *
     * @return iterable<FileReference>
     */
    private function collectFromTable(
        string $table,
        array $pathColumns,
        array $uuidColumns,
        bool $hasId,
        array $needles,
        array $pathToUuid,
        array $knownUuids,
    ): iterable {
        $tests = [];

        foreach ($pathColumns as $column) {
            $c = $this->connection->quoteIdentifier($column);

            foreach ($needles as $needle) {
                $tests[] = $c . ' LIKE ' . $this->connection->quote('%' . addcslashes($needle, '%_\\') . '%');
            }
        }

        foreach (array_keys($uuidColumns) as $column) {
            $c = $this->connection->quoteIdentifier($column);

            // "_" matches any one character: a cheap shape test for 8-4-4-4-12 text.
            $tests[] = $c . " LIKE '%________-____-____-____-____________%'";
            // A whole value of 16 raw bytes or 32 hex digits.
            $tests[] = 'LENGTH(' . $c . ') IN (16, 32)';
            // Either of those as a string inside a serialized array.
            $tests[] = $c . " LIKE '%s:16:\"%'";
            $tests[] = $c . " LIKE '%s:32:\"%'";
        }

        $columns = array_values(array_unique([...$pathColumns, ...array_keys($uuidColumns)]));

        $sql = sprintf(
            'SELECT %s%s FROM %s WHERE %s',
            $hasId ? 'id, ' : '',
            implode(', ', array_map($this->connection->quoteIdentifier(...), $columns)),
            $this->connection->quoteIdentifier($table),
            implode(' OR ', $tests),
        );

        try {
            $result = $this->connection->executeQuery($sql);
        } catch (\Throwable) {
            // A view or a table the database user cannot read must not abort the whole scan.
            return;
        }

        $pathLookup = array_flip($pathColumns);

        foreach ($result->iterateAssociative() as $row) {
            $recordId = $hasId ? (int) ($row['id'] ?? 0) : '?';

            foreach ($columns as $column) {
                $value = $row[$column] ?? null;

                if (!\is_string($value) || '' === $value) {
                    continue;
                }

                // UUIDs this row already yields from this column, here or in another collector.
                $seen = [];

                if (isset($pathLookup[$column]) && $this->mentionsUploadDir($value, $needles)) {
                    foreach ($this->extractPaths($value, $needles[0], $pathToUuid) as [$uuid, $matchType, $matched]) {
                        $seen[$uuid] = true;

                        yield new FileReference(
                            $uuid,
                            new ReferenceEvidence($table, $column, $recordId, $this->truncate($matched), $matchType),
                        );
                    }
                }

                if (!isset($uuidColumns[$column])) {
                    continue;
                }

                if ($uuidColumns[$column]) {
                    foreach ($this->contentScanner->scan($value) as $match) {
                        if ($match->isUuid) {
                            $seen[$match->extracted] = true;
                        }
                    }
                }

                foreach ($this->extractUuids($value, $knownUuids) as $uuid) {
                    if (isset($seen[$uuid])) {
                        continue;
                    }

                    $seen[$uuid] = true;

                    yield new FileReference(
                        $uuid,
                        new ReferenceEvidence($table, $column, $recordId, $uuid, 'db_uuid'),
                    );
                }
            }
        }
    }

    /**
     * Resolves every upload path in one column value.
     *
     * Serialized PHP arrays and JSON are unpacked first, so each stored string is
     * judged on its own. A string that *is* a path is matched whole — that is the
     * only way to recognise a name with literal spaces outside quoted HTML. Any
     * other string goes through ContentScanner, the same as rich-text content.
     *
     * @param array<string, string> $pathToUuid
     *
     * @return iterable<array{string, string, string}> [uuid, matchType, matched value]
     */
    private function extractPaths(string $value, string $uploadDir, array $pathToUuid): iterable
    {
        foreach ($this->stringLeaves($value) as $leaf) {
            if (!str_contains($leaf, $uploadDir)) {
                continue;
            }

            $whole = $this->contentScanner->normalizePath($leaf);

            if (isset($pathToUuid[$whole])) {
                yield [$pathToUuid[$whole], 'db_path', $leaf];
                continue;
            }

            foreach ($this->contentScanner->scan($leaf) as $match) {
                $uuid = $match->isUuid ? $match->extracted : ($pathToUuid[$match->extracted] ?? null);

                if (null !== $uuid) {
                    yield [$uuid, $match->matchType, $match->matchedValue];
                }
            }
        }
    }

    /**
     * Returns the known UUIDs stored in one column value, in any of the forms
     * extensions use: a whole leaf of 16 raw bytes or 32 hex digits, or 8-4-4-4-12
     * text anywhere inside a leaf.
     *
     * @param array<string, true> $knownUuids
     *
     * @return iterable<string> lower-case 8-4-4-4-12 UUIDs
     */
    private function extractUuids(string $value, array $knownUuids): iterable
    {
        foreach ($this->stringLeaves($value) as $leaf) {
            $candidates = [];

            if (16 === \strlen($leaf)) {
                $candidates[] = $this->formatUuid(bin2hex($leaf));
            } elseif (32 === \strlen($leaf) && ctype_xdigit($leaf)) {
                $candidates[] = $this->formatUuid(strtolower($leaf));
            }

            if (\strlen($leaf) >= 36 && preg_match_all(self::UUID_RE, $leaf, $m)) {
                foreach ($m[0] as $text) {
                    $candidates[] = strtolower($text);
                }
            }

            foreach ($candidates as $uuid) {
                if (isset($knownUuids[$uuid])) {
                    yield $uuid;
                }
            }
        }
    }

    /**
     * Every UUID in tl_files, files and folders alike — FolderReferenceResolver
     * turns a folder reference into references to the files inside it.
     *
     * @return array<string, true>
     */
    private function loadKnownUuids(): array
    {
        $uuids = [];

        foreach ($this->connection->fetchFirstColumn('SELECT uuid FROM tl_files WHERE uuid IS NOT NULL') as $bin) {
            // Any 16 bytes, as in DcaFileReferenceCollector: old sites carry charset-mangled uuids.
            if (\is_string($bin) && 16 === \strlen($bin)) {
                $uuids[$this->formatUuid(bin2hex($bin))] = true;
            }
        }

        return $uuids;
    }

    private function formatUuid(string $hex): string
    {
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    /**
     * @param list<string> $needles
     */
    private function mentionsUploadDir(string $value, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($value, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function stringLeaves(string $value): array
    {
        $trimmed = ltrim($value);
        $decoded = null;

        if (preg_match('/^a:\d+:\{/', $trimmed)) {
            $decoded = @unserialize($trimmed, ['allowed_classes' => false]);
        } elseif (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
        }

        if (!\is_array($decoded)) {
            return [$value];
        }

        $leaves = [];
        array_walk_recursive($decoded, static function (mixed $leaf) use (&$leaves): void {
            if (\is_string($leaf)) {
                $leaves[] = $leaf;
            }
        });

        return $leaves;
    }

    private function isStringType(Column $column): bool
    {
        // Type::getName() is gone in DBAL 4; the registry lookup works in both 3.6+ and 4.
        $name = Type::getTypeRegistry()->lookupName($column->getType());

        return \in_array($name, self::STRING_TYPES, true);
    }

    private function truncate(string $value, int $max = 120): string
    {
        return mb_strlen($value) <= $max ? $value : mb_substr($value, 0, $max - 1) . '…';
    }
}
