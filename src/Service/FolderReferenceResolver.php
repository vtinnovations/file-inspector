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
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;

/**
 * Resolves folder UUIDs found in the evidence map to individual child-file UUIDs.
 *
 * When a DCA fileTree field stores a folder UUID (common with multiSRC,
 * gallery elements, and download list elements that reference an entire
 * folder), the DCA collector captures the folder's UUID — but the scan only
 * classifies files, not folders.  Without this resolver, every file inside
 * that folder would be reported as "no references found" even though it is
 * implicitly referenced through its parent folder.
 *
 * Algorithm:
 *
 *   1. Load the set of folder UUIDs and their DBAFS paths from tl_files.
 *   2. For each UUID in the evidence map, check whether it belongs to a folder.
 *   3. For each matching folder, query all child files (recursively via path
 *      prefix) and propagate the folder's evidence to every child's UUID.
 *
 * The resolver is called immediately after collectReferences() in both
 * NormalScanRunner and DeepScanRunner, and in ScanJobRunner's collecting_refs
 * tick, so every downstream phase sees the expanded evidence map.
 *
 * Evidence entries created by propagation carry the match type
 * "folder_membership" and record the parent folder path.
 */
final class FolderReferenceResolver
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
    ) {
    }

    /**
     * Expand folder UUIDs in the evidence map to their child-file UUIDs.
     *
     * Returns the same map structure with additional entries for child files.
     * The totals map is updated in parallel.
     *
     * @param array<string, list<ReferenceEvidence|array>> $evidenceMap  uuid → evidence list
     * @param array<string, int>                           $totals       uuid → total count
     * @return array{array<string, list<ReferenceEvidence|array>>, array<string, int>}
     */
    public function resolve(array $evidenceMap, array $totals): array
    {
        if ([] === $evidenceMap) {
            return [$evidenceMap, $totals];
        }

        $this->framework->initialize();

        /** @var StringUtil $stringUtil */
        $stringUtil = $this->framework->getAdapter(StringUtil::class);

        // Step 1: Load all folders from tl_files.
        $folders = $this->loadFolders($stringUtil);

        if ([] === $folders) {
            return [$evidenceMap, $totals];
        }

        // Step 2: Find which evidence-map UUIDs are folders.
        $matchedFolders = [];

        foreach ($evidenceMap as $uuid => $evidence) {
            if (isset($folders[$uuid])) {
                $matchedFolders[$uuid] = $folders[$uuid]; // uuid → folder path
            }
        }

        if ([] === $matchedFolders) {
            return [$evidenceMap, $totals];
        }

        // Step 3: For each matched folder, find child files and propagate evidence.
        $childFileMap = $this->loadChildFiles($matchedFolders, $stringUtil);

        foreach ($childFileMap as $folderUuid => $childUuids) {
            $folderPath     = $matchedFolders[$folderUuid];
            $folderEvidence = $evidenceMap[$folderUuid] ?? [];

            // Build a single propagated evidence item for this folder relationship.
            $propagated = $this->buildPropagatedEvidence($folderPath, $folderEvidence);

            foreach ($childUuids as $childUuid) {
                $childUuid = strtolower($childUuid);

                // Don't overwrite existing direct evidence — only fill in gaps.
                if (isset($evidenceMap[$childUuid])) {
                    continue;
                }

                $evidenceMap[$childUuid] = [$propagated];
                $totals[$childUuid]      = ($totals[$childUuid] ?? 0) + 1;
            }
        }

        return [$evidenceMap, $totals];
    }

    /**
     * Same as resolve() but works with pre-encoded evidence arrays (for ScanJobRunner).
     *
     * @param array<string, list<array>> $evidenceMap  uuid → encoded evidence arrays
     * @param array<string, int>         $totals
     * @return array{array<string, list<array>>, array<string, int>}
     */
    public function resolveEncoded(array $evidenceMap, array $totals): array
    {
        if ([] === $evidenceMap) {
            return [$evidenceMap, $totals];
        }

        $this->framework->initialize();

        /** @var StringUtil $stringUtil */
        $stringUtil = $this->framework->getAdapter(StringUtil::class);

        $folders = $this->loadFolders($stringUtil);

        if ([] === $folders) {
            return [$evidenceMap, $totals];
        }

        $matchedFolders = [];

        foreach ($evidenceMap as $uuid => $evidence) {
            if (isset($folders[$uuid])) {
                $matchedFolders[$uuid] = $folders[$uuid];
            }
        }

        if ([] === $matchedFolders) {
            return [$evidenceMap, $totals];
        }

        $childFileMap = $this->loadChildFiles($matchedFolders, $stringUtil);

        foreach ($childFileMap as $folderUuid => $childUuids) {
            $folderPath = $matchedFolders[$folderUuid];

            $propagated = [
                'table'        => $folderPath,
                'column'       => 'folder',
                'recordId'     => '—',
                'matchedValue' => 'Child of referenced folder ' . $folderPath,
                'matchType'    => 'folder_membership',
            ];

            foreach ($childUuids as $childUuid) {
                $childUuid = strtolower($childUuid);

                if (isset($evidenceMap[$childUuid])) {
                    continue;
                }

                $evidenceMap[$childUuid] = [$propagated];
                $totals[$childUuid]      = ($totals[$childUuid] ?? 0) + 1;
            }
        }

        return [$evidenceMap, $totals];
    }

    /**
     * Load all folder entries from tl_files.
     *
     * @return array<string, string> uuid → path
     */
    private function loadFolders(object $stringUtil): array
    {
        $folders = [];

        $result = $this->connection->executeQuery(
            "SELECT uuid, path FROM tl_files WHERE type = 'folder' AND uuid IS NOT NULL",
        );

        foreach ($result->iterateAssociative() as $row) {
            if (null === $row['uuid'] || '' === $row['path']) {
                continue;
            }

            $uuid = strtolower($stringUtil->binToUuid($row['uuid']));
            $folders[$uuid] = $row['path'];
        }

        return $folders;
    }

    /**
     * For each folder, find all child files (recursively) via path prefix.
     *
     * @param array<string, string> $matchedFolders uuid → folder path
     * @return array<string, list<string>> folderUuid → list of child file UUIDs
     */
    private function loadChildFiles(array $matchedFolders, object $stringUtil): array
    {
        $childFileMap = [];

        foreach ($matchedFolders as $folderUuid => $folderPath) {
            $prefix = rtrim($folderPath, '/') . '/';

            $result = $this->connection->executeQuery(
                "SELECT uuid FROM tl_files WHERE type = 'file' AND uuid IS NOT NULL AND path LIKE ?",
                [$prefix . '%'],
            );

            $childUuids = [];

            foreach ($result->iterateAssociative() as $row) {
                if (null !== $row['uuid']) {
                    $childUuids[] = strtolower($stringUtil->binToUuid($row['uuid']));
                }
            }

            if ([] !== $childUuids) {
                $childFileMap[$folderUuid] = $childUuids;
            }
        }

        return $childFileMap;
    }

    /**
     * Build a ReferenceEvidence for a child file inherited from its parent folder.
     *
     * @param list<ReferenceEvidence|array> $folderEvidence
     */
    private function buildPropagatedEvidence(string $folderPath, array $folderEvidence): ReferenceEvidence
    {
        return new ReferenceEvidence(
            $folderPath,
            'folder',
            '—',
            'Child of referenced folder ' . $folderPath,
            'folder_membership',
        );
    }
}
