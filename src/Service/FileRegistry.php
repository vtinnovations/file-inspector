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

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Vtinnovations\FileInspector\Scanner\FileSystemScanner;

/**
 * Reads Contao's DBAFS table (tl_files) and exposes the mapping between a
 * file's path on disk and its UUID.
 *
 * This is the bridge that lets us turn "a file on disk" into "a UUID that may
 * be referenced somewhere".
 *
 * Files uploaded by FTP and never synchronised have no tl_files row and so no
 * UUID, yet a page can still link to them by path. They get a synthetic key
 * (see {@see unsyncedKey()}) so path references resolve to them like to any
 * other file; otherwise a linked FTP upload is reported as unreferenced.
 */
final class FileRegistry
{
    /** Prefix of the synthetic key of a file that is on disk but not in tl_files. */
    public const UNSYNCED_PREFIX = 'unsynced:';

    /** @var array<string, string>|null Memoised path => uuid map. */
    private ?array $pathToUuidCache = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly ?FileSystemScanner $fileSystemScanner = null,
    ) {
    }

    /** Synthetic, case-stable map key for a file that has no tl_files row. */
    public static function unsyncedKey(string $relativePath): string
    {
        return self::UNSYNCED_PREFIX . sha1($relativePath);
    }

    /** The real UUID behind a map value, or null for a synthetic key / missing value. */
    public static function realUuid(?string $key): ?string
    {
        return null === $key || str_starts_with($key, self::UNSYNCED_PREFIX) ? null : $key;
    }

    /**
     * Returns a map of "relative path" => "lower-case string UUID", plus a
     * synthetic {@see unsyncedKey()} for every file on disk that is missing from
     * tl_files. Use {@see realUuid()} before treating a value as a DBAFS UUID.
     *
     * The map is loaded once per request and shared between all callers (both
     * the DCA collector and the content collector call this). The full map is
     * kept in memory since the file count on a typical Contao site is bounded
     * and the alternative (per-path lookups) would generate N+1 queries.
     *
     * @return array<string, string>
     */
    public function getPathToUuidMap(): array
    {
        if (null !== $this->pathToUuidCache) {
            return $this->pathToUuidCache;
        }

        $this->framework->initialize();

        /** @var StringUtil $stringUtil */
        $stringUtil = $this->framework->getAdapter(StringUtil::class);

        $map = [];

        $result = $this->connection->executeQuery(
            "SELECT path, uuid FROM tl_files WHERE type = 'file' AND uuid IS NOT NULL"
        );

        foreach ($result->iterateAssociative() as $row) {
            if (null === $row['uuid'] || '' === $row['path']) {
                continue;
            }

            $map[$row['path']] = strtolower($stringUtil->binToUuid($row['uuid']));
        }

        foreach ($this->fileSystemScanner?->scan() ?? [] as $item) {
            $map[$item->relativePath] ??= self::unsyncedKey($item->relativePath);
        }

        return $this->pathToUuidCache = $map;
    }
}
