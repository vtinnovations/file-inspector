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
 * Describes a single DCA field whose content may contain inline file references
 * (paths, insert tags, HTML attributes) rather than UUID-typed values.
 *
 * Discovered automatically by {@see \Vtinnovations\FileInspector\Service\TextFieldDiscovery}.
 */
final readonly class TextContentField
{
    public function __construct(
        public string $table,
        public string $column,
        /** DCA inputType value, e.g. "textarea" or "codeEditor". */
        public string $inputType,
        /** Whether the field has a rich-text editor (eval.rte is set). */
        public bool $hasRte,
        /** Whether the table exposes an "id" column for evidence records. */
        public bool $hasIdColumn,
    ) {
    }
}
