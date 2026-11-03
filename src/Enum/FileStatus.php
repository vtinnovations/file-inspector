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

/**
 * Classification assigned to each file after a full scan.
 *
 *   REFERENCED          — at least one confirmed reference was found in the
 *                         database (UUID field, insert tag, HTML attribute, CSS
 *                         url() / @import) or in a project source file.
 *
 *   UNCERTAIN           — no confirmed reference was found, but the file's name
 *                         (or a partial path ending in its name) appears in
 *                         source code in a dynamic or ambiguous context that
 *                         cannot be resolved statically.  Review before deleting.
 *
 *   NO_REFERENCES_FOUND — no reference of any kind was detected.  These files
 *                         are the primary candidates for deletion, though a
 *                         final manual review is always recommended.
 */
enum FileStatus: string
{
    case Referenced = 'REFERENCED';
    case Uncertain = 'UNCERTAIN';
    case NoReferencesFound = 'NO_REFERENCES_FOUND';

    /** Uses the backend language when it is loaded; English otherwise (CLI, tests). */
    public function label(): string
    {
        return match ($this) {
            self::Referenced        => $GLOBALS['TL_LANG']['FI']['info_status_referenced'] ?? 'Referenced',
            self::Uncertain         => $GLOBALS['TL_LANG']['FI']['info_status_uncertain'] ?? 'Uncertain',
            self::NoReferencesFound => $GLOBALS['TL_LANG']['FI']['info_status_no_refs'] ?? 'No references found',
        };
    }

}
