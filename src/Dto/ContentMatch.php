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
 * A single regex hit produced by {@see \Vtinnovations\FileInspector\Scanner\ContentScanner}.
 *
 * @internal Only used between ContentScanner and the collectors that resolve its matches.
 */
final readonly class ContentMatch
{
    public function __construct(
        /**
         * One of: insert_tag_uuid, insert_tag_path, html_attribute, css_url, bare_path.
         * Matches the matchType values in {@see ReferenceEvidence}.
         */
        public string $matchType,
        /** The full matched raw string, used verbatim in ReferenceEvidence::matchedValue. */
        public string $matchedValue,
        /** True when $extracted is a string UUID; false when it is a file path. */
        public bool $isUuid,
        /** The normalised UUID string or the cleaned relative file path. */
        public string $extracted,
    ) {
    }
}
