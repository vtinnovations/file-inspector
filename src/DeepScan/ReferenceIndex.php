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

use Vtinnovations\FileInspector\Scanner\ContentScanner;

/**
 * Builds — and memoises — a reverse index that maps every extracted reference
 * value (a lower-case string UUID or a normalised relative file path) to the
 * list of source-file locations where it was found.
 *
 * The index is built by a single linear pass over all files yielded by
 * SourceFileIterator.  Subsequent calls to build() return the in-memory cache
 * without touching the file system again, so the expensive walk happens at
 * most once per container request regardless of how many collectors query it.
 *
 * Hit entries are small arrays carrying:
 *   file         — project-relative path to the source file
 *   line         — 1-based line number of the match (0 when not locatable)
 *   matchType    — ContentScanner match type prefixed with "source_"
 *   matchedValue — matched raw string, truncated to TRUNCATE_AT characters
 *   isUuid       — true when the extracted value is a UUID; false for paths
 *
 * Binary files and files that cannot be read are silently skipped.
 */
final class ReferenceIndex
{
    private const TRUNCATE_AT = 120;

    /**
     * @var array<string, list<array{
     *   file: string,
     *   line: int,
     *   matchType: string,
     *   matchedValue: string,
     *   isUuid: bool,
     * }>>|null
     */
    private ?array $cache = null;

    public function __construct(
        private readonly SourceFileIterator $iterator,
        private readonly ContentScanner $contentScanner,
        private readonly string $projectDir,
    ) {
    }

    /**
     * Returns the full reference index, building it on first invocation.
     *
     * @return array<string, list<array{
     *   file: string,
     *   line: int,
     *   matchType: string,
     *   matchedValue: string,
     *   isUuid: bool,
     * }>>
     */
    public function build(): array
    {
        if (null !== $this->cache) {
            return $this->cache;
        }

        $index = [];
        $base  = rtrim(str_replace('\\', '/', $this->projectDir), '/') . '/';

        foreach ($this->iterator->iterate() as $file) {
            $content = $this->safeRead($file->getPathname());

            if (null === $content) {
                continue;
            }

            // Compute the path relative to the project root (e.g. "src/Foo.php")
            // rather than the Finder-internal relative path (e.g. "Foo.php").
            $absolute = str_replace('\\', '/', $file->getPathname());
            $relPath  = str_starts_with($absolute, $base)
                ? substr($absolute, \strlen($base))
                : $absolute;

            $this->indexContent($content, $relPath, $index);

            // Explicitly release the file content string before the next
            // iteration so the GC can collect it without waiting for a cycle.
            unset($content);
        }

        return $this->cache = $index;
    }

    /**
     * Runs ContentScanner on $content and appends every hit to $index.
     *
     * @param array<string, list<array{file: string, line: int, matchType: string, matchedValue: string, isUuid: bool}>> $index
     */
    private function indexContent(string $content, string $relPath, array &$index): void
    {
        $matches = $this->contentScanner->scan($content);

        if ([] === $matches) {
            return;
        }

        foreach ($matches as $match) {
            if (!isset($index[$match->extracted])) {
                $index[$match->extracted] = [];
            }

            $index[$match->extracted][] = [
                'file'         => $relPath,
                'line'         => $this->lineOf($content, $match->matchedValue),
                'matchType'    => 'source_' . $match->matchType,
                'matchedValue' => $this->truncate($match->matchedValue),
                'isUuid'       => $match->isUuid,
            ];
        }
    }

    /**
     * Reads a file into a string, returning null when the file is unreadable
     * or contains null bytes in its first 8 KiB (binary-file heuristic).
     */
    private function safeRead(string $path): ?string
    {
        $content = @file_get_contents($path);

        if (false === $content || '' === $content) {
            return null;
        }

        // A null byte in the opening chunk is a reliable sign of a binary
        // (compiled, compressed, or encoded) file that will not yield
        // text-based DBAFS references.
        if (str_contains(substr($content, 0, 8192), "\0")) {
            return null;
        }

        return $content;
    }

    /**
     * Returns the 1-based line number of the first occurrence of $needle.
     * Returns 0 when the needle is not found (should not happen in practice,
     * since ContentScanner matched it in the same string).
     */
    private function lineOf(string $content, string $needle): int
    {
        $pos = strpos($content, $needle);

        if (false === $pos) {
            return 0;
        }

        // substr_count with $offset and $length counts only within [0, $pos).
        return substr_count($content, "\n", 0, $pos) + 1;
    }

    private function truncate(string $value): string
    {
        if (mb_strlen($value) <= self::TRUNCATE_AT) {
            return $value;
        }

        return mb_substr($value, 0, self::TRUNCATE_AT - 1) . '…';
    }
}
