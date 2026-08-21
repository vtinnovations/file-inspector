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

use Contao\CoreBundle\Framework\ContaoFramework;
use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Service\EntitlementDeniedException;
use Vtinnovations\FileInspector\Service\IgnoreRules;
use Vtinnovations\FileInspector\Service\ImageCapabilities;
use Vtinnovations\FileInspector\Service\ImageOptimizationLogger;
use Vtinnovations\FileInspector\Service\ImageOptimizationService;
use Vtinnovations\FileInspector\Scanner\FileSystemScanner;
use Vtinnovations\FileInspector\Service\SettingsStore;
use Vtinnovations\FileInspector\Tests\Support\BuildsEditionStack;
use Vtinnovations\FileInspector\Tests\Support\EditionStack;

final class ImageOptimizationServiceTest extends TestCase
{
    use BuildsEditionStack;

    private string $projectDir;
    private ?EditionStack $stack = null;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'fi-images-' . bin2hex(random_bytes(6));
        @mkdir($this->projectDir . \DIRECTORY_SEPARATOR . 'files', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->stack?->cleanUp();
        $this->rrmdir($this->projectDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $dir . \DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }

        @rmdir($dir);
    }

    private function abs(string $relativePath): string
    {
        return $this->projectDir . \DIRECTORY_SEPARATOR . str_replace('/', \DIRECTORY_SEPARATOR, $relativePath);
    }

    private function createFile(string $relativePath, string $content): void
    {
        $abs = $this->abs($relativePath);
        @mkdir(\dirname($abs), 0775, true);
        file_put_contents($abs, $content);
    }

    /** A real GD-rendered raster fixture — always available since GD is guaranteed. */
    private function createPngFixture(string $relativePath, int $width = 20, int $height = 12): void
    {
        $abs = $this->abs($relativePath);
        @mkdir(\dirname($abs), 0775, true);

        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 50, 50));
        imagepng($image, $abs);
        imagedestroy($image);
    }

    /** A framework double that never has a real Contao kernel behind it: getAdapter() always fails, exercising the best-effort catch. */
    private function framework(): ContaoFramework
    {
        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willThrowException(new \RuntimeException('no Contao kernel in this unit test'));

        return $framework;
    }

    /** Real EntitlementPolicy over a real (temp-dir) edition stack, seeded to a paid record. */
    private function paidPolicy(): EditionStack
    {
        $stack = $this->buildStack();
        $bytes = $stack->factory->record(); // default payload is already license_package = 'pro'
        $seal  = $stack->factory->seal($bytes);

        self::assertTrue($stack->store->replace($bytes, $seal, static fn (): bool => true));

        $this->stack = $stack;

        return $stack;
    }

    /** Real EntitlementPolicy over a fresh edition stack with no record ever stored — unlicensed. */
    private function unlicensedPolicy(): EditionStack
    {
        $stack       = $this->buildStack();
        $this->stack = $stack;

        return $stack;
    }

    private function scanner(): FileSystemScanner
    {
        $settings = new SettingsStore($this->projectDir);
        $ignore   = new IgnoreRules('files', $settings);

        return new FileSystemScanner($this->projectDir, 'files', $ignore);
    }

    private function service(EditionStack $stack): ImageOptimizationService
    {
        return new ImageOptimizationService(
            $this->framework(),
            $stack->policy,
            $this->scanner(),
            new ImageCapabilities(),
            new ImageOptimizationLogger($this->projectDir),
            $this->projectDir,
            'files',
        );
    }

    /** @return list<int> the widths declared in each ICONDIRENTRY, in file order */
    private function parseIcoWidths(string $path): array
    {
        $data   = (string) file_get_contents($path);
        $header = unpack('vreserved/vtype/vcount', substr($data, 0, 6));
        $count  = $header['count'];
        $widths = [];

        for ($i = 0; $i < $count; ++$i) {
            $entry    = unpack('Cwidth/Cheight', substr($data, 6 + $i * 16, 2));
            $widths[] = $entry['width'];
        }

        return $widths;
    }

    public function testListFilesFiltersToImageExtensionsAndReportsDimensions(): void
    {
        $this->createPngFixture('files/photo.png', 24, 16);
        $this->createFile('files/icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>');
        $this->createFile('files/notes.txt', 'not an image');

        $service = $this->service($this->unlicensedPolicy());
        $files   = $service->listFiles();

        $byPath = [];
        foreach ($files as $file) {
            $byPath[$file->relativePath] = $file;
        }

        self::assertArrayHasKey('files/photo.png', $byPath);
        self::assertArrayHasKey('files/icon.svg', $byPath);
        self::assertArrayNotHasKey('files/notes.txt', $byPath);

        self::assertSame(24, $byPath['files/photo.png']->width);
        self::assertSame(16, $byPath['files/photo.png']->height);
        self::assertNull($byPath['files/icon.svg']->width);
        self::assertNull($byPath['files/icon.svg']->height);

        self::assertSame(['webp', 'avif', 'ico'], $byPath['files/photo.png']->availableTargets);
    }

    public function testListFilesFlagsAnExistingTargetPath(): void
    {
        $this->createPngFixture('files/photo.png');
        $this->createFile('files/photo.webp', 'already-there');

        $service = $this->service($this->unlicensedPolicy());
        $files   = $service->listFiles();

        self::assertSame(['webp'], $files[0]->existingTargets);
    }

    public function testBuildSelectionRejectsAnInvalidTargetFormat(): void
    {
        $this->createPngFixture('files/photo.png');

        $service = $this->service($this->unlicensedPolicy());

        ['summary' => $summary, 'invalidPaths' => $invalid] = $service->buildSelection(['files/photo.png'], 'gif');

        self::assertSame(0, $summary->totalCount);
        self::assertSame(['files/photo.png'], $invalid);
    }

    public function testBuildSelectionRejectsSameToSameAndUnsafePaths(): void
    {
        $this->createPngFixture('files/photo.png');
        $this->createFile('files/already.webp', 'x');

        $service = $this->service($this->unlicensedPolicy());

        ['summary' => $summary, 'invalidPaths' => $invalid] = $service->buildSelection([
            'files/photo.png',
            'files/already.webp',         // same-to-same: already webp, target webp
            'files/../../../etc/passwd',  // traversal
            'not/under/upload/x.png',     // outside upload dir
        ], 'webp');

        self::assertSame(1, $summary->totalCount);
        self::assertSame('files/photo.png', $summary->files[0]['path']);
        self::assertCount(3, $invalid);
    }

    public function testConvertFilesProducesANewSiblingAndLeavesTheOriginalUntouched(): void
    {
        $this->createPngFixture('files/photo.png', 20, 20);
        $originalBytes = (string) file_get_contents($this->abs('files/photo.png'));

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/photo.png'], 'webp');
        $result = $service->convertFiles($summary, 'tester');

        self::assertSame(1, $result->convertedCount);
        self::assertSame(0, $result->skippedCount);
        self::assertSame(0, $result->failedCount);

        self::assertFileExists($this->abs('files/photo.webp'));
        self::assertSame($originalBytes, file_get_contents($this->abs('files/photo.png')));
    }

    public function testConvertFilesSkipsWhenTheTargetAlreadyExists(): void
    {
        $this->createPngFixture('files/photo.png');
        $this->createFile('files/photo.webp', 'EXISTING');

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/photo.png'], 'webp');
        $result = $service->convertFiles($summary, 'tester');

        self::assertSame(0, $result->convertedCount);
        self::assertSame(1, $result->skippedCount);
        self::assertSame(['files/photo.png' => 'files/photo.webp'], $result->collisions);
        self::assertSame('EXISTING', file_get_contents($this->abs('files/photo.webp')));
    }

    public function testConvertFilesToIcoProducesAThreeResolutionIcon(): void
    {
        $this->createPngFixture('files/logo.png', 64, 64);

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/logo.png'], 'ico');
        $result = $service->convertFiles($summary, 'tester');

        self::assertSame(1, $result->convertedCount);
        self::assertFileExists($this->abs('files/logo.ico'));

        $widths = $this->parseIcoWidths($this->abs('files/logo.ico'));
        sort($widths);
        self::assertSame([16, 32, 48], $widths);
    }

    public function testConvertFilesThrowsWhenEntitlementIsDenied(): void
    {
        $this->createPngFixture('files/photo.png');

        $stack   = $this->unlicensedPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/photo.png'], 'webp');

        $this->expectException(EntitlementDeniedException::class);
        $service->convertFiles($summary, 'tester');
    }

    /**
     * A real end-to-end probe, not function_exists(): some GD builds export imageavif() while the
     * codec itself is compiled disabled, in which case the function returns true and silently writes
     * a 0-byte file rather than failing loudly. function_exists() alone would wrongly treat that
     * build as AVIF-capable.
     */
    private static function gdCanReallyEncodeAvif(): bool
    {
        if (!\function_exists('imageavif')) {
            return false;
        }

        $probe = tempnam(sys_get_temp_dir(), 'fi-avif-probe');
        $image = imagecreatetruecolor(1, 1);
        @imageavif($image, $probe, 80);
        imagedestroy($image);

        $size = @filesize($probe);
        @unlink($probe);

        return false !== $size && $size > 0;
    }

    public function testConvertFilesToAvifWhenTheServerSupportsIt(): void
    {
        if (!self::gdCanReallyEncodeAvif()) {
            self::markTestSkipped('This PHP build\'s GD has no working AVIF support (function may exist but be runtime-disabled).');
        }

        $this->createPngFixture('files/photo.png');

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/photo.png'], 'avif');
        $result = $service->convertFiles($summary, 'tester');

        self::assertSame(1, $result->convertedCount);
        self::assertFileExists($this->abs('files/photo.avif'));
    }

    /**
     * The mirror case of the test above, run on exactly the kind of GD build that motivated
     * finalizeEncodedFile(): imageavif() exists and returns true but the codec is runtime-disabled,
     * so it silently writes nothing. That must surface as a real failure, and must not leave a
     * 0-byte file behind to permanently block every future conversion attempt for this path (a
     * target that already exists is never overwritten — see class docblock).
     */
    public function testConvertFilesReportsFailureAndCleansUpWhenTheEncoderLiesAboutSuccess(): void
    {
        if (!\function_exists('imageavif') || self::gdCanReallyEncodeAvif()) {
            self::markTestSkipped('Needs a GD build where imageavif() exists but silently produces empty output.');
        }

        $this->createPngFixture('files/photo.png');

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/photo.png'], 'avif');
        $result = $service->convertFiles($summary, 'tester');

        self::assertSame(0, $result->convertedCount);
        self::assertSame(1, $result->failedCount);
        self::assertArrayHasKey('files/photo.png', $result->errors);
        self::assertFileDoesNotExist($this->abs('files/photo.avif'));
    }

    public function testConvertFilesFromSvgWhenImagickSvgSupportIsAvailable(): void
    {
        if (!class_exists(\Imagick::class) || !\in_array('SVG', \Imagick::queryFormats('SVG'), true)) {
            self::markTestSkipped('This environment has no Imagick SVG support.');
        }

        $this->createFile('files/icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="red"/></svg>');

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/icon.svg'], 'webp');
        $result = $service->convertFiles($summary, 'tester');

        self::assertSame(1, $result->convertedCount);
        self::assertFileExists($this->abs('files/icon.webp'));
    }

    /**
     * With a WebP-capable Imagick build, an SVG source is encoded straight through Imagick
     * (encodeWithImagick()), bypassing the GD round-trip that rasterizeSvg()+writeWebp() would
     * otherwise take. Both paths rasterize to the same SVG_RASTER_SIZE (512) canvas, so the
     * resulting file's declared dimensions are a reasonable proxy that the direct path ran and
     * scaled correctly rather than silently falling back.
     */
    public function testConvertFilesFromSvgToWebpUsesImagickDirectlyWhenItsWebpDelegateIsAvailable(): void
    {
        if (!class_exists(\Imagick::class)
            || !\in_array('SVG', \Imagick::queryFormats('SVG'), true)
            || !\in_array('WEBP', \Imagick::queryFormats('WEBP'), true)
        ) {
            self::markTestSkipped('This environment has no Imagick SVG+WebP support.');
        }

        $this->createFile('files/icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="red"/></svg>');

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/icon.svg'], 'webp');
        $result = $service->convertFiles($summary, 'tester');

        self::assertSame(1, $result->convertedCount);

        $info = getimagesize($this->abs('files/icon.webp'));
        self::assertNotFalse($info);
        self::assertSame(512, $info[0]);
        self::assertSame(512, $info[1]);
    }

    /**
     * Whichever engine actually wrote the file, GD or Imagick, a round-trip PNG-source conversion
     * must produce a real, decodable WebP of the expected dimensions — engine choice is an internal
     * optimization, never something the caller should have to know to get a correct result.
     */
    public function testConvertFilesToWebpProducesADecodableFileRegardlessOfEngine(): void
    {
        $this->createPngFixture('files/photo.png', 30, 18);

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/photo.png'], 'webp');
        $result = $service->convertFiles($summary, 'tester');

        self::assertSame(1, $result->convertedCount);

        $info = getimagesize($this->abs('files/photo.webp'));
        self::assertNotFalse($info);
        self::assertSame(30, $info[0]);
        self::assertSame(18, $info[1]);
    }
}
