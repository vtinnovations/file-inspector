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
 * Walks the project source tree and yields every text-based, non-symlink file
 * that is eligible for deep reference scanning.
 *
 * Only the roots listed in INCLUDED_ROOTS are entered (src, templates, config,
 * vendor, public). Known non-source directories (var, assets, contao-manager,
 * node_modules, …) are excluded at Finder level so they are never traversed.
 * The public/ root additionally excludes the bundles/ sub-tree, which contains
 * cached/minified web assets rather than hand-written file references.
 *
 * Symlinks are never followed. The configurable size limit (default: 5 MiB)
 * stops the iterator from opening oversized files. Skipped file statistics are
 * accumulated per-iteration and exposed via getSkippedFiles() / getSkippedBytes()
 * so callers can report them in the scan summary.
 */
final class SourceFileIterator
{
    /**
     * Directory names excluded everywhere in the tree (any depth).
     * Finder::exclude() matches by base name, not path segment, so these
     * apply beneath every scanned root.
     *
     * @var list<string>
     */
    private const EXCLUDED_DIRS = [
        'var', 'assets', 'contao-manager', 'node_modules',
        'cache', 'logs',
    ];

    /**
     * Additional directories excluded only when scanning public/.
     *
     * @var list<string>
     */
    private const PUBLIC_EXTRA_EXCLUDES = ['bundles'];

    /**
     * Top-level directories scanned, relative to the project root.
     *
     * The 'contao' root covers project-level DCA overrides and legacy templates
     * (contao/dca/, contao/templates/) which are common in Contao 5 projects.
     *
     * @var list<string>
     */
    private const INCLUDED_ROOTS = ['src', 'templates', 'contao', 'config', 'vendor', 'public'];

    /**
     * File extensions treated as text-based source files.
     *
     * @var list<string>
     */
    private const TEXT_EXTENSIONS = [
        'php', 'twig', 'html', 'htm', 'html5',
        'css', 'scss', 'less',
        'js', 'mjs', 'cjs', 'ts',
        'json',
        'yaml', 'yml',
        'xml', 'svg',
        'xlf',
    ];

    /** Fallback maximum file size (5 MiB). Overrideable via constructor. */
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;

    private int $skippedFiles = 0;
    private int $skippedBytes = 0;

    public function __construct(
        private readonly string $projectDir,
        private readonly int $maxSourceFileSizeBytes = self::MAX_FILE_BYTES,
    ) {
    }

    public function getMaxSourceFileSizeBytes(): int
    {
        return $this->maxSourceFileSizeBytes;
    }

    /** Number of source files skipped during the last call to iterate(). */
    public function getSkippedFiles(): int
    {
        return $this->skippedFiles;
    }

    /** Total bytes of source files skipped during the last call to iterate(). */
    public function getSkippedBytes(): int
    {
        return $this->skippedBytes;
    }

    /**
     * @return iterable<SplFileInfo>
     */
    public function iterate(): iterable
    {
        $this->skippedFiles = 0;
        $this->skippedBytes = 0;

        foreach (self::INCLUDED_ROOTS as $root) {
            $dir = $this->projectDir . \DIRECTORY_SEPARATOR . $root;

            if (!is_dir($dir) || is_link($dir)) {
                continue;
            }

            yield from $this->scanRoot($dir, $root);
        }
    }

    /**
     * @return iterable<SplFileInfo>
     */
    private function scanRoot(string $dir, string $rootName): iterable
    {
        $excludes = self::EXCLUDED_DIRS;

        if ('public' === $rootName) {
            $excludes = array_merge($excludes, self::PUBLIC_EXTRA_EXCLUDES);
        }

        $finder = (new Finder())
            ->files()
            ->in($dir)
            ->name($this->namePattern())
            ->notName('/\.(min\.(js|css)|js\.map|css\.map)$/')
            ->notName('composer.lock')
            ->notName('package-lock.json')
            ->notName('yarn.lock')
            ->followLinks(false)
            // Symlinked folders are still read (path repositories, shared themes hold real
            // references); an unreadable one must not abort the whole scan.
            ->ignoreUnreadableDirs()
            ->ignoreDotFiles(true)
            ->ignoreVCS(true)
            ->exclude($excludes)
            ->filter(function (SplFileInfo $file): bool {
                if (is_link($file->getPathname())) {
                    return false;
                }

                $size = $file->getSize();

                if ($size > $this->maxSourceFileSizeBytes) {
                    ++$this->skippedFiles;
                    $this->skippedBytes += $size;
                    return false;
                }

                return true;
            });

        foreach ($finder as $file) {
            yield $file;
        }
    }

    private function namePattern(): string
    {
        $escaped = array_map(static fn (string $e): string => preg_quote($e, '/'), self::TEXT_EXTENSIONS);

        return '/\.(' . implode('|', $escaped) . ')$/i';
    }
}
