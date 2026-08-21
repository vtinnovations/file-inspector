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
 * A database reference to a file — one referencing record surfaced read-only in
 * the File Usage Explorer, enriched for non-technical operators.
 *
 * In addition to the raw table/column/record id, this DTO carries:
 *   • a friendly table name and the record's own title (when resolvable);
 *   • a content hierarchy (e.g. Page → Article → Content Element) so the
 *     operator can locate the record visually;
 *   • a ready-to-use Contao backend edit URL when the table is editable.
 */
final readonly class DbUsageReference
{
    /**
     * @param list<array{typeLabel: string, title: ?string, table: string, id: int, editUrl: ?string, isTarget: bool}> $hierarchy
     *        Top-down breadcrumb of the referencing record and its parents.
     *        The last node (isTarget = true) is the record holding the reference.
     */
    public function __construct(
        /** The tl_* table the reference was found in. */
        public string $table,
        /** Friendly, translatable display name for the table. */
        public string $friendlyTable,
        /** The referencing record's id. */
        public int $recordId,
        /** The record's own title/headline, or null when not resolvable. */
        public ?string $recordTitle,
        /** Plain-language description of how the file is referenced. */
        public string $friendlyKind,
        /** The DCA column the reference was found in. */
        public string $column,
        /** The raw matched value recorded during the scan. */
        public string $matchedValue,
        /** Contao backend edit URL (opens in a new tab), or null when unsupported. */
        public ?string $editUrl,
        public array $hierarchy = [],
    ) {
    }
}
