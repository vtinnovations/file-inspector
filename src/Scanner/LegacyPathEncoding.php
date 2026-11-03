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

namespace Vtinnovations\FileInspector\Scanner;

/**
 * Maps a path as File Inspector reports it back to the file on disk.
 *
 * FileSystemScanner reports a file name that is not valid UTF-8 (typically Latin-1 from an old
 * Windows FTP client) converted to UTF-8, so it can be shown and serialised. Every action on a
 * selected file must undo that conversion again, or the file can be listed but never deleted,
 * exported, minified or converted.
 */
final class LegacyPathEncoding
{
    /**
     * realpath() of $projectDir/$relativePath, falling back to the Latin-1 spelling of the same
     * name. The fallback is only tried when it round-trips exactly, so a UTF-8 name with
     * characters outside Latin-1 can never be turned into a "?"-substituted name of another file.
     */
    public static function realpath(string $projectDir, string $relativePath): string|false
    {
        $base = rtrim($projectDir, '/\\') . \DIRECTORY_SEPARATOR;
        $real = realpath($base . str_replace('/', \DIRECTORY_SEPARATOR, $relativePath));

        if (false !== $real || !mb_check_encoding($relativePath, 'UTF-8')) {
            return $real;
        }

        $latin1 = mb_convert_encoding($relativePath, 'ISO-8859-1', 'UTF-8');

        if ($latin1 === $relativePath || mb_convert_encoding($latin1, 'UTF-8', 'ISO-8859-1') !== $relativePath) {
            return false;
        }

        return realpath($base . str_replace('/', \DIRECTORY_SEPARATOR, $latin1));
    }
}
