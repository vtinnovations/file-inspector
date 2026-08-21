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

/**
 * Creates the tl_fi_scan table that stores scan history headers.
 *
 * Full scan results are stored as JSON files in var/fi_scans/ by ScanRepository;
 * only the summary row lives in the database so history queries are cheap.
 *
 * The `status` column supports future background-scan infrastructure:
 *   running  — scan is in progress (AJAX long-poll can check this)
 *   complete — scan finished successfully
 *   failed   — scan aborted with an error
 *
 * This migration is idempotent: shouldRun() returns false when the table already
 * exists, so re-running the Contao install tool is always safe.
 */
final class CreateScanTablesMigration extends AbstractMigration
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function getName(): string
    {
        return 'File Inspector: create scan history table (tl_fi_scan)';
    }

    public function shouldRun(): bool
    {
        return !$this->connection->createSchemaManager()->tablesExist(['tl_fi_scan']);
    }

    public function run(): MigrationResult
    {
        $this->connection->executeStatement(
            <<<'SQL'
            CREATE TABLE tl_fi_scan (
                id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tstamp          INT UNSIGNED NOT NULL DEFAULT 0,
                mode            VARCHAR(10)  NOT NULL DEFAULT 'normal',
                status          VARCHAR(10)  NOT NULL DEFAULT 'complete',
                operator        VARCHAR(255) NOT NULL DEFAULT '',
                duration_ms     INT UNSIGNED NOT NULL DEFAULT 0,
                total_files     INT UNSIGNED NOT NULL DEFAULT 0,
                referenced_count    INT UNSIGNED NOT NULL DEFAULT 0,
                uncertain_count     INT UNSIGNED NOT NULL DEFAULT 0,
                unreferenced_count  INT UNSIGNED NOT NULL DEFAULT 0,
                unreferenced_bytes  BIGINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        );

        return $this->createResult(true, 'Created tl_fi_scan table for scan history.');
    }
}
