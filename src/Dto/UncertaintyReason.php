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
 * Records one indicator that contributed to classifying a file as UNCERTAIN.
 *
 * Unlike {@see ReferenceEvidence} (which records a confirmed reference),
 * UncertaintyReason records a POSSIBLE reference that cannot be verified
 * automatically because the path is constructed at runtime or is ambiguous.
 *
 * Reason types:
 *
 *   bare_filename         — The file's name appears as a standalone string
 *                           literal (e.g. 'logo.svg') without any path context.
 *                           A single unambiguous match.
 *
 *   partial_path          — A path suffix ending in this filename appears as a
 *                           string literal (e.g. 'images/logo.svg') but without
 *                           the full upload-path prefix.
 *
 *   dynamic_construction  — The filename appears adjacent to a concatenation or
 *                           string-interpolation operator, suggesting the full
 *                           path is assembled at runtime
 *                           (e.g. $dir . '/logo.svg' or "$dir/logo.svg").
 *
 *   ambiguous_match       — The same bare filename (or suffix) belongs to
 *                           multiple files under the upload directory. All
 *                           candidates are marked UNCERTAIN; which one is
 *                           actually referenced cannot be determined statically.
 */
final readonly class UncertaintyReason
{
    public function __construct(
        /**
         * One of: bare_filename, partial_path, dynamic_construction, ambiguous_match.
         * Drives the badge colour and explanation text in the backend UI.
         */
        public string $reasonType,

        /**
         * Where the suspicious pattern was found.
         * Format: "src/Controller/Foo.php:42" for source files.
         */
        public string $location,

        /**
         * The raw matched snippet (truncated to 120 characters) from the source
         * file or database field, giving operators direct context.
         */
        public string $snippet,

        /**
         * Human-readable sentence explaining why the file is considered uncertain
         * due to this specific reason.
         */
        public string $explanation,

        /**
         * For ambiguous_match: the total number of files under the upload
         * directory that share the same basename.  1 for all other reason types.
         */
        public int $candidateCount = 1,
    ) {
    }
}
