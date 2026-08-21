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

use Doctrine\DBAL\Connection;

/**
 * Automatically purges old scan records and their JSON result files.
 *
 * Two independent retention policies are applied on each call to cleanup():
 *
 *   maxScanCount (default 50)  — keeps only the most recent N scans.
 *                                Older records beyond this limit are deleted.
 *                                Configured via services.yaml; 0 = unlimited.
 *
 *   age policy                 — deletes any scan older than the number of days
 *                                configured by the operator in RetentionStore
 *                                (History page). Disabled when the store's
 *                                "enabled" flag is off or the day count is 0.
 *
 * Safety guarantee: the most recently saved scan is NEVER deleted, even when
 * it would otherwise be caught by the age or count policy. This prevents the
 * edge case where every scan is "too old" and the history becomes empty after
 * a long gap between scans.
 */
final class ScanRetentionManager
{
    private const RESULTS_DIR = 'var/fi_scans';

    public function __construct(
        private readonly Connection $connection,
        private readonly RetentionStore $retentionStore,
        private readonly string $projectDir,
        /** Keep at most this many scans. 0 = unlimited. */
        private readonly int $maxScanCount = 50,
    ) {
    }

    public function cleanup(): void
    {
        $newestId = $this->connection->fetchOne(
            'SELECT id FROM tl_fi_scan ORDER BY id DESC LIMIT 1',
        );

        if (false === $newestId || null === $newestId) {
            return;
        }

        $newestId = (int) $newestId;

        $retention  = $this->retentionStore->load();
        $maxAgeDays = ($retention['enabled'] && $retention['maxAgeDays'] > 0) ? $retention['maxAgeDays'] : 0;

        if ($maxAgeDays > 0) {
            $this->purgeByAge($newestId, $maxAgeDays);
        }

        if ($this->maxScanCount > 0) {
            $this->purgeByCount($newestId);
        }
    }

    private function purgeByAge(int $protectedId, int $maxAgeDays): void
    {
        $cutoff = time() - $maxAgeDays * 86400;

        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM tl_fi_scan WHERE tstamp < ? AND id != ? ORDER BY id ASC',
            [$cutoff, $protectedId],
        );

        $this->deleteScanIds(array_map('intval', $ids));
    }

    private function purgeByCount(int $protectedId): void
    {
        $allIds = $this->connection->fetchFirstColumn(
            'SELECT id FROM tl_fi_scan ORDER BY id DESC',
        );

        if (\count($allIds) <= $this->maxScanCount) {
            return;
        }

        $toDelete = array_map('intval', array_slice($allIds, $this->maxScanCount));
        $toDelete = array_values(array_filter($toDelete, static fn (int $id): bool => $id !== $protectedId));

        $this->deleteScanIds($toDelete);
    }

    /** @param list<int> $ids */
    private function deleteScanIds(array $ids): void
    {
        foreach ($ids as $id) {
            $this->connection->delete('tl_fi_scan', ['id' => $id]);

            $jsonPath = $this->projectDir . '/' . self::RESULTS_DIR . '/' . $id . '.json';

            if (file_exists($jsonPath)) {
                @unlink($jsonPath);
            }
        }
    }
}
