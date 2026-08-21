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

namespace Vtinnovations\FileInspector\Migration;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;

/**
 * Adds three columns to tl_fi_scan that support new features:
 *
 *   skipped_source_files — count of Deep Scan source files skipped due to size limit.
 *   skipped_source_bytes — total bytes of those skipped files.
 *   metadata_json        — JSON snapshot of the scan configuration at scan time.
 *
 * All columns have safe defaults so existing rows are unaffected. The migration
 * is idempotent: shouldRun() returns false when all three columns already exist.
 */
final class AddScanMetadataColumnsMigration extends AbstractMigration
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function getName(): string
    {
        return 'File Inspector: add skipped-source-file stats and metadata_json columns to tl_fi_scan';
    }

    public function shouldRun(): bool
    {
        $schemaManager = $this->connection->createSchemaManager();

        if (!$schemaManager->tablesExist(['tl_fi_scan'])) {
            return false;
        }

        $columns = array_keys($schemaManager->listTableColumns('tl_fi_scan'));

        return !\in_array('skipped_source_files', $columns, true)
            || !\in_array('skipped_source_bytes', $columns, true)
            || !\in_array('metadata_json', $columns, true);
    }

    public function run(): MigrationResult
    {
        $schemaManager = $this->connection->createSchemaManager();
        $columns       = array_keys($schemaManager->listTableColumns('tl_fi_scan'));
        $messages      = [];

        if (!\in_array('skipped_source_files', $columns, true)) {
            $this->connection->executeStatement(
                'ALTER TABLE tl_fi_scan ADD COLUMN skipped_source_files INT UNSIGNED NOT NULL DEFAULT 0',
            );
            $messages[] = 'Added skipped_source_files column.';
        }

        if (!\in_array('skipped_source_bytes', $columns, true)) {
            $this->connection->executeStatement(
                'ALTER TABLE tl_fi_scan ADD COLUMN skipped_source_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0',
            );
            $messages[] = 'Added skipped_source_bytes column.';
        }

        if (!\in_array('metadata_json', $columns, true)) {
            $this->connection->executeStatement(
                'ALTER TABLE tl_fi_scan ADD COLUMN metadata_json MEDIUMTEXT DEFAULT NULL',
            );
            $messages[] = 'Added metadata_json column.';
        }

        return $this->createResult(true, implode(' ', $messages));
    }
}
