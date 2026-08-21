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
 * Five pattern families are recognised (in priority order):
 *
 *   1. insert_tag_uuid   — {{file|image|picture|download|media::UUID[|opts]}}
 *   2. insert_tag_path   — {{file|image|picture|download|media::files/…[|opts]}}
 *   3. html_attribute    — src="files/…", href="files/…", data-src="files/…" …
 *   4. css_url           — url("files/…"), url(files/…) …
 *   5. bare_path         — any `files/…` that was not already captured above
 *
 * Patterns are built at construction time (once per container boot) from the
 * configured upload path, so non-standard upload directories are supported.
 *
 * @see \Vtinnovations\FileInspector\Collector\ContentFileReferenceCollector
 */
final class ContentScanner
{
    private const UUID_RE = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** @var array<string, string> name => compiled regex */
    private readonly array $patterns;

    public function __construct(string $uploadPath)
    {
        $p = preg_quote(rtrim($uploadPath, '/') . '/', '/');

        $this->patterns = [
            'insert_tag_uuid' => '/\{\{(?:file|image|picture|download|media)::('. self::UUID_RE .')(?:\|[^}]*)?\}\}/i',
            'insert_tag_path' => '/\{\{(?:file|image|picture|download|media)::(' . $p . '[^|}]{1,500})(?:\|[^}]*)?\}\}/i',
            'html_attribute'  => '/(?:src|href|data-src|data-href|data-url)=["\'](?:[.\/]{0,4})?(' . $p . '[^"\'?\s#]{1,500})/i',
            'css_url'         => '/url\s*\(\s*["\']?(?:[.\/]{0,4})?(' . $p . '[^"\')\s?#]{1,500})["\']?\s*\)/i',
            'bare_path'       => '/(?<![a-zA-Z0-9_\/\\\\])(' . $p . '[a-zA-Z0-9_\-\.\/]+\.[a-zA-Z0-9]{2,10})(?![a-zA-Z0-9_\/\\\\])/i',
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

        foreach ($this->patterns as $type => $regex) {
            if (!preg_match_all($regex, $content, $found, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($found as $hit) {
                $isUuid = 'insert_tag_uuid' === $type;
                $extracted = $isUuid
                    ? strtolower($hit[1])
                    : $this->normalizePath($hit[1]);

                // Skip if a higher-priority pattern already claimed this value.
                if (isset($seenExtracted[$extracted])) {
                    continue;
                }

                $seenExtracted[$extracted] = true;
                $matches[] = new ContentMatch($type, $hit[0], $isUuid, $extracted);
            }
        }

        return $matches;
    }

    private function normalizePath(string $path): string
    {
        // Strip query-string and fragment.
        $path = (string) preg_replace('/[?#].*$/', '', $path);
        // Normalise directory separators.
        $path = str_replace('\\', '/', $path);
        // Strip leading relative components (e.g. "../../files/…" → "files/…").
        $path = (string) preg_replace('|^(?:\.\.?/)+|', '', $path);

        return rtrim($path, '/');
    }
}
