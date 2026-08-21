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

namespace Vtinnovations\FileInspector\DeepScan;

/**
 * Represents one resolved dependency edge in the CSS asset graph.
 *
 * Produced by {@see CssDependencyExtractor} and stored inside
 * {@see DependencyGraph}. The source (CSS file that contains the reference)
 * is tracked as the key in DependencyGraph::$edges — it is not repeated here
 * to keep the DTO small and allocation cheap.
 */
final readonly class CssAssetReference
{
    public function __construct(
        /**
         * DBAFS-relative path of the referenced asset after all path
         * components are resolved (e.g. "files/fonts/inter.woff2").
         * The path is normalised: no leading slash, no ".." components,
         * forward slashes only.
         */
        public string $targetPath,

        /** 1-based line number of the reference inside the source CSS file. */
        public int $line,

        /**
         * How the reference was expressed in the CSS source:
         *   css_url      — url() function
         *   css_import   — @import "path"
         *   scss_use     — SCSS @use 'path'
         *   scss_forward — SCSS @forward 'path'
         */
        public string $referenceType,

        /**
         * The original verbatim CSS token (truncated to 120 characters) used
         * as the "matched value" in ReferenceEvidence so operators can see the
         * exact construct that created the dependency.
         */
        public string $rawValue,
    ) {
    }
}
