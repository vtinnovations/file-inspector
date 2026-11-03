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

use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Service\ImageCapabilities;

/**
 * Nothing here is mocked: these assert against the real running interpreter, since
 * ImageCapabilities is exactly that thin a wrapper over function_exists()/class_exists()
 * (plus a 1×1 test encode for WebP/AVIF, since a GD build can expose an encoder with no codec).
 */
final class ImageCapabilitiesTest extends TestCase
{
    public function testSupportsWebpMatchesTheRunningInterpreter(): void
    {
        $capabilities = new ImageCapabilities();

        self::assertSame(self::encodes('imagewebp'), $capabilities->supportsWebp());
    }

    public function testSupportsAvifMatchesTheRunningInterpreter(): void
    {
        $capabilities = new ImageCapabilities();

        self::assertSame(self::encodes('imageavif'), $capabilities->supportsAvif());
    }

    public function testSupportsIcoIsAlwaysTrue(): void
    {
        // ICO output is hand-assembled from GD-rendered PNGs — no extra extension needed, and GD
        // itself is a hard Contao requirement, so this is never conditional.
        self::assertTrue((new ImageCapabilities())->supportsIco());
    }

    public function testSupportsSvgSourceIsFalseWithoutImagick(): void
    {
        if (class_exists(\Imagick::class)) {
            self::markTestSkipped('This environment has Imagick installed; nothing to assert here.');
        }

        self::assertFalse((new ImageCapabilities())->supportsSvgSource());
    }

    public function testSupportsSvgSourceReflectsTheRealQueryFormatsResult(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('This environment has no Imagick extension.');
        }

        $expected = \in_array('SVG', \Imagick::queryFormats('SVG'), true);

        self::assertSame($expected, (new ImageCapabilities())->supportsSvgSource());
    }

    public function testSupportsDispatchesToTheRightMethodPerFormat(): void
    {
        $capabilities = new ImageCapabilities();

        // Either engine is enough: supports() must not go false just because GD alone can't produce
        // the format when Imagick's own build can.
        self::assertSame(
            $capabilities->supportsWebp() || $capabilities->supportsImagickWrite('webp'),
            $capabilities->supports('webp'),
        );
        self::assertSame(
            $capabilities->supportsAvif() || $capabilities->supportsImagickWrite('avif'),
            $capabilities->supports('avif'),
        );
        self::assertSame($capabilities->supportsIco(), $capabilities->supports('ico'));
        self::assertFalse($capabilities->supports('svg'));
    }

    public function testSupportsImagickWriteIsFalseWithoutImagick(): void
    {
        if (class_exists(\Imagick::class)) {
            self::markTestSkipped('This environment has Imagick installed; nothing to assert here.');
        }

        $capabilities = new ImageCapabilities();

        self::assertFalse($capabilities->supportsImagickWrite('webp'));
        self::assertFalse($capabilities->supportsImagickWrite('avif'));
    }

    public function testSupportsImagickWriteHasNoIcoToken(): void
    {
        // ICO is deliberately absent from IMAGICK_WRITE_TOKENS — it stays GD-only regardless of
        // what an installed Imagick build could theoretically do, see the class docblock.
        self::assertFalse((new ImageCapabilities())->supportsImagickWrite('ico'));
    }

    public function testSupportsImagickReadReflectsTheRealQueryFormatsResultPerExtension(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('This environment has no Imagick extension.');
        }

        foreach (['jpg' => 'JPEG', 'jpeg' => 'JPEG', 'png' => 'PNG', 'gif' => 'GIF', 'webp' => 'WEBP', 'bmp' => 'BMP'] as $ext => $token) {
            $expected = \in_array($token, \Imagick::queryFormats($token), true);

            self::assertSame($expected, (new ImageCapabilities())->supportsImagickRead($ext), "extension: {$ext}");
        }
    }

    public function testSupportsImagickReadIsFalseForAnUnrecognisedExtension(): void
    {
        self::assertFalse((new ImageCapabilities())->supportsImagickRead('tiff'));
    }

    /** Ground truth independent of the class under test: does the encoder write any bytes? */
    private static function encodes(string $function): bool
    {
        if (!\function_exists($function)) {
            return false;
        }

        ob_start();
        $ok = @$function(imagecreatetruecolor(1, 1));

        return false !== $ok && '' !== (string) ob_get_clean();
    }
}
