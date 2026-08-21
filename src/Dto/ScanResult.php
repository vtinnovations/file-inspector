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

use Vtinnovations\FileInspector\Enum\FileStatus;

/**
 * The outcome of evaluating one file against all discovered references.
 *
 * Exactly one of $evidence or $uncertaintyReasons will be non-empty, depending
 * on the assigned status:
 *
 *   REFERENCED          → $evidence populated, $uncertaintyReasons empty
 *   UNCERTAIN           → $evidence empty,     $uncertaintyReasons populated
 *   NO_REFERENCES_FOUND → both empty
 */
final readonly class ScanResult
{
    /**
     * @param list<ReferenceEvidence>  $evidence           Up to MAX_EVIDENCE_PER_FILE confirmed references.
     * @param list<UncertaintyReason>  $uncertaintyReasons Up to MAX_REASONS_PER_FILE uncertainty indicators.
     * @param int                      $totalEvidenceCount Total confirmed references before the cap was applied.
     *                                                     When equal to count($evidence) the cap was not hit.
     *                                                     Display as "Used 173 times (showing first 10)" when > cap.
     */
    public function __construct(
        public string $path,
        public int $size,
        public \DateTimeImmutable $modifiedAt,
        public FileStatus $status,
        /** Resolved Contao DBAFS UUID, or null if the file is not registered. */
        public ?string $uuid = null,
        public array $evidence = [],
        public array $uncertaintyReasons = [],
        public int $totalEvidenceCount = 0,
    ) {
    }
}
