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

use Contao\Controller;
use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use Vtinnovations\FileInspector\Dto\FileReferenceField;

/**
 * Discovers, from the loaded DCA definitions, every field that stores file
 * references as UUIDs.
 *
 * A field qualifies when its `inputType` is `fileTree`, or when its `eval`
 * marks it as a file picker (`files`/`filesOnly`). Each candidate is then
 * intersected with the real database columns of its table so we never build a
 * query against a virtual/non-persisted field.
 *
 * The discovered list is memoised for the lifetime of the request because the
 * scanners ask for it repeatedly.
 */
final class FileReferenceFieldDiscovery
{
    /** @var list<FileReferenceField>|null */
    private ?array $cache = null;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<FileReferenceField>
     */
    public function discover(): array
    {
        if (null !== $this->cache) {
            return $this->cache;
        }

        $this->framework->initialize();

        /** @var Controller $controller */
        $controller = $this->framework->getAdapter(Controller::class);

        $fields = [];

        foreach ($this->getContaoTables() as $table) {
            $controller->loadDataContainer($table);

            $dca = $GLOBALS['TL_DCA'][$table]['fields'] ?? null;

            if (!\is_array($dca)) {
                continue;
            }

            $columns  = $this->getColumns($table);
            $hasId    = \in_array('id', $columns, true);

            foreach ($dca as $name => $config) {
                if (!\is_array($config) || !$this->isFileReferenceField($config)) {
                    continue;
                }

                // Only consider fields that actually exist as a column.
                if (!\in_array(strtolower((string) $name), $columns, true)) {
                    continue;
                }

                $fields[] = new FileReferenceField(
                    $table,
                    (string) $name,
                    (bool) ($config['eval']['multiple'] ?? false),
                    (string) ($config['inputType'] ?? 'fileTree'),
                    $hasId,
                );
            }
        }

        return $this->cache = $fields;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function isFileReferenceField(array $config): bool
    {
        if ('fileTree' === ($config['inputType'] ?? null)) {
            return true;
        }

        $eval = $config['eval'] ?? [];

        return (bool) ($eval['files'] ?? false) || (bool) ($eval['filesOnly'] ?? false);
    }

    /**
     * @return list<string>
     */
    private function getContaoTables(): array
    {
        $tables = [];

        foreach ($this->connection->createSchemaManager()->listTableNames() as $table) {
            if (str_starts_with($table, 'tl_')) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    /**
     * @return list<string> Lower-cased column names of the given table.
     */
    private function getColumns(string $table): array
    {
        return array_map(
            static fn (string $column): string => strtolower($column),
            array_keys($this->connection->createSchemaManager()->listTableColumns($table)),
        );
    }
}
