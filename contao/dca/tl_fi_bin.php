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
 * Table tl_fi_bin — recycle-bin entries.
 *
 * This DCA exists solely to register the table with Contao's schema updater so
 * the install tool does not treat it as an orphan and issue a DROP statement.
 * The table has no backend DataContainer; rows are written exclusively by
 * BinStore and read by the File Inspector backend module.
 *
 * The key names below are chosen to match, field for field, the CREATE TABLE
 * statement in CreateBinTableMigration so the schema updater never sees a diff.
 *
 * The deleted file's bytes are stored in var/fi_bin/ and are NOT represented
 * here.
 */
$GLOBALS['TL_DCA']['tl_fi_bin'] = [
    'config' => [
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'status,deleted_at' => 'index',
                'path' => 'index',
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
        'deleted_at' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'restored_at' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'operator' => [
            'sql' => ['type' => 'string', 'length' => 255, 'default' => ''],
        ],
        'batch' => [
            'sql' => ['type' => 'string', 'length' => 32, 'default' => ''],
        ],
        'scan_id' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'path' => [
            'sql' => ['type' => 'string', 'length' => 1024, 'default' => ''],
        ],
        'name' => [
            'sql' => ['type' => 'string', 'length' => 255, 'default' => ''],
        ],
        'extension' => [
            'sql' => ['type' => 'string', 'length' => 64, 'default' => ''],
        ],
        'size' => [
            'sql' => ['type' => 'bigint', 'unsigned' => true, 'default' => 0],
        ],
        'hash' => [
            'sql' => ['type' => 'string', 'length' => 64, 'default' => ''],
        ],
        'uuid' => [
            'sql' => ['type' => 'string', 'length' => 36, 'default' => ''],
        ],
        'file_row' => [
            'sql' => 'longtext NULL',
        ],
        'bin_path' => [
            'sql' => ['type' => 'string', 'length' => 255, 'default' => ''],
        ],
        'status' => [
            'sql' => ['type' => 'string', 'length' => 10, 'default' => 'pending'],
        ],
        'original_status' => [
            'sql' => ['type' => 'string', 'length' => 32, 'default' => ''],
        ],
    ],
];
