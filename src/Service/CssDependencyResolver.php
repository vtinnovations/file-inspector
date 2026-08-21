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

use Vtinnovations\FileInspector\DeepScan\DependencyGraph;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;

/**
 * Post-processing step that applies CSS dependency transitivity to the
 * evidence map produced by the reference collectors.
 *
 * Algorithm (BFS over the dependency graph):
 *
 *   1. Seed a queue with every CSS/SCSS/Less file that is already present
 *      in $evidenceMap (i.e. directly referenced by the database or by source
 *      code found during the deep scan).
 *   2. For each queued CSS file, fetch its direct dependencies from
 *      DependencyGraph.
 *   3. For each dependency, resolve its UUID through the FileRegistry path→UUID
 *      map and add it to $evidenceMap with evidence that records:
 *        • the source CSS file and line number
 *        • the original CSS token (url(...) / @import …)
 *        • the full dependency chain from the first referenced CSS root
 *   4. If a dependency is itself a CSS file, enqueue it for further traversal.
 *   5. Repeat until the queue is empty (visited set prevents re-processing).
 *
 * Only assets whose owning CSS file is transitively reachable from a directly
 * referenced CSS file are marked; CSS files that are never referenced by
 * anything are not traversed, so their dependencies are not added to the map.
 *
 * Evidence is capped at MAX_EVIDENCE_PER_FILE items per UUID (same cap that
 * UnusedFileScanner applies during initial collection).
 */
final class CssDependencyResolver
{
    private const CSS_EXTENSIONS = ['css', 'scss', 'less'];

    public function __construct(
        private readonly DependencyGraph $graph,
        private readonly FileRegistry $fileRegistry,
    ) {
    }

    /**
     * Enrich $evidenceMap with transitively-referenced assets.
     *
     * Existing evidence lists are treated as opaque: this method only counts
     * them (for the per-file cap) and appends new ReferenceEvidence instances
     * to them — it never reads an existing item's properties. Callers that
     * store evidence in a non-object wire format (see ScanJobRunner) may rely
     * on this and pass those lists through undecoded.
     *
     * @param array<string, list<ReferenceEvidence>> $evidenceMap  uuid => evidence list
     * @return array<string, list<ReferenceEvidence>>              enriched map
     */
    public function resolve(array $evidenceMap): array
    {
        $pathToUuid = $this->fileRegistry->getPathToUuidMap();
        $uuidToPath = array_flip($pathToUuid); // built once; O(n) not O(n*m)

        $queue   = []; // CSS file paths pending traversal
        $visited = []; // cycle-prevention: path => true

        // Seed: every CSS/SCSS/Less file that is already referenced.
        foreach ($evidenceMap as $uuid => $_) {
            $path = $uuidToPath[$uuid] ?? null;
            if (null !== $path && $this->isCss($path)) {
                $queue[] = $path;
            }
        }

        while ([] !== $queue) {
            $cssPath = array_shift($queue);

            if (isset($visited[$cssPath])) {
                continue;
            }

            $visited[$cssPath] = true;

            foreach ($this->graph->getDependencies($cssPath) as $dep) {
                $targetUuid = $pathToUuid[$dep->targetPath] ?? null;

                if (null === $targetUuid) {
                    // Asset is not registered in tl_files — cannot be classified.
                    continue;
                }

                if (!isset($evidenceMap[$targetUuid])) {
                    $evidenceMap[$targetUuid] = [];
                }

                if (\count($evidenceMap[$targetUuid]) < UnusedFileScanner::MAX_EVIDENCE_PER_FILE) {
                    $evidenceMap[$targetUuid][] = new ReferenceEvidence(
                        $cssPath,
                        'css_dependency',
                        $dep->line,
                        $this->buildMatchedValue($dep->rawValue, $dep->targetPath),
                        $dep->referenceType,
                    );
                }

                // Enqueue CSS dependencies for transitive traversal.
                if ($this->isCss($dep->targetPath) && !isset($visited[$dep->targetPath])) {
                    $queue[] = $dep->targetPath;
                }
            }
        }

        return $evidenceMap;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Construct the matchedValue string stored in ReferenceEvidence.
     *
     * For direct dependencies (single hop) the raw CSS token is sufficient.
     * For transitive dependencies a chain suffix is appended so operators can
     * follow the reference trail without needing to open each CSS file:
     *
     *   url('../fonts/inter.woff2') [chain: files/css/app.css → files/css/theme.css → files/fonts/inter.woff2]
     */
    private function buildMatchedValue(string $rawValue, string $targetPath): string
    {
        $chains = $this->graph->findChainsTo($targetPath);

        if ([] === $chains) {
            return $rawValue;
        }

        // Only append the chain when it has more than two nodes (root → target
        // directly) to avoid redundant output for simple single-hop references.
        $longestChain = $chains[array_key_last($chains)];
        foreach ($chains as $c) {
            if (\count($c) > \count($longestChain)) {
                $longestChain = $c;
            }
        }

        if (\count($longestChain) <= 2) {
            return $rawValue;
        }

        $chainStrings = array_map(
            static fn (array $chain): string => implode(' → ', $chain),
            $chains,
        );

        $chainLabel = implode(' | ', $chainStrings);

        // Truncate very long chain labels so the evidence cell stays readable.
        if (mb_strlen($chainLabel) > 200) {
            $chainLabel = mb_substr($chainLabel, 0, 199) . '…';
        }

        return $rawValue . ' [chain: ' . $chainLabel . ']';
    }

    private function isCss(string $path): bool
    {
        return in_array(
            strtolower(pathinfo($path, PATHINFO_EXTENSION)),
            self::CSS_EXTENSIONS,
            true,
        );
    }
}
