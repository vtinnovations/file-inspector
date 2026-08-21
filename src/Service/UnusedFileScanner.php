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

namespace Vtinnovations\FileInspector\Service;

use Vtinnovations\FileInspector\Dto\ScanReport;
use Vtinnovations\FileInspector\Enum\ScanMode;
use Vtinnovations\FileInspector\Runner\DeepScanRunner;
use Vtinnovations\FileInspector\Runner\NormalScanRunner;

/**
 * Public entry point for triggering a file scan.
 *
 * This class is now a thin dispatcher: it holds the shared evidence-cap
 * constant and delegates to one of two scan runners depending on the requested
 * mode:
 *
 *   ScanMode::Normal → NormalScanRunner
 *     Database-only (DCA file fields + HTML/text content).
 *     Single-pass, no source-file traversal, no CSS graph, no uncertainty.
 *     Memory-proportional to the evidence map and DBAFS row count.
 *
 *   ScanMode::Deep → DeepScanRunner
 *     All of the above PLUS project source files (PHP, Twig, JS, CSS, …),
 *     CSS transitive dependency resolution, and uncertainty analysis.
 *     Requires buffering the full file list for two-pass classification.
 *
 * Keeping the separation here means Pro/free feature gating later is a single
 * check on $mode rather than scattered guard conditions throughout the pipeline.
 */
final class UnusedFileScanner
{
    /**
     * Maximum number of confirmed-reference evidence items stored per UUID.
     * Caps memory usage for heavily-referenced assets (e.g. a site logo
     * appearing in thousands of page records).
     *
     * Referenced by both runners and CssDependencyResolver — defined here as
     * the canonical single source of truth.
     */
    public const MAX_EVIDENCE_PER_FILE = 10;

    public function __construct(
        private readonly NormalScanRunner $normalRunner,
        private readonly DeepScanRunner $deepRunner,
    ) {
    }

    public function scan(ScanMode $mode = ScanMode::Normal): ScanReport
    {
        return match ($mode) {
            ScanMode::Normal => $this->normalRunner->run(),
            ScanMode::Deep   => $this->deepRunner->run(),
        };
    }
}
