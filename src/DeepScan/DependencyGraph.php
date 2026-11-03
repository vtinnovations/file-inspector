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

namespace Vtinnovations\FileInspector\DeepScan;

use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Builds and memoises the CSS asset dependency graph for all CSS, SCSS, and
 * Less files found inside the Contao upload directory.
 *
 * The graph stores two complementary indices:
 *
 *   $edges   (forward)  source CSS path → list<CssAssetReference>
 *   $reverse (backward) target asset path → list<source CSS paths>
 *
 * Both indices are populated by a single pass over the upload directory; the
 * pass happens lazily on the first call to any public method and the result
 * is cached for the lifetime of the service.
 *
 * Chain queries (findChainsTo) walk the reverse index via depth-first search
 * with cycle detection.  The number of returned chains and the maximum walk
 * depth are capped so that deeply nested or cyclic stylesheets cannot consume
 * unbounded memory.
 *
 * CSS files larger than MAX_CSS_BYTES are skipped during the build pass; they
 * are overwhelmingly likely to be compiled/minified bundles whose @import and
 * url() references are already inlined and would not yield meaningful paths.
 */
final class DependencyGraph
{
    /**
     * Skip CSS files larger than 512 KiB.  Compiled/minified stylesheets above
     * this size are unlikely to contain hand-written DBAFS references.
     */
    private const MAX_CSS_BYTES = 512 * 1024;

    /** Maximum number of dependency chains returned by findChainsTo(). */
    private const MAX_CHAINS = 5;

    /** Maximum chain depth to prevent runaway DFS on cyclic @imports. */
    private const MAX_DEPTH = 12;

    /**
     * Forward index: DBAFS-relative source CSS path => list<CssAssetReference>.
     *
     * @var array<string, list<CssAssetReference>>|null
     */
    private ?array $edges = null;

    /**
     * Reverse index: DBAFS-relative target path => list<source CSS paths>.
     *
     * @var array<string, list<string>>|null
     */
    private ?array $reverse = null;

    public function __construct(
        private readonly string $projectDir,
        private readonly string $uploadPath,
        private readonly CssDependencyExtractor $extractor,
    ) {
    }

    // -------------------------------------------------------------------------
    // Public query API
    // -------------------------------------------------------------------------

    /**
     * Direct dependencies of a single CSS source file.
     *
     * @return list<CssAssetReference>
     */
    public function getDependencies(string $sourcePath): array
    {
        $this->ensureBuilt();

        return $this->edges[$sourcePath] ?? [];
    }

    /**
     * Returns the DBAFS-relative paths of all CSS files that have at least one
     * outgoing dependency edge (i.e. they reference other upload-dir assets via
     * url(), @import, etc.).
     *
     * Used by CssDependencyResolver to seed traversal from CSS files that may
     * not appear in the DCA evidence map but are still loaded by the site (e.g.
     * via $GLOBALS['TL_CSS'] or <link> tags in templates).
     *
     * @return list<string>
     */
    public function getAllSourcePaths(): array
    {
        $this->ensureBuilt();

        return array_keys($this->edges);
    }

    /**
     * Finds all dependency chains from CSS roots (files with no CSS parent in
     * this graph) down to $targetPath.
     *
     * Each chain is an ordered list starting at the root and ending at
     * $targetPath, e.g.:
     *
     *   ["files/css/app.css", "files/css/theme.css", "files/fonts/inter.woff2"]
     *
     * At most MAX_CHAINS chains are returned.  Walk depth is capped at
     * MAX_DEPTH to guard against cyclic @import graphs.
     *
     * @return list<list<string>>
     */
    public function findChainsTo(string $targetPath): array
    {
        $this->ensureBuilt();

        $chains  = [];
        $visited = [];

        $this->walkReverse($targetPath, [$targetPath], $chains, $visited);

        return $chains;
    }

    // -------------------------------------------------------------------------
    // Graph construction
    // -------------------------------------------------------------------------

    private function ensureBuilt(): void
    {
        if (null !== $this->edges) {
            return;
        }

        $this->buildGraph();
    }

    private function buildGraph(): void
    {
        $this->edges   = [];
        $this->reverse = [];

        $baseDir = $this->projectDir . \DIRECTORY_SEPARATOR . $this->uploadPath;

        if (!is_dir($baseDir) || is_link($baseDir)) {
            return;
        }

        $maxBytes = self::MAX_CSS_BYTES;

        $finder = (new Finder())
            ->files()
            ->in($baseDir)
            ->name('/\.(css|scss|less)$/i')
            // Exclude compiled/minified stylesheets.
            ->notName('/\.min\.css$/')
            ->followLinks(false)
            // followLinks(false) alone still recurses into symlinked folders; prune them, so a
            // link out of the tree (or to an unreadable one) is neither listed nor walked.
            ->filter(static fn (\SplFileInfo $f): bool => !$f->isLink(), true)
            ->ignoreUnreadableDirs()
            ->ignoreDotFiles(true)
            ->ignoreVCS(true)
            ->filter(static function (SplFileInfo $file) use ($maxBytes): bool {
                return !is_link($file->getPathname()) && $file->getSize() <= $maxBytes;
            });

        $upload = rtrim($this->uploadPath, '/');

        foreach ($finder as $file) {
            $content = @file_get_contents($file->getPathname());

            if (false === $content || '' === $content) {
                continue;
            }

            // Null-byte guard: skip accidentally misnamed binary files.
            if (str_contains(substr($content, 0, 4096), "\0")) {
                continue;
            }

            // Build the DBAFS-relative path ("files/css/app.css").
            $relFilename = str_replace('\\', '/', $file->getRelativePathname());
            $sourcePath  = $upload . '/' . $relFilename;

            $refs = $this->extractor->extract($content, $sourcePath);

            if ([] === $refs) {
                continue;
            }

            $this->edges[$sourcePath] = $refs;

            foreach ($refs as $ref) {
                if (!isset($this->reverse[$ref->targetPath])) {
                    $this->reverse[$ref->targetPath] = [];
                }

                // Avoid duplicate reverse entries (e.g. same @import twice).
                if (!in_array($sourcePath, $this->reverse[$ref->targetPath], true)) {
                    $this->reverse[$ref->targetPath][] = $sourcePath;
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // Chain finder (reverse DFS)
    // -------------------------------------------------------------------------

    /**
     * Depth-first reverse walk from $current back to CSS roots.
     *
     * $currentChain grows from the target toward the root as we recurse, so it
     * must be reversed before being stored in $chains.
     *
     * @param list<string>        $currentChain  chain built so far (target → … → current)
     * @param list<list<string>>  $chains         accumulator for completed chains
     * @param array<string, true> $visited        cycle-detection set for this DFS branch
     */
    private function walkReverse(
        string $current,
        array $currentChain,
        array &$chains,
        array $visited,
    ): void {
        if (\count($chains) >= self::MAX_CHAINS) {
            return;
        }

        $visited[$current] = true;
        $parents           = $this->reverse[$current] ?? [];

        if ([] === $parents || \count($currentChain) >= self::MAX_DEPTH) {
            // $current is a graph root (no CSS parent) or max depth reached.
            // The chain runs from target to root so we reverse it.
            $chains[] = array_reverse($currentChain);
            return;
        }

        foreach ($parents as $parent) {
            if (\count($chains) >= self::MAX_CHAINS) {
                return;
            }

            if (isset($visited[$parent])) {
                // Cycle: treat current as a root for this branch.
                $chains[] = array_reverse($currentChain);
                continue;
            }

            $this->walkReverse($parent, [...$currentChain, $parent], $chains, $visited);
        }
    }
}
