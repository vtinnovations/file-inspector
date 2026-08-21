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

use Vtinnovations\FileInspector\BackendModule\FileInspectorModule;

/*
 * Register the backend module under the "System" group.
 *
 * It has no DataContainer of its own; the `callback` class renders a custom
 * view (the scan results table).
 */
$GLOBALS['BE_MOD']['system']['file_inspector'] = [
    'callback' => FileInspectorModule::class,
];
