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
use Doctrine\DBAL\Connection;
use Vtinnovations\FileInspector\Dto\ContentMatch;
use Vtinnovations\FileInspector\Dto\FileReference;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Dto\TextContentField;
use Vtinnovations\FileInspector\Scanner\ContentScanner;
use Vtinnovations\FileInspector\Service\FileRegistry;
use Vtinnovations\FileInspector\Service\TextFieldDiscovery;

/**
 * Collects file references found inside text/HTML content fields.
 *
 * For every DCA field discovered by TextFieldDiscovery the column is streamed
 * via Doctrine DBAL iterateAssociative() (one row at a time) so memory stays
 * flat regardless of table size.
 *
 * Each row's content is fed into ContentScanner which applies a family of
 * regex patterns for insert tags, HTML attributes, CSS url() calls and bare
 * paths. Extracted UUIDs are used directly; extracted paths are resolved to
 * UUIDs through the FileRegistry path-to-uuid map (loaded once).
 */
final class ContentFileReferenceCollector implements NormalCollectorInterface
{
    public function __construct(
        private readonly TextFieldDiscovery $textFieldDiscovery,
        private readonly ContentScanner $contentScanner,
        private readonly FileRegistry $fileRegistry,
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
    ) {
    }

    public function collect(): iterable
    {
        $this->framework->initialize();

        $pathToUuid = $this->fileRegistry->getPathToUuidMap();

        foreach ($this->textFieldDiscovery->discover() as $field) {
            yield from $this->collectFromField($field, $pathToUuid);
        }
    }

    /**
     * @param array<string, string> $pathToUuid
     * @return iterable<FileReference>
     */
    private function collectFromField(TextContentField $field, array $pathToUuid): iterable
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

        foreach ($result->iterateAssociative() as $row) {
            $content  = $row[$field->column] ?? null;
            $recordId = $field->hasIdColumn ? (int) ($row['id'] ?? 0) : '?';

            if (!\is_string($content) || '' === $content) {
                continue;
            }

            foreach ($this->contentScanner->scan($content) as $match) {
                $uuid = $this->resolveUuid($match, $pathToUuid);

                if (null === $uuid) {
                    continue;
                }

                yield new FileReference(
                    $uuid,
                    new ReferenceEvidence(
                        $field->table,
                        $field->column,
                        $recordId,
                        $this->truncateMatchedValue($match->matchedValue),
                        $match->matchType,
                    ),
                );
            }
        }
    }

    /**
     * @param array<string, string> $pathToUuid
     */
    private function resolveUuid(ContentMatch $match, array $pathToUuid): ?string
    {
        if ($match->isUuid) {
            return $match->extracted;
        }

        return $pathToUuid[$match->extracted] ?? null;
    }

    /**
     * Keep matched-value strings short enough to display in the backend table
     * without line-wrapping. Evidence exists for debugging, not for display of
     * the full raw content.
     */
    private function truncateMatchedValue(string $value, int $max = 120): string
    {
        if (\mb_strlen($value) <= $max) {
            return $value;
        }

        return mb_substr($value, 0, $max - 1) . '…';
    }
}
