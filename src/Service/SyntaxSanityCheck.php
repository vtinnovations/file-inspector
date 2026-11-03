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

/**
 * A conservative structural check run before a file is minified.
 *
 * The minifier does not parse its input, so a file that is already broken comes out
 * broken *and* harder to repair (one line, comments gone). This check catches the common
 * damage — an unclosed or mismatched bracket, an unterminated string, comment or template
 * literal — while skipping over strings, comments and JavaScript regex literals so their
 * contents never count.
 *
 * It is not a parser. When it is unsure it errs towards "looks broken": the cost of that is
 * a valid file left un-minified, never a damaged one.
 */
final class SyntaxSanityCheck
{
    private const PAIRS = [')' => '(', ']' => '[', '}' => '{'];

    /** After these keywords a "/" starts a regex literal, not a division. */
    private const REGEX_AFTER_WORDS = ['return', 'typeof', 'case', 'do', 'else', 'in', 'of', 'new', 'delete', 'void', 'throw', 'instanceof', 'yield', 'await'];

    /**
     * Null when the content looks structurally sound, otherwise a short English
     * description of the first problem, with its 1-based line number.
     */
    public static function problem(string $extension, string $content): ?string
    {
        return 'js' === strtolower($extension) ? self::checkJs($content) : self::checkCss($content);
    }

    private static function checkCss(string $s): ?string
    {
        $stack = [];
        $len   = \strlen($s);

        for ($i = 0; $i < $len; ++$i) {
            $c = $s[$i];

            if ('/' === $c && '*' === ($s[$i + 1] ?? '')) {
                $end = strpos($s, '*/', $i + 2);
                if (false === $end) {
                    return 'unterminated comment starting on line ' . self::line($s, $i);
                }
                $i = $end + 1;
                continue;
            }

            if ('"' === $c || "'" === $c) {
                $end = self::stringEnd($s, $i, $c);
                if (null === $end) {
                    return 'unterminated string on line ' . self::line($s, $i);
                }
                $i = $end;
                continue;
            }

            $err = self::bracket($s, $i, $stack);
            if (null !== $err) {
                return $err;
            }
        }

        return self::unclosed($s, $stack);
    }

    private static function checkJs(string $s): ?string
    {
        /** @var list<array{string, int}> $stack bracket and offset; "`" marks a template literal's "${" */
        $stack = [];
        $len   = \strlen($s);
        $prev   = '';    // last significant character outside strings/comments
        $word   = '';    // last identifier, for "return /re/" style regexes
        $inWord = false; // whether the previous character continued that identifier

        for ($i = 0; $i < $len; ++$i) {
            $c = $s[$i];

            // Comments.
            if ('/' === $c && '/' === ($s[$i + 1] ?? '')) {
                $end = strpos($s, "\n", $i);
                $i   = false === $end ? $len : $end;
                continue;
            }
            if ('/' === $c && '*' === ($s[$i + 1] ?? '')) {
                $end = strpos($s, '*/', $i + 2);
                if (false === $end) {
                    return 'unterminated comment starting on line ' . self::line($s, $i);
                }
                $i = $end + 1;
                continue;
            }

            // Strings.
            if ('"' === $c || "'" === $c) {
                $end = self::stringEnd($s, $i, $c);
                if (null === $end) {
                    return 'unterminated string on line ' . self::line($s, $i);
                }
                $i      = $end;
                $prev   = $c;
                $word   = '';
                $inWord = false;
                continue;
            }

            // Template literal (also re-entered when a "${…}" closes).
            if ('`' === $c || ('}' === $c && '`' === (end($stack)[0] ?? null))) {
                if ('}' === $c) {
                    array_pop($stack);
                }
                $j = $i + 1;
                for (; $j < $len; ++$j) {
                    if ('\\' === $s[$j]) {
                        ++$j;
                        continue;
                    }
                    if ('`' === $s[$j]) {
                        break;
                    }
                    if ('$' === $s[$j] && '{' === ($s[$j + 1] ?? '')) {
                        $stack[] = ['`', $j];
                        ++$j;
                        break;
                    }
                }
                if ($j >= $len) {
                    return 'unterminated template literal on line ' . self::line($s, $i);
                }
                $i      = $j;
                $prev   = '`';
                $word   = '';
                $inWord = false;
                continue;
            }

            // Regex literal: only where an expression can start.
            if ('/' === $c && ('' === $prev || str_contains('(,=:[!&|?{};+-*%<>~^', $prev) || \in_array($word, self::REGEX_AFTER_WORDS, true))) {
                $end = self::regexEnd($s, $i);
                if (null !== $end) {
                    $i      = $end;
                    $prev   = '/';
                    $word   = '';
                    $inWord = false;
                    continue;
                }
                // No closing "/" on this line: it was a division after all.
            }

            if (ctype_space($c)) {
                $inWord = false;
                continue;
            }

            if (ctype_alnum($c) || '_' === $c || '$' === $c || \ord($c) >= 0x80) {
                $word   = $inWord ? $word . $c : $c;
                $inWord = true;
                $prev   = $c;
                continue;
            }

            $inWord = false;

            $err = self::bracket($s, $i, $stack);
            if (null !== $err) {
                return $err;
            }

            $prev = $c;
            $word = '';
        }

        return self::unclosed($s, $stack);
    }

    /** @param list<array{string, int}> $stack */
    private static function bracket(string $s, int $i, array &$stack): ?string
    {
        $c = $s[$i];

        if ('(' === $c || '[' === $c || '{' === $c) {
            $stack[] = [$c, $i];

            return null;
        }

        if (isset(self::PAIRS[$c])) {
            $open = array_pop($stack);

            if (null === $open || self::PAIRS[$c] !== $open[0]) {
                return sprintf('unexpected "%s" on line %d', $c, self::line($s, $i));
            }
        }

        return null;
    }

    /** @param list<array{string, int}> $stack */
    private static function unclosed(string $s, array $stack): ?string
    {
        if ([] === $stack) {
            return null;
        }

        [$c, $at] = end($stack);

        return sprintf('"%s" opened on line %d is never closed', '`' === $c ? '${' : $c, self::line($s, $at));
    }

    /** Offset of the closing quote, or null when the string runs into a line break or the end. */
    private static function stringEnd(string $s, int $start, string $quote): ?int
    {
        $len = \strlen($s);

        for ($j = $start + 1; $j < $len; ++$j) {
            if ('\\' === $s[$j]) {
                ++$j;
                continue;
            }
            if ($quote === $s[$j]) {
                return $j;
            }
            if ("\n" === $s[$j]) {
                return null;
            }
        }

        return null;
    }

    /** Offset of the closing "/" of a regex literal (character classes respected), or null. */
    private static function regexEnd(string $s, int $start): ?int
    {
        $len     = \strlen($s);
        $inClass = false;

        for ($j = $start + 1; $j < $len; ++$j) {
            $c = $s[$j];

            if ('\\' === $c) {
                ++$j;
                continue;
            }
            if ("\n" === $c) {
                return null;
            }
            if ('[' === $c) {
                $inClass = true;
            } elseif (']' === $c) {
                $inClass = false;
            } elseif ('/' === $c && !$inClass) {
                return $j;
            }
        }

        return null;
    }

    private static function line(string $s, int $offset): int
    {
        return substr_count($s, "\n", 0, min($offset, \strlen($s))) + 1;
    }
}
