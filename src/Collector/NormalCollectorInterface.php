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
 * Marker interface for collectors that run in both Normal and Deep scan modes.
 *
 * Implementations scan the database: DCA fileTree/file-picker fields and
 * text/HTML content columns.  These are fast and safe to run on every scan
 * because they only touch the database, not the source-code tree.
 */
interface NormalCollectorInterface extends ReferenceCollectorInterface
{
}
