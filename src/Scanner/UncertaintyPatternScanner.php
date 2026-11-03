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

/**
 * Stateless scanner that extracts filename-like quoted string literals from
 * arbitrary text content and classifies the context in which each was found.
 *
 * The scanner deliberately extracts ALL potential filename strings; the caller
 * is responsible for filtering by whether the extracted name actually matches
 * a known file in the upload directory.  This keeps the scanner reusable and
 * avoids injecting the file registry here.
 *
 * Three context types are emitted:
 *
 *   dynamic_construction  — the quoted string appears directly adjacent to a
 *                           concatenation operator (. in PHP, + in JS/TS) or
 *                           inside a PHP-style string-interpolation context
 *                           ($var = 'name.ext', `${dir}/name.ext`), indicating
 *                           that the full path is most likely assembled at
 *                           runtime.
 *
 *   partial_path          — the matched string contains at least one path
 *                           separator (/), meaning it is a suffix of the full
 *                           path but does not include the upload-directory
 *                           prefix.
 *
 *   bare_filename         — a standalone filename literal with no path context
 *                           and no adjacent concatenation.
 *
 * Each hit is returned as an associative array:
 *
 *   matched  (string) — the string content between the quotes
 *   basename (string) — normalised lower-case basename (last path component)
 *   line     (int)    — 1-based line number within $content
 *   type     (string) — one of the three context types above
 *   snippet  (string) — raw source snippet (truncated, includes surrounding chars)
 *
 * Known limitations
 * -----------------
 * • PHP/JS string interpolation WITHOUT surrounding quotes (e.g. "$dir/logo.svg"
 *   where the variable is at the start) is not detected; only quoted string
 *   literals are scanned.
 * • Heredoc / nowdoc blocks are not specially handled.
 * • Strings spanning multiple lines are not matched.
 * • CSS/HTML inside PHP strings is scanned as plain text; the CSS dependency
 *   engine handles CSS files separately.
 */
final class UncertaintyPatternScanner
{
    private const TRUNCATE_AT = 120;

    /**
     * Minimum number of characters before the dot that counts as a "filename" —
     * prevents matching version numbers like "1.0" or single-letter artifacts.
     */
    private const MIN_NAME_LENGTH = 2;

    /**
     * Context window (in bytes) inspected before/after each match to detect
     * concatenation and interpolation patterns.
     */
    private const CONTEXT_WINDOW = 80;

    /**
     * Regex that captures quoted filename-like string literals.
     *
     * Capture groups:
     *   1 — the opening quote character (' or ")
     *   2 — the full string content (optional partial path + filename.ext)
     *   3 — the file extension (for extension-family decisions by the caller)
     *
     * The pattern requires:
     *   • At least MIN_NAME_LENGTH characters before the dot
     *   • A dot followed by 2–10 alphanumeric extension characters
     *   • Optional leading path components separated by /
     *   • No backslashes (excludes PHP FQCNs like App\Controller\Foo)
     *   • Not preceded or followed by / or \ (avoids matching mid-path segments)
     *
     * Delimited with "~": the /x comments contain "/", which would end a "/"-delimited
     * pattern early — preg_match_all() then fails and no uncertainty is ever reported.
     */
    private const FILENAME_RE = '~
        (?<![\/\\\\a-zA-Z0-9_])       # not preceded by path or identifier chars
        ([\'"])                         # group 1: opening quote
        (                              # group 2: the string content
            (?:[a-zA-Z0-9_\-%]+\/)*   # optional partial path components
            [a-zA-Z0-9_\-.% ]{2,}     # filename stem (≥ MIN_NAME_LENGTH chars)
            \.                         # dot separator
            ([a-zA-Z0-9]{2,10})       # group 3: extension
        )
        \1                             # matching closing quote
        (?![\/\\\\])                   # not followed by / or \ (mid-path guard)
    ~x';

    /**
     * Patterns that indicate concatenation context immediately BEFORE a match.
     * Any of these in the preceding context window → dynamic_construction.
     *
     *   \.\s*$     — PHP  dot operator:  $dir . 'name.ext'
     *   \+\s*$     — JS/TS plus operator: dir + 'name.ext'
     *   \$\w+\s*=\s*$  — variable assignment: $img = 'name.ext' (stored for later use)
     *   \$\{[^}]*$ — PHP template interpolation: "{$dir}/"
     *   `[^`]*\$   — JS backtick with interpolation: `${dir}/
     */
    private const CONCAT_BEFORE_RE = '/(?:\.\s*|\+\s*|\$\w+\s*=\s*|\$\{[^}]*|`[^`]*\$)$/';

    /**
     * Patterns that indicate concatenation context immediately AFTER a match.
     *
     *   ^\s*\.   — PHP dot operator:  'name.ext' . $ext
     *   ^\s*\+   — JS/TS:             'name.ext' + suffix
     *   ^\s*\.=  — PHP append-assign: $path .= 'name.ext'
     */
    private const CONCAT_AFTER_RE = '/^\s*(?:\.=?|\+)/';

    public function __construct(private readonly string $uploadPath) {}

    /**
     * Scan $content for filename-like quoted strings.
     *
     * Strings that already start with the upload-path prefix are skipped here
     * because they are handled as direct references by ContentScanner; only
     * partial/bare names are extracted for uncertainty analysis.
     *
     * @return list<array{matched: string, basename: string, line: int, type: string, snippet: string}>
     */
    public function scan(string $content): array
    {
        if ('' === $content) {
            return [];
        }

        $hits   = [];
        $seen   = []; // deduplicate by normalised basename within one file

        if (!preg_match_all(self::FILENAME_RE, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $upload = rtrim($this->uploadPath, '/') . '/';

        foreach ($matches as $m) {
            $fullMatch = $m[0][0]; // the full regex match including quotes
            $offset    = (int) $m[0][1];
            $matched   = $m[2][0]; // string content between quotes

            // Skip if this is actually a full DBAFS path — already handled.
            if (str_starts_with($matched, $upload)) {
                continue;
            }

            // Skip external URLs and data URIs.
            if (preg_match('/^(?:https?:|ftp:|data:|\/\/|#)/i', $matched)) {
                continue;
            }

            $basename = strtolower(basename($matched));

            // Skip very short or obviously non-filename basenames.
            if (strlen($basename) < self::MIN_NAME_LENGTH + 2) { // name + dot + 2-char ext
                continue;
            }

            // Only report each distinct basename once per source file to keep
            // the evidence list short; additional occurrences add little value.
            if (isset($seen[$basename])) {
                continue;
            }

            $seen[$basename] = true;

            $type    = $this->classifyContext($content, $offset, $fullMatch, $matched);
            $line    = $this->lineOf($content, $offset);
            $snippet = $this->buildSnippet($content, $offset, $fullMatch);

            $hits[] = [
                'matched'  => $matched,
                'basename' => $basename,
                'line'     => $line,
                'type'     => $type,
                'snippet'  => $snippet,
            ];
        }

        return $hits;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function classifyContext(string $content, int $offset, string $fullMatch, string $matched): string
    {
        // Partial path: the matched string contains a path separator.
        $hasPathSep = str_contains($matched, '/');

        $before = substr($content, max(0, $offset - self::CONTEXT_WINDOW), min(self::CONTEXT_WINDOW, $offset));
        $after  = substr($content, $offset + strlen($fullMatch), self::CONTEXT_WINDOW);

        $isDynamic = preg_match(self::CONCAT_BEFORE_RE, $before)
                  || preg_match(self::CONCAT_AFTER_RE, $after);

        if ($isDynamic) {
            return 'dynamic_construction';
        }

        return $hasPathSep ? 'partial_path' : 'bare_filename';
    }

    private function lineOf(string $content, int $offset): int
    {
        return substr_count($content, "\n", 0, $offset) + 1;
    }

    private function buildSnippet(string $content, int $matchOffset, string $fullMatch): string
    {
        $snippetStart  = max(0, $matchOffset - 20);
        $snippetLength = 20 + strlen($fullMatch) + 20;
        $raw           = substr($content, $snippetStart, $snippetLength);
        // Collapse whitespace runs to keep the snippet readable.
        $raw = (string) preg_replace('/\s+/', ' ', $raw);

        if (mb_strlen($raw) <= self::TRUNCATE_AT) {
            return $raw;
        }

        return mb_substr($raw, 0, self::TRUNCATE_AT - 1) . '…';
    }
}
