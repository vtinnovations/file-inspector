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

namespace Vtinnovations\FileInspector\Collector;

/**
 * Marker interface for collectors that only run in Deep Scan mode.
 *
 * Implementations walk project source files (PHP, Twig, JS, CSS, …) and
 * extract file references from them.  Because source-file scanning is slow
 * and memory-intensive, these collectors are excluded from Normal scans.
 */
interface DeepScanCollectorInterface extends ReferenceCollectorInterface
{
}
