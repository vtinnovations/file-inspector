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
 * A single file reference emitted by a {@see \Vtinnovations\FileInspector\Collector\ReferenceCollectorInterface}.
 *
 * Pairs a lower-case string UUID with the evidence that produced it so the
 * orchestrator can attach provenance information to each scan result.
 */
final readonly class FileReference
{
    public function __construct(
        /** Lower-case string UUID (8-4-4-4-12). */
        public string $uuid,
        /** Where this reference was found. */
        public ReferenceEvidence $evidence,
    ) {
    }
}
