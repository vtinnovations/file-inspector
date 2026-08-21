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

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal Scan',
            self::Deep   => 'Deep Scan',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Normal => 'Checks DCA file fields and HTML/text content only. Fast and safe for large sites.',
            self::Deep   => 'Also scans PHP, Twig, JS, CSS and other source files for dynamic references. Slower but finds more.',
        };
    }
}
