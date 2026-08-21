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

/*
 * Table tl_fi_scan — scan history headers.
 *
 * This DCA exists solely to register the table with Contao's schema updater so
 * the install tool does not treat it as an orphan and issue a DROP statement.
 * The table has no backend DataContainer; rows are written exclusively by
 * ScanRepository and read by the File Inspector backend module.
 *
 * Full scan results are stored as JSON files in var/fi_scans/ and are NOT
 * represented here.
 */
$GLOBALS['TL_DCA']['tl_fi_scan'] = [
    'config' => [
        'sql' => [
            'keys' => [
                'id' => 'primary',
            ],
        ],
    ],
    'fields' => [
        'id' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'autoincrement' => true],
        ],
        'tstamp' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'mode' => [
            'sql' => ['type' => 'string', 'length' => 10, 'default' => 'normal'],
        ],
        'status' => [
            'sql' => ['type' => 'string', 'length' => 10, 'default' => 'complete'],
        ],
        'operator' => [
            'sql' => ['type' => 'string', 'length' => 255, 'default' => ''],
        ],
        'duration_ms' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'total_files' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'referenced_count' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'uncertain_count' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'unreferenced_count' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'unreferenced_bytes' => [
            'sql' => ['type' => 'bigint', 'unsigned' => true, 'default' => 0],
        ],
        'skipped_source_files' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'skipped_source_bytes' => [
            'sql' => ['type' => 'bigint', 'unsigned' => true, 'default' => 0],
        ],
        'metadata_json' => [
            'sql' => 'mediumtext DEFAULT NULL',
        ],
    ],
];
