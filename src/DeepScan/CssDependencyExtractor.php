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

/**
 * Stateless parser that extracts asset dependency references from CSS/SCSS/Less
 * source text.
 *
 * Four reference families are recognised (processed in priority order so that
 * a path already claimed by a higher-specificity pattern is not double-counted):
 *
 *   1. css_import   — @import "path" or @import 'path'   (excludes url() form,
 *                     which is covered by css_url instead)
 *   2. scss_use     — SCSS @use 'path' (with or without namespace clause)
 *   3. scss_forward — SCSS @forward 'path' (with optional hide/show clause)
 *   4. css_url      — url("path"), url('path'), url(path)
 *
 * Path resolution rules (applied in order):
 *   • External URLs (http/https/ftp/data: or protocol-relative //) → skipped
 *   • SCSS built-in module references (sass:, pkg:) → skipped
 *   • Fragment-only references (#…) → skipped
 *   • Absolute paths starting with / → strip leading slash, check prefix
 *   • Paths already starting with the upload path ("files/…") → used as-is
 *   • All others → resolved relative to the CSS file's directory
 *
 * After resolution, any path that does not start with the upload path prefix
 * is silently discarded (the asset lives outside the DBAFS scope).
 *
 * SCSS extensionless @use / @forward references are resolved to their
 * underscore-prefixed partial form (SCSS convention: "variables" → "_variables.scss").
 * If that path later fails a DBAFS lookup in DependencyGraph it is skipped.
 *
 * Block comments (/* … * /) are stripped before scanning to avoid matching
 * references that are intentionally commented out.
 */
final class CssDependencyExtractor
{
    private const TRUNCATE_AT = 120;

    // @import "path" or @import 'path'  (NOT @import url(...), handled by css_url)
    private const IMPORT_RE = '/@import\s+(["\'])([^"\']+)\1/i';

    // SCSS @use 'path' [as ...] [with (...)]
    private const USE_RE = '/@use\s+(["\'])([^"\']+)\1/i';

    // SCSS @forward 'path' [as ...] [hide|show ...]
    private const FORWARD_RE = '/@forward\s+(["\'])([^"\']+)\1/i';

    // url("path"), url('path'), url(path) — captures the inner path
    private const URL_RE = '/url\s*\(\s*(?:"([^"]+)"|\'([^\']+)\'|([^\'\")\s]+))\s*\)/i';

    // Protocols / schemes that indicate an external or non-filesystem reference.
    private const SKIP_SCHEMES_RE = '/^(?:https?:|ftp:|data:|\/\/|#|sass:|pkg:)/i';

    public function __construct(private readonly string $uploadPath) {}

    /**
     * Extract all resolvable DBAFS asset references from $content.
     *
     * @param string $sourcePath DBAFS-relative path of the CSS file being parsed
     *                           (e.g. "files/css/app.css"), used to resolve relative refs.
     * @return list<CssAssetReference>
     */
    public function extract(string $content, string $sourcePath): array
    {
        $content   = $this->stripBlockComments($content);
        $sourceDir = \dirname($sourcePath); // e.g. "files/css"

        $refs = [];
        $seen = []; // de-duplicate by resolved target path

        $this->extractQuotedPattern(self::IMPORT_RE, $content, $sourceDir, 'css_import', $refs, $seen);
        $this->extractQuotedPattern(self::USE_RE, $content, $sourceDir, 'scss_use', $refs, $seen);
        $this->extractQuotedPattern(self::FORWARD_RE, $content, $sourceDir, 'scss_forward', $refs, $seen);
        $this->extractUrlPattern($content, $sourceDir, $refs, $seen);

        return $refs;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Handles patterns with a single quoted capture group (IMPORT_RE, USE_RE, FORWARD_RE).
     * Group 1 = quote char, Group 2 = path.
     *
     * @param array<string, true> $seen
     * @param list<CssAssetReference> $refs
     */
    private function extractQuotedPattern(
        string $pattern,
        string $content,
        string $sourceDir,
        string $refType,
        array &$refs,
        array &$seen,
    ): void {
        if (!preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return;
        }

        foreach ($matches as $match) {
            $raw    = $match[2][0];  // the path inside the quotes
            $offset = $match[0][1];  // byte offset of the full match

            $this->addRef($raw, $offset, $content, $sourceDir, $refType, $match[0][0], $refs, $seen);
        }
    }

    /**
     * Handles url() references with three capture alternatives (double-quoted,
     * single-quoted, unquoted).
     *
     * @param array<string, true> $seen
     * @param list<CssAssetReference> $refs
     */
    private function extractUrlPattern(
        string $content,
        string $sourceDir,
        array &$refs,
        array &$seen,
    ): void {
        if (!preg_match_all(self::URL_RE, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return;
        }

        foreach ($matches as $match) {
            // One of the three capture groups will be non-empty.
            $raw = ($match[1][0] !== '' ? $match[1][0] : '')
                ?: ($match[2][0] !== '' ? $match[2][0] : '')
                ?: $match[3][0];

            $offset = $match[0][1];

            $this->addRef($raw, $offset, $content, $sourceDir, 'css_url', $match[0][0], $refs, $seen);
        }
    }

    /**
     * Validates, resolves, de-duplicates, and appends one reference.
     *
     * @param array<string, true> $seen
     * @param list<CssAssetReference> $refs
     */
    private function addRef(
        string $raw,
        int $offset,
        string $content,
        string $sourceDir,
        string $refType,
        string $fullMatch,
        array &$refs,
        array &$seen,
    ): void {
        $raw = trim($raw);

        if ('' === $raw) {
            return;
        }

        // Skip external/non-filesystem references.
        if (preg_match(self::SKIP_SCHEMES_RE, $raw)) {
            return;
        }

        $resolved = $this->resolve($raw, $sourceDir, $refType);

        if (null === $resolved) {
            return;
        }

        if (isset($seen[$resolved])) {
            return;
        }

        $seen[$resolved] = true;

        $refs[] = new CssAssetReference(
            $resolved,
            $this->lineOf($content, $offset),
            $refType,
            $this->truncate($fullMatch),
        );
    }

    /**
     * Resolves $raw (a path value from CSS) to a DBAFS-relative path, or null
     * if the path points outside the upload directory.
     */
    private function resolve(string $raw, string $sourceDir, string $refType): ?string
    {
        // Strip query string and fragment before any resolution.
        $raw = (string) preg_replace('/[?#].*$/', '', $raw);
        $raw = trim($raw);

        if ('' === $raw) {
            return null;
        }

        $upload = rtrim($this->uploadPath, '/');

        if ('/' === $raw[0]) {
            // Absolute path: strip leading slash.
            $candidate = ltrim($raw, '/');
        } elseif (str_starts_with($raw, $upload . '/') || $raw === $upload) {
            // Already starts with the upload path segment.
            $candidate = $raw;
        } else {
            // Relative: resolve against the CSS file's directory.
            $candidate = $sourceDir . '/' . $raw;
        }

        $normalized = $this->normalizePath($candidate);

        // After resolution the path must still live inside the upload directory.
        if (!str_starts_with($normalized, $upload . '/')) {
            return null;
        }

        // SCSS extensionless @use / @forward: apply partial convention.
        if (in_array($refType, ['scss_use', 'scss_forward'], true)
            && '' === pathinfo($normalized, PATHINFO_EXTENSION)) {
            return $this->resolveScssPartial($normalized);
        }

        return $normalized;
    }

    /**
     * For an extensionless SCSS module path, try the underscore-prefixed
     * partial form (e.g. "files/scss/variables" → "files/scss/_variables.scss").
     * Falls back to appending ".scss" directly if not a partial-like name.
     */
    private function resolveScssPartial(string $path): string
    {
        $dir  = \dirname($path);
        $base = basename($path);

        // Try _name.scss (standard SCSS partial convention) first.
        return ($dir !== '.' ? $dir . '/' : '') . '_' . $base . '.scss';
    }

    /**
     * Resolve "." and ".." components in a forward-slash path.
     * Returns a clean path with no leading slash.
     */
    private function normalizePath(string $path): string
    {
        $path  = str_replace('\\', '/', $path);
        $parts  = explode('/', $path);
        $result = [];

        foreach ($parts as $part) {
            if ('' === $part || '.' === $part) {
                continue;
            }

            if ('..' === $part) {
                array_pop($result);
            } else {
                $result[] = $part;
            }
        }

        return implode('/', $result);
    }

    private function stripBlockComments(string $content): string
    {
        return (string) preg_replace('!/\*.*?\*/!s', '', $content);
    }

    private function lineOf(string $content, int $offset): int
    {
        return substr_count($content, "\n", 0, $offset) + 1;
    }

    private function truncate(string $value): string
    {
        if (mb_strlen($value) <= self::TRUNCATE_AT) {
            return $value;
        }

        return mb_substr($value, 0, self::TRUNCATE_AT - 1) . '…';
    }
}
