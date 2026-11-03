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
use Vtinnovations\FileInspector\Dto\TextContentField;

/**
 * Discovers, from the loaded DCA definitions, every field that may contain
 * inline file references in its text/HTML content.
 *
 * A field qualifies when:
 *   - its inputType is "textarea" or "codeEditor", OR
 *   - eval.rte is set to any non-empty value (tinyMCE, ace, …), OR
 *   - its inputType is "text" AND eval.dcaPicker is true (URL/link fields
 *     where the Contao DCA picker inserts {{file::UUID}} insert tags).
 *
 * Fields that are also file pickers (fileTree, eval.files, eval.filesOnly) are
 * excluded because those are already handled by DcaFileReferenceCollector.
 *
 * Like FileReferenceFieldDiscovery the result is memoised per request and the
 * discovered set is intersected with the real database schema so we never query
 * columns that do not exist on disk.
 */
final class TextFieldDiscovery
{
    /** @var list<TextContentField>|null */
    private ?array $cache = null;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<TextContentField>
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

            $columns = $this->getColumns($table);
            $hasId = \in_array('id', $columns, true);

            foreach ($dca as $name => $config) {
                if (!\is_array($config)) {
                    continue;
                }

                if ($this->isFilePicker($config) || !$this->isTextContent($config)) {
                    continue;
                }

                if (!\in_array(strtolower((string) $name), $columns, true)) {
                    continue;
                }

                $fields[] = new TextContentField(
                    $table,
                    (string) $name,
                    (string) ($config['inputType'] ?? 'textarea'),
                    !empty($config['eval']['rte']),
                    $hasId,
                );
            }
        }

        return $this->cache = $fields;
    }

    /**
     * A field qualifies as "text content" when its value is stored as free-form
     * text that may contain inline file references (insert tags, file paths,
     * HTML snippets).
     *
     * Three groups:
     *   1. textarea / codeEditor  — always eligible (large free-text fields).
     *   2. RTE fields             — rich-text editors that embed HTML with file refs.
     *   3. text + dcaPicker       — URL/link fields where the DCA picker writes
     *                               insert tags like {{file::UUID}} or {{link_url::UUID}}.
     *
     * @param array<string, mixed> $config
     */
    private function isTextContent(array $config): bool
    {
        $inputType = $config['inputType'] ?? '';

        if (\in_array($inputType, ['textarea', 'codeEditor'], true)) {
            return true;
        }

        if (!empty($config['eval']['rte'])) {
            return true;
        }

        // Text inputs with dcaPicker are URL/link fields where the Contao picker
        // stores insert tags ({{file::UUID}}, {{link_url::UUID}}, etc.) or bare
        // file paths.  These are scanned by ContentScanner just like textarea content.
        if ('text' === $inputType && !empty($config['eval']['dcaPicker'])) {
            return true;
        }

        return false;
    }

    /**
     * Exclude fields that store UUID references — those are handled by the DCA
     * file reference collector and should not be double-counted.
     *
     * @param array<string, mixed> $config
     */
    private function isFilePicker(array $config): bool
    {
        if ('fileTree' === ($config['inputType'] ?? null)) {
            return true;
        }

        return !empty($config['eval']['files']) || !empty($config['eval']['filesOnly']);
    }

    /** @return list<string> */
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

    /** @return list<string> Lower-cased column names. */
    private function getColumns(string $table): array
    {
        return array_map(
            static fn (string $c): string => strtolower($c),
            array_keys($this->connection->createSchemaManager()->listTableColumns($table)),
        );
    }
}
