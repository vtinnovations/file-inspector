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
 * A reference to a file found inside a project source file (PHP, JS, CSS,
 * SCSS, YAML, XML, …) — surfaced read-only in the File Usage Explorer.
 *
 * The originating {@see ReferenceEvidence} stores the source file path in its
 * `table` field and the line number in `recordId`; this DTO presents those in
 * a display-friendly shape grouped by language/type.
 */
final readonly class SourceUsageReference
{
    public function __construct(
        /** Project-relative path of the source file, e.g. "src/EventListener/PageListener.php". */
        public string $relativePath,
        /** Line number the reference was found on, or null when unknown. */
        public ?int $line,
        /** The raw matched snippet (path or insert-tag) recorded during the scan. */
        public string $matchedValue,
        /** Technical match-type classifier (e.g. "source_html_attribute"). */
        public string $matchType,
    ) {
    }
}
