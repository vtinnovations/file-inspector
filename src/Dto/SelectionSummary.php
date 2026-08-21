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
 * Validated, enriched snapshot of a user's file selection.
 *
 * Built by {@see \Vtinnovations\FileInspector\Service\CleanupService::buildSummary()} from raw POST
 * input. Only paths that pass the upload-directory containment check, exist on disk as regular files,
 * and are not symlinks survive into $files. File sizes are read from disk at validation time.
 *
 * This DTO is the single source of truth for the delete pipeline:
 *   POST fi_delete → buildSummary() (validates against the current filesystem)
 *                     → passed to deleteFiles(), which moves the files to the bin.
 *
 * The Export & Delete flow uses the same DTO for its own two-step confirmation.
 */
final readonly class SelectionSummary
{
    /**
     * @param list<array{path: string, absolutePath: string, size: int, status: string}> $files
     *        Each entry is a validated file. 'status' is one of FileStatus::value strings.
     */
    public function __construct(
        public int $totalCount,
        public int $totalBytes,
        public int $uncertainCount,
        public array $files,
    ) {
    }
}
