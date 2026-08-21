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
 * A reference to a file found inside a template (Twig / HTML5) — surfaced
 * read-only in the File Usage Explorer.
 *
 * Templates are not editable from the backend, so this DTO carries no edit URL;
 * the explorer offers a "Copy path" action instead.
 */
final readonly class TemplateUsageReference
{
    public function __construct(
        /** Project-relative path, e.g. "templates/ce_hero.html.twig". */
        public string $relativePath,
        /** Absolute filesystem path (project dir + relative path). */
        public string $fullPath,
        /** Line number the reference was found on, or null when unknown. */
        public ?int $line,
        /** The raw matched snippet recorded during the scan. */
        public string $matchedValue,
        /** Technical match-type classifier. */
        public string $matchType,
    ) {
    }
}
