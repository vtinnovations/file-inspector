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

namespace Vtinnovations\FileInspector\Tests\Unit\Scanner;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Dto\ContentMatch;
use Vtinnovations\FileInspector\Scanner\ContentScanner;

final class ContentScannerTest extends TestCase
{
    /**
     * Every case here is a shape found in real Contao content. A path the scanner
     * extracts wrongly makes its file look unreferenced — and deletable.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function pathCases(): iterable
    {
        yield 'percent-encoded space' => ['<a href="files/a/Weender%20Visite%202024.pdf">x</a>', 'html_attribute', 'files/a/Weender Visite 2024.pdf'];
        yield 'percent-encoded umlaut' => ['<img src="files/a/qualit%C3%A4t/M%C3%BCller.gif" alt="">', 'html_attribute', 'files/a/qualität/Müller.gif'];
        yield 'raw UTF-8 name' => ['<img src="files/a/Voß.png">', 'html_attribute', 'files/a/Voß.png'];
        yield 'literal spaces in src' => ['<img src="files/a/MASTER LOGO Kopie.svg" alt="Logo">', 'html_attribute', 'files/a/MASTER LOGO Kopie.svg'];
        yield 'entity in href' => ['<a href="files/a/Arbeit &amp; Karriere /OTA.pdf">', 'html_attribute', 'files/a/Arbeit & Karriere /OTA.pdf'];
        yield 'absolute URL' => ['<a href="https://example.org/files/a/b%20c.pdf">', 'html_attribute', 'files/a/b c.pdf'];
        yield 'protocol-relative URL' => ['<img src="//cdn.example.org/files/a/b.png">', 'html_attribute', 'files/a/b.png'];
        yield 'root-relative with query and fragment' => ["<a href='/files/a/b c.pdf?v=2#p'>", 'html_attribute', 'files/a/b c.pdf'];
        yield 'url() with entity quotes' => ['<div style="background:url(&quot;files/a/bg image.png&quot;)">', 'css_url', 'files/a/bg image.png'];
        yield 'url() with single quotes' => ["a{background:url('files/a/bg image.png')}", 'css_url', 'files/a/bg image.png'];
        yield 'url() unquoted' => ['a{background:url(files/a/plain.png)}', 'css_url', 'files/a/plain.png'];
        yield 'insert tag with spaces' => ['{{file::files/a/doc with space.pdf|attr}}', 'insert_tag_path', 'files/a/doc with space.pdf'];
        yield 'bare umlaut path' => ['Siehe files/a/Übersicht.pdf hier', 'bare_path', 'files/a/Übersicht.pdf'];
        yield 'bare percent-encoded path' => ['Link: files/a/b%20c.pdf, ok', 'bare_path', 'files/a/b c.pdf'];
        yield 'plain ASCII (regression)' => ['<a href="files/a/regular.jpg">', 'html_attribute', 'files/a/regular.jpg'];
        yield 'literal percent kept when not an escape' => ['files/a/100%.pdf', 'bare_path', 'files/a/100%.pdf'];
    }

    #[DataProvider('pathCases')]
    public function testExtractsDecodedPath(string $content, string $expectedType, string $expectedPath): void
    {
        $matches = (new ContentScanner('files'))->scan($content);

        $this->assertContains(
            [$expectedType, $expectedPath],
            array_map(static fn (ContentMatch $m): array => [$m->matchType, $m->extracted], $matches),
        );
    }

    public function testSrcsetEntriesAreAllDecoded(): void
    {
        $matches = (new ContentScanner('files'))->scan('<img srcset="files/a/s%201x.jpg 1x, files/a/s%202x.jpg 2x">');

        $this->assertSame(
            ['files/a/s 1x.jpg', 'files/a/s 2x.jpg'],
            array_map(static fn (ContentMatch $m): string => $m->extracted, $matches),
        );
    }

    public function testInsertTagUuidIsLowerCased(): void
    {
        $matches = (new ContentScanner('files'))->scan('{{image::3F2504E0-4F89-11D3-9A0C-0305E82C3301}}');

        $this->assertCount(1, $matches);
        $this->assertTrue($matches[0]->isUuid);
        $this->assertSame('3f2504e0-4f89-11d3-9a0c-0305e82c3301', $matches[0]->extracted);
    }

    public function testNoMatchOutsideTheUploadDirectory(): void
    {
        $this->assertSame([], (new ContentScanner('files'))->scan('<img src="assets/images/a.png"> myfiles/b.png'));
    }

    public function testCustomUploadPath(): void
    {
        $matches = (new ContentScanner('uploads'))->scan('<a href="uploads/a%20b.pdf">');

        $this->assertSame('uploads/a b.pdf', $matches[0]->extracted ?? null);
    }
}
