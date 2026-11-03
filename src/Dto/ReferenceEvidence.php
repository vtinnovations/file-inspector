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
 * Records where exactly a file reference was found during a scan.
 *
 * Each unique (table, column, recordId, matchType) combination that links back
 * to a file produces one ReferenceEvidence instance. Evidence is surfaced in
 * the backend so operators know *why* a file is considered referenced before
 * deciding whether to keep or delete it.
 */
final readonly class ReferenceEvidence
{
    public function __construct(
        /** The tl_* table the reference was found in, e.g. "tl_content". */
        public string $table,
        /** The column name, e.g. "text" or "singleSRC". */
        public string $column,
        /** Value of the id column of the referencing row, or "?" if the table has no id. */
        public int|string $recordId,
        /** The matched raw value (binary/string UUID, insert-tag, path snippet). */
        public string $matchedValue,
        /**
         * Classifier for the match — one of:
         *   dca_file_field   — fileTree / file-picker UUID field
         *   insert_tag_uuid  — {{file|image|…::UUID}}
         *   insert_tag_path  — {{file|image|…::files/…}}
         *   html_attribute   — src="files/…" / href="files/…"
         *   css_url          — url(files/…) (also used for CSS dependency evidence)
         *   bare_path        — files/… appearing as plain text
         *   css_import       — @import "…" in a CSS file
         *   scss_use         — @use '…' in a SCSS file
         *   scss_forward     — @forward '…' in a SCSS file
         *   source_*         — any of the above found in a project source file
         *                      or Contao template
         */
        public string $matchType,
    ) {
    }

    /**
     * Single-line human-readable description for the backend table.
     *
     * Three rendering modes:
     *   source_* match types  — "path/to/file.php:42"   (source or template file)
     *   css_* / scss_* types  — "files/css/app.css:15"  (CSS dependency)
     *   all others            — "tl_content.text (ID 7)" (database reference)
     */
    public function describe(): string
    {
        if (str_starts_with($this->matchType, 'source_')
            || str_starts_with($this->matchType, 'css_')
            || str_starts_with($this->matchType, 'scss_')) {
            return sprintf('%s:%s', $this->table, $this->recordId);
        }

        return sprintf('%s.%s (ID %s)', $this->table, $this->column, $this->recordId);
    }

    /**
     * Stable key identifying the *location* of this reference, used to drop
     * duplicate evidence (e.g. the same insert-tag appearing twice in one field,
     * or a CSS dependency re-discovered through several import paths).
     *
     * Two evidence items that share a signature point at the same place and the
     * same kind of match, so only the first needs to be kept.
     */
    public function signature(): string
    {
        return $this->table . '|' . $this->column . '|' . $this->recordId . '|' . $this->matchType;
    }
}
