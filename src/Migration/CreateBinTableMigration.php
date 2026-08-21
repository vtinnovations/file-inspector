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
 * Creates the tl_fi_bin table backing the recycle bin.
 *
 * When a file is deleted through the cleanup tools its bytes are moved into
 * var/fi_bin/ (rather than unlinked) and one row is written here recording
 * everything needed to restore it "as if nothing happened":
 *
 *   file_row — a JSON snapshot of the complete tl_files row (binary columns
 *              hex-encoded) so the original uuid/pid/meta/importantPart/hash can
 *              be reinstated verbatim, keeping every content reference valid.
 *   bin_path — the file's location inside var/fi_bin/.
 *   status   — pending (recoverable) | restored | purged.
 *
 * Entries never expire automatically; operators clear the bin manually.
 *
 * This migration is idempotent: shouldRun() returns false once the table exists,
 * so re-running the Contao install tool is always safe.
 */
final class CreateBinTableMigration extends AbstractMigration
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function getName(): string
    {
        return 'File Inspector: create recycle-bin table (tl_fi_bin)';
    }

    public function shouldRun(): bool
    {
        return !$this->connection->createSchemaManager()->tablesExist(['tl_fi_bin']);
    }

    public function run(): MigrationResult
    {
        $this->connection->executeStatement(
            <<<'SQL'
            CREATE TABLE tl_fi_bin (
                id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tstamp          INT UNSIGNED NOT NULL DEFAULT 0,
                deleted_at      INT UNSIGNED NOT NULL DEFAULT 0,
                restored_at     INT UNSIGNED NOT NULL DEFAULT 0,
                operator        VARCHAR(255) NOT NULL DEFAULT '',
                batch           VARCHAR(32)  NOT NULL DEFAULT '',
                scan_id         INT UNSIGNED NOT NULL DEFAULT 0,
                path            VARCHAR(1024) NOT NULL DEFAULT '',
                name            VARCHAR(255) NOT NULL DEFAULT '',
                extension       VARCHAR(64)  NOT NULL DEFAULT '',
                size            BIGINT UNSIGNED NOT NULL DEFAULT 0,
                hash            VARCHAR(64)  NOT NULL DEFAULT '',
                uuid            VARCHAR(36)  NOT NULL DEFAULT '',
                file_row        LONGTEXT     NULL,
                bin_path        VARCHAR(255) NOT NULL DEFAULT '',
                status          VARCHAR(10)  NOT NULL DEFAULT 'pending',
                original_status VARCHAR(32)  NOT NULL DEFAULT '',
                PRIMARY KEY (id),
                KEY status_deleted_at (status, deleted_at),
                KEY path (path(768))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        );

        return $this->createResult(true, 'Created tl_fi_bin table for the recycle bin.');
    }
}
