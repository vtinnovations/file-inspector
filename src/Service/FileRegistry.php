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

/**
 * Reads Contao's DBAFS table (tl_files) and exposes the mapping between a
 * file's path on disk and its UUID.
 *
 * This is the bridge that lets us turn "a file on disk" into "a UUID that may
 * be referenced somewhere". Files that are not registered in tl_files simply
 * have no UUID and can therefore never be referenced through the DBAFS.
 */
final class FileRegistry
{
    /** @var array<string, string>|null Memoised path => uuid map. */
    private ?array $pathToUuidCache = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
    ) {
    }

    /**
     * Returns a map of "relative path" => "lower-case string UUID".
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

        return $this->pathToUuidCache = $map;
    }
}
