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

namespace Vtinnovations\FileInspector\Scanner;

use Vtinnovations\FileInspector\Dto\ContentMatch;

/**
 * Stateless regex-based scanner that extracts file references from arbitrary
 * text/HTML content.
 *
 * Seven pattern families are recognised (in priority order):
 *
 *   1. insert_tag_uuid   — {{file|image|picture|download|media|figure|link|link_url|link_open::UUID[|opts]}}
 *   2. insert_tag_path   — {{file|image|picture|download|media|figure|link|link_url|link_open::files/…[|opts]}}
 *   3. html_attribute    — src="files/…", href="files/…", poster="files/…", data-src="files/…" …
 *   4. html_srcset       — srcset="files/… 400w, files/… 800w"
 *   5. css_url           — url("files/…"), url(files/…) …
 *   6. meta_content      — <meta … content="…files/…"> (Open Graph, Twitter Cards)
 *   7. bare_path         — any `files/…` that was not already captured above
 *
 * Every extracted path is decoded (HTML entities, percent-escapes) before it is
 * returned, see {@see normalizePath()}.
 *
 * Patterns are built at construction time (once per container boot) from the
 * configured upload path, so non-standard upload directories are supported.
 *
 * @see \Vtinnovations\FileInspector\Collector\ContentFileReferenceCollector
 */
final class ContentScanner
{
    private const UUID_RE = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** @var list<array{string, string}> [match type, compiled regex] in priority order */
    private readonly array $patterns;

    public function __construct(string $uploadPath)
    {
        $p = preg_quote(rtrim($uploadPath, '/') . '/', '/');

        // Insert tag types: Contao core insert tags that reference files by UUID or path.
        // file, image, picture, download, media — classic Contao insert tags.
        // figure — Contao 5 responsive image insert tag.
        // link, link_url, link_open — link insert tags that can reference file nodes.
        $insertTags = 'file|image|picture|download|media|figure|link|link_url|link_open';

        // HTML attributes that commonly contain file paths.
        // src, href — standard HTML.
        // poster — <video> poster image.
        // data-src, data-href, data-url, data-poster, data-image, data-background — lazy loading, galleries, lightboxes.
        $htmlAttrs = 'src|href|poster|data-src|data-href|data-url|data-poster|data-image|data-background';

        // Optional scheme + host, so "https://example.com/files/…" and "//cdn/files/…" resolve
        // through the quoted patterns too. Any host is accepted: a false "referenced" only keeps a
        // file, a false "unreferenced" can get it deleted.
        $host = '(?:(?:https?:)?\/\/[^\/"\'\s<>]+)?';

        // Quoted values (attributes, url("…")) run to the closing quote, so file names with
        // literal spaces are captured whole. `\1` is the opening quote (or its entity).
        $quotedPath = '(?<path>' . $p . '(?:(?!\1)[^?#\r\n<>]){1,500})';

        $this->patterns = [
            ['insert_tag_uuid', '/\{\{(?:' . $insertTags . ')::(?<path>' . self::UUID_RE . ')(?:\|[^}]*)?\}\}/i'],
            ['insert_tag_path', '/\{\{(?:' . $insertTags . ')::(?<path>' . $p . '[^|}]{1,500})(?:\|[^}]*)?\}\}/i'],
            ['html_attribute', '/(?:' . $htmlAttrs . ')\s*=\s*(["\'])\s*' . $host . '(?:[.\/]{0,10})?' . $quotedPath . '/i'],
            ['html_srcset', '/srcset=["\'][^"\']*?(?:[.\/]{0,10})?(?<path>' . $p . '[^\s,?"\'#]{1,500})/i'],
            // Inside a style="…" attribute, rich-text editors entity-encode the quotes of url().
            ['css_url', '/url\s*\(\s*(["\']|&quot;|&#0*39;|&apos;)\s*' . $host . '(?:[.\/]{0,10})?' . $quotedPath . '/i'],
            ['css_url', '/url\s*\(\s*' . $host . '(?:[.\/]{0,10})?(?<path>' . $p . '[^"\')\s?#]{1,500})\s*\)/i'],
            ['meta_content', '/content=["\'](?:[^"\']*?)(?<path>' . $p . '[^"\'?\s#]{1,500})["\'](?=[^>]*>)/i'],
            // Unquoted text cannot tell a space inside a name from the end of the path, so spaces
            // stay excluded here; percent-escapes and non-ASCII (UTF-8 bytes) are allowed.
            ['bare_path', '/(?<![a-zA-Z0-9_\\\\])(?:\/)?(?<path>' . $p . '[a-zA-Z0-9_\-\.\/%~+\x80-\xFF]+\.[a-zA-Z0-9]{2,10})(?![a-zA-Z0-9_\/\\\\])/i'],
        ];
    }

    /**
     * Scan a single string of content and return all distinct file references.
     *
     * Results are de-duplicated by extracted value: if the same UUID or path is
     * matched by multiple patterns (e.g. both an insert tag and a bare path in
     * the same content) only the highest-priority pattern is kept.
     *
     * @return list<ContentMatch>
     */
    public function scan(string $content): array
    {
        if ('' === $content) {
            return [];
        }

        $matches = [];
        $seenExtracted = [];

        foreach ($this->patterns as [$type, $regex]) {
            if (!preg_match_all($regex, $content, $found, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($found as $hit) {
                $isUuid = 'insert_tag_uuid' === $type;
                $extracted = $isUuid
                    ? strtolower($hit['path'])
                    : $this->normalizePath($hit['path']);

                // Skip if a higher-priority pattern already claimed this value.
                if (isset($seenExtracted[$extracted])) {
                    continue;
                }

                $seenExtracted[$extracted] = true;
                $matches[] = new ContentMatch($type, $hit[0], $isUuid, $extracted);
            }

            // For srcset, extract additional paths from the same attribute value.
            // The regex captures only the first path; the rest are comma-separated
            // entries with optional width/pixel-density descriptors.
            if ('html_srcset' === $type) {
                $matches = array_merge($matches, $this->extractSrcsetPaths($content, $seenExtracted));
            }
        }

        return $matches;
    }

    /**
     * Extract additional file paths from srcset attribute values.
     *
     * srcset values contain comma-separated entries like:
     *   "files/img/photo-400w.jpg 400w, files/img/photo-800w.jpg 800w"
     *
     * @param array<string, true> $seenExtracted Already-seen extracted values (by reference)
     * @return list<ContentMatch>
     */
    private function extractSrcsetPaths(string $content, array &$seenExtracted): array
    {
        $extra = [];

        // Match the full srcset attribute value (between quotes).
        if (!preg_match_all('/srcset=["\']([^"\']+)["\']/i', $content, $srcsetValues)) {
            return [];
        }

        foreach ($srcsetValues[1] as $srcsetValue) {
            // Split on commas to get individual entries.
            $entries = preg_split('/\s*,\s*/', $srcsetValue);

            if (false === $entries) {
                continue;
            }

            foreach ($entries as $entry) {
                $entry = trim($entry);

                if ('' === $entry) {
                    continue;
                }

                // Each entry is "path [descriptor]" — take only the path (first token).
                $parts = preg_split('/\s+/', $entry, 2);
                $path  = $this->normalizePath($parts[0] ?? '');

                // Must start with the upload path prefix (bare_path requirement).
                if ('' === $path || isset($seenExtracted[$path])) {
                    continue;
                }

                $seenExtracted[$path] = true;
                $extra[] = new ContentMatch('html_srcset', $entry, false, $path);
            }
        }

        return $extra;
    }

    /**
     * Turn a raw path as written in content into the form tl_files stores it in.
     *
     * Rich-text editors write "Weender Visite.pdf" as "Weender%20Visite.pdf" and "&" as "&amp;",
     * while tl_files.path holds the plain name — without decoding, every file with a space, an
     * umlaut or an ampersand in its name looks unreferenced.
     */
    public function normalizePath(string $path): string
    {
        // Entities first: "&#39;" contains a "#" that the fragment strip below would cut at.
        $path = html_entity_decode($path, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        // Strip query-string and fragment.
        $path = (string) preg_replace('/[?#].*$/', '', $path);
        // Normalise directory separators.
        $path = str_replace('\\', '/', $path);

        if (str_contains($path, '%')) {
            $decoded = rawurldecode($path);

            // A literal "%" in a name decodes to garbage bytes; keep the raw form then.
            if (mb_check_encoding($decoded, 'UTF-8')) {
                $path = $decoded;
            }
        }

        // Strip scheme + host, leading slashes and relative components
        // ("https://example.com/files/…", "/files/…", "../../files/…" → "files/…").
        $path = (string) preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//[^/]+~i', '', $path);
        $path = (string) preg_replace('~^(?:/|\.\.?/)+~', '', $path);

        return rtrim(trim($path), '/');
    }
}
