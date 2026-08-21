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
 * Describes a single DCA field that stores one or more UUID file references.
 *
 * Discovered automatically from the loaded DCA definitions; consumed by the
 * reference collectors to know which columns to read.
 */
final readonly class FileReferenceField
{
    public function __construct(
        public string $table,
        public string $column,
        public bool $multiple,
        public string $inputType,
        /** Whether the table exposes an "id" column for evidence records. */
        public bool $hasIdColumn = true,
    ) {
    }
}
