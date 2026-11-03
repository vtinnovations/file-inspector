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

use Vtinnovations\FileInspector\DeepScan\CssAssetReference;
use Vtinnovations\FileInspector\DeepScan\DependencyGraph;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Dto\UncertaintyReason;

/**
 * Post-processing step that applies CSS dependency transitivity to the
 * evidence map produced by the reference collectors.
 *
 * Two passes over the dependency graph (BFS, a shared visited set prevents cycles):
 *
 *   1. Confirmed: start from every CSS/SCSS/Less file already in $evidenceMap
 *      (referenced by the database, a template or source code). Every asset
 *      reachable from one gets ReferenceEvidence recording the source CSS file,
 *      line, original token and — for transitive hops — the chain. It is
 *      REFERENCED.
 *   2. Unconfirmed: every remaining stylesheet that loads upload-dir assets.
 *      Nothing references it, yet it may be loaded in a way no collector sees
 *      ($GLOBALS['TL_CSS'] in a bundle, a CDN rule, …). Calling it and its
 *      assets REFERENCED would make unused CSS impossible to clean up; calling
 *      them unreferenced could break a site. They become UNCERTAIN instead:
 *      shown for review, never silently offered as safe to delete.
 *
 * Evidence and reasons are capped at MAX_EVIDENCE_PER_FILE items per file
 * (same cap that UnusedFileScanner applies during initial collection).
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
     * Enrich $evidenceMap with transitively-referenced assets (pass 1 only).
     *
     * @param array<string, list<ReferenceEvidence>> $evidenceMap uuid => evidence list
     * @return array<string, list<ReferenceEvidence>>             enriched map
     */
    public function resolve(array $evidenceMap): array
    {
        return $this->resolveWithUncertainty($evidenceMap)[0];
    }

    /**
     * Both passes: the enriched evidence map, plus uncertainty reasons for every
     * unreferenced stylesheet and for assets reachable only through one.
     *
     * Existing evidence lists are treated as opaque: this method only counts
     * them (for the per-file cap) and appends new ReferenceEvidence instances
     * to them — it never reads an existing item's properties. Callers that
     * store evidence in a non-object wire format (see ScanJobRunner) may rely
     * on this and pass those lists through undecoded.
     *
     * @param array<string, list<ReferenceEvidence>> $evidenceMap uuid => evidence list
     * @return array{0: array<string, list<ReferenceEvidence>>, 1: array<string, list<UncertaintyReason>>}
     */
    public function resolveWithUncertainty(array $evidenceMap): array
    {
        $pathToUuid = $this->fileRegistry->getPathToUuidMap();
        $uuidToPath = array_flip($pathToUuid); // built once; O(n) not O(n*m)
        $visited    = [];

        // Pass 1 — stylesheets something actually references.
        $queue = [];
        foreach ($evidenceMap as $uuid => $_) {
            $path = $uuidToPath[$uuid] ?? null;
            if (null !== $path && $this->isCss($path)) {
                $queue[] = $path;
            }
        }

        $this->walk($queue, $visited, $pathToUuid, function (string $targetUuid, CssAssetReference $dep, string $cssPath) use (&$evidenceMap): void {
            $evidenceMap[$targetUuid] ??= [];

            if (\count($evidenceMap[$targetUuid]) < UnusedFileScanner::MAX_EVIDENCE_PER_FILE) {
                $evidenceMap[$targetUuid][] = new ReferenceEvidence(
                    $cssPath,
                    'css_dependency',
                    $dep->line,
                    $this->buildMatchedValue($dep->rawValue, $dep->targetPath),
                    $dep->referenceType,
                );
            }
        });

        // Pass 2 — stylesheets nothing references, and what only they load.
        $uncertainty = [];
        foreach ($this->graph->getAllSourcePaths() as $cssPath) {
            $cssUuid = $pathToUuid[$cssPath] ?? null;

            if (isset($visited[$cssPath]) || null === $cssUuid || isset($evidenceMap[$cssUuid])) {
                continue;
            }

            $uncertainty[$cssUuid][] = new UncertaintyReason(
                'unreferenced_stylesheet',
                $cssPath,
                basename($cssPath),
                $this->lang(
                    'rsn_unreferenced_stylesheet',
                    'Nothing references this stylesheet, so it may be unused. It could still be loaded in a way File Inspector cannot detect (for example from a bundle). Check before deleting.',
                ),
            );

            $this->walk([$cssPath], $visited, $pathToUuid, function (string $targetUuid, CssAssetReference $dep, string $source) use (&$evidenceMap, &$uncertainty): void {
                if (isset($evidenceMap[$targetUuid])
                    || \count($uncertainty[$targetUuid] ?? []) >= UnusedFileScanner::MAX_EVIDENCE_PER_FILE) {
                    return;
                }

                $uncertainty[$targetUuid][] = new UncertaintyReason(
                    'via_unreferenced_stylesheet',
                    $source . ':' . $dep->line,
                    $dep->rawValue,
                    sprintf(
                        $this->lang(
                            'rsn_via_unreferenced_stylesheet',
                            'Only used by the stylesheet "%s", which nothing references. If that stylesheet is unused, this file is too.',
                        ),
                        basename($source),
                    ),
                );
            });
        }

        return [$evidenceMap, $uncertainty];
    }

    /**
     * BFS from $queue, calling $onDependency(targetKey, dependency, sourceCss) for every
     * dependency that is a file under the upload directory.
     *
     * @param list<string>                                 $queue
     * @param array<string, true>                          $visited
     * @param array<string, string>                        $pathToUuid
     * @param callable(string, CssAssetReference, string): void $onDependency
     */
    private function walk(array $queue, array &$visited, array $pathToUuid, callable $onDependency): void
    {
        while ([] !== $queue) {
            $cssPath = array_shift($queue);

            if (isset($visited[$cssPath])) {
                continue;
            }

            $visited[$cssPath] = true;

            foreach ($this->graph->getDependencies($cssPath) as $dep) {
                $targetUuid = $pathToUuid[$dep->targetPath] ?? null;

                if (null !== $targetUuid) {
                    $onDependency($targetUuid, $dep, $cssPath);
                }

                if ($this->isCss($dep->targetPath) && !isset($visited[$dep->targetPath])) {
                    $queue[] = $dep->targetPath;
                }
            }
        }
    }

    /** Backend language when loaded (explanations are shown in the UI); English otherwise. */
    private function lang(string $key, string $fallback): string
    {
        return $GLOBALS['TL_LANG']['FI'][$key] ?? $fallback;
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
