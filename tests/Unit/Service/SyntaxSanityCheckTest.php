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

namespace Vtinnovations\FileInspector\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Service\SyntaxSanityCheck;

final class SyntaxSanityCheckTest extends TestCase
{
    /** @return iterable<string, array{string, string}> Valid code that must never be reported. */
    public static function valid(): iterable
    {
        yield 'plain js'                => ['js', "function add(a, b) {\n  return a + b;\n}\n"];
        yield 'brackets in strings'     => ['js', "var s = '}' + \"(\" + '[';"];
        yield 'brackets in comments'    => ['js', "// (\n/* { [ */\nvar a = 1;"];
        yield 'regex with brackets'     => ['js', "var r = /[(]\\)/g; if (r.test(s)) { x(); }"];
        yield 'regex after return'      => ['js', "function f(s) { return /[{]/.test(s); }"];
        yield 'division chain'          => ['js', "var x = (a) / 2 / (b + 1);"];
        yield 'division after word'     => ['js', "var y = width / 2, z = h/3;"];
        yield 'regex with slash class'  => ['js', "var r = /[/]+/;"];
        yield 'template with braces'    => ['js', <<<'JS'
            var t = `a ${ {k: 1}.k } b ${x ? '}' : `n${y}`} c`;
            JS];
        yield 'escaped quote'           => ['js', "var s = 'it\\'s (fine';"];
        yield 'unicode identifier'      => ['js', "var größe = (1);"];
        yield 'empty'                   => ['js', ''];
        yield 'css'                     => ['css', ".a > .b { color: red; }\n@media (min-width: 1px) { .c { margin: 0 } }"];
        yield 'css string with brace'   => ['css', '.a::after { content: "}"; }'];
        yield 'css comment with brace'  => ['css', '/* } */ .a { b: c }'];
        yield 'css calc and url'        => ['css', '.x { width: calc(100% - 2px); background: url(a(b).png) }'];
    }

    /** @return iterable<string, array{string, string, string}> Broken code and a fragment of the expected message. */
    public static function broken(): iterable
    {
        yield 'unclosed function'       => ['js', "function ( {\n  oops\n", 'never closed'];
        yield 'mismatched bracket'      => ['js', "foo(a];", 'unexpected "]" on line 1'];
        yield 'extra closer'            => ['js', "a();\n}", 'unexpected "}" on line 2'];
        yield 'unterminated string'     => ['js', "var s = 'abc;\nx();", 'unterminated string on line 1'];
        yield 'unterminated comment'    => ['js', "a(); /* never", 'unterminated comment'];
        yield 'unterminated template'   => ['js', 'var t = `abc', 'unterminated template literal'];
        yield 'css unclosed rule'       => ['css', ".a { color: red;\n.b { }", 'never closed'];
        yield 'css extra brace'         => ['css', '.a { } }', 'unexpected "}"'];
        yield 'css unterminated string' => ['css', ".a { content: \"x }\n", 'unterminated string'];
    }

    #[DataProvider('valid')]
    public function testValidCodeIsNotReported(string $extension, string $code): void
    {
        self::assertNull(SyntaxSanityCheck::problem($extension, $code));
    }

    #[DataProvider('broken')]
    public function testBrokenCodeIsReported(string $extension, string $code, string $expected): void
    {
        self::assertStringContainsString($expected, (string) SyntaxSanityCheck::problem($extension, $code));
    }
}
