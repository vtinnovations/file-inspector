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

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Contao\Validator;
use Doctrine\DBAL\Connection;
use Vtinnovations\FileInspector\Dto\FileReference;
use Vtinnovations\FileInspector\Dto\FileReferenceField;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Service\FileReferenceFieldDiscovery;

/**
 * Collects file UUIDs referenced through DCA fields (fileTree / file pickers).
 *
 * For every discovered field the column is streamed via Doctrine DBAL (one row
 * at a time) so memory usage stays flat regardless of table size. Single fields
 * hold a binary UUID; multiple fields hold a serialised array of binary UUIDs —
 * both are normalised to a lower-case string UUID.
 *
 * Each yielded {@see FileReference} includes the table, column, and record ID
 * so the orchestrator can attach provenance to the scan results.
 */
final class DcaFileReferenceCollector implements NormalCollectorInterface
{
    public function __construct(
        private readonly FileReferenceFieldDiscovery $discovery,
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
    ) {
    }

    public function collect(): iterable
    {
        $this->framework->initialize();

        foreach ($this->discovery->discover() as $field) {
            yield from $this->collectFromField($field);
        }
    }

    /**
     * @return iterable<FileReference>
     */
    private function collectFromField(FileReferenceField $field): iterable
    {
        $col   = $this->connection->quoteIdentifier($field->column);
        $table = $this->connection->quoteIdentifier($field->table);

        $select = $field->hasIdColumn
            ? sprintf('id, %s', $col)
            : $col;

        $result = $this->connection->executeQuery(
            sprintf(
                'SELECT %1$s FROM %2$s WHERE %3$s IS NOT NULL AND %3$s != %4$s',
                $select,
                $table,
                $col,
                $this->connection->quote(''),
            ),
        );

        /** @var StringUtil $stringUtil */
        $stringUtil = $this->framework->getAdapter(StringUtil::class);
        /** @var Validator $validator */
        $validator = $this->framework->getAdapter(Validator::class);

        foreach ($result->iterateAssociative() as $row) {
            $value    = $row[$field->column] ?? null;
            $recordId = $field->hasIdColumn ? (int) ($row['id'] ?? 0) : '?';

            if (null === $value || '' === $value) {
                continue;
            }

            yield from $this->extractReferences($value, $field, $recordId, $stringUtil, $validator);
        }
    }

    /**
     * @return iterable<FileReference>
     */
    private function extractReferences(
        mixed $value,
        FileReferenceField $field,
        int|string $recordId,
        object $stringUtil,
        object $validator,
    ): iterable {
        if ($field->multiple) {
            $values = $stringUtil->deserialize($value);
            $values = \is_array($values) ? $values : [$values];
        } else {
            $values = [$value];
        }

        foreach ($values as $single) {
            $uuid = $this->normalizeUuid($single, $stringUtil, $validator);

            if (null === $uuid) {
                continue;
            }

            yield new FileReference(
                $uuid,
                new ReferenceEvidence(
                    $field->table,
                    $field->column,
                    $recordId,
                    \is_string($single) ? $single : '',
                    'dca_file_field',
                ),
            );
        }
    }

    private function normalizeUuid(mixed $value, object $stringUtil, object $validator): ?string
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }

        if ($validator->isStringUuid($value)) {
            return strtolower($value);
        }

        // Any 16 bytes, not just what Validator::isBinaryUuid() accepts: that check demands
        // version-1 bits, but old sites carry uuids mangled by charset conversions ("?" bytes)
        // in tl_files *and* in the fields pointing at them. Rejecting those made the files
        // they reference — layout stylesheets, typically — look unreferenced. A value that
        // matches no file simply resolves to nothing.
        if (16 === \strlen($value)) {
            return strtolower($stringUtil->binToUuid($value));
        }

        return null;
    }
}
