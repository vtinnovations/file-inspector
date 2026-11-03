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

namespace Vtinnovations\FileInspector\Enum;

enum ScanMode: string
{
    case Normal = 'normal';
    case Deep   = 'deep';

    /** Uses the backend language when it is loaded; English otherwise (CLI, tests). */
    public function label(): string
    {
        return match ($this) {
            self::Normal => $GLOBALS['TL_LANG']['FI']['mode_normal_label'] ?? 'Normal Scan',
            self::Deep   => $GLOBALS['TL_LANG']['FI']['mode_deep_label'] ?? 'Deep Scan',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Normal => $GLOBALS['TL_LANG']['FI']['mode_normal_desc']
                ?? 'Checks file fields, page content, templates, your own code, stylesheets and every other database field that names a file. Fast and safe for large sites.',
            self::Deep   => $GLOBALS['TL_LANG']['FI']['mode_deep_desc']
                ?? 'Also scans PHP, Twig, JS, CSS and other source files, including dynamic references. Slower but finds more.',
        };
    }
}
