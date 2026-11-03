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
 * What this server's PHP build can actually produce, format by format.
 *
 * Contao's core-bundle hard-requires the GD extension, so GD itself is always present on any
 * working Contao install — but which of its optional codecs were compiled in is not guaranteed.
 * WebP and AVIF write support are detected with a 1×1 test encode; ICO needs nothing beyond GD
 * (it's hand-assembled from GD-rendered PNGs, see ImageOptimizationService::writeIco()) and stays
 * GD-only by design — its multi-resolution packer has no Imagick equivalent worth chasing.
 *
 * Imagick is entirely optional on top of Contao's GD baseline. When present, ImageOptimizationService
 * prefers it over GD for webp/avif (better encoders, proper ICC/alpha handling), but only per format
 * and only where its own compiled-in coder list confirms it — an Imagick build with, say, SVG support
 * but no WebP delegate falls back to GD for webp exactly like a server without Imagick at all. SVG
 * source rasterization has always required Imagick (GD cannot read SVG), gated the same way.
 *
 * This bundle's own SourceLayoutTest bans shelling out to an external process anywhere in src/, so
 * there is no fallback path (rsvg-convert, cwebp, avifenc, ...) for whatever the installed
 * extensions can't do — an unsupported combination is disabled in the UI, with a reason, never
 * silently hidden.
 */
final class ImageCapabilities
{
    /** Source extension → ImageMagick format token, for Imagick::queryFormats() lookups. */
    private const IMAGICK_READ_TOKENS = [
        'jpg'  => 'JPEG',
        'jpeg' => 'JPEG',
        'png'  => 'PNG',
        'gif'  => 'GIF',
        'webp' => 'WEBP',
        'bmp'  => 'BMP',
        'svg'  => 'SVG',
    ];

    /** Target format → ImageMagick format token. ICO is deliberately absent — see class docblock. */
    private const IMAGICK_WRITE_TOKENS = [
        'webp' => 'WEBP',
        'avif' => 'AVIF',
    ];

    /** @var array<string, bool> */
    private array $gdEncodeCache = [];

    /** @var array<string, bool> */
    private array $imagickReadCache = [];

    /** @var array<string, bool> */
    private array $imagickWriteCache = [];

    public function supportsWebp(): bool
    {
        return $this->gdCanEncode('imagewebp');
    }

    public function supportsAvif(): bool
    {
        return $this->gdCanEncode('imageavif');
    }

    /**
     * Whether a GD encoder actually produces output, not just whether it exists: a GD build can
     * expose imageavif() with the codec compiled out, and it then "succeeds" writing nothing.
     * Offering such a format in the UI only to fail every conversion is worse than hiding it.
     */
    private function gdCanEncode(string $function): bool
    {
        if (isset($this->gdEncodeCache[$function])) {
            return $this->gdEncodeCache[$function];
        }

        if (!\function_exists($function) || !\function_exists('imagecreatetruecolor')) {
            return $this->gdEncodeCache[$function] = false;
        }

        $image = imagecreatetruecolor(1, 1);
        ob_start();

        try {
            $ok = @$function($image);
        } catch (\Throwable) {
            $ok = false;
        } finally {
            $bytes = (string) ob_get_clean();
            imagedestroy($image);
        }

        return $this->gdEncodeCache[$function] = false !== $ok && '' !== $bytes;
    }

    /** ICO output only needs GD, which is always present — see class docblock. */
    public function supportsIco(): bool
    {
        return true;
    }

    /** Whether an SVG file can be used as a conversion source. Kept as its own method (rather than
     *  folded into supportsImagickRead()) since callers check it independently of any target format. */
    public function supportsSvgSource(): bool
    {
        return $this->supportsImagickRead('svg');
    }

    /** Whether Imagick can decode $sourceExtension at all, on this server's compiled-in coder list. */
    public function supportsImagickRead(string $sourceExtension): bool
    {
        return $this->queryImagickFormat(self::IMAGICK_READ_TOKENS, $this->imagickReadCache, $sourceExtension);
    }

    /** Whether Imagick can encode $targetFormat at all, on this server's compiled-in coder list. */
    public function supportsImagickWrite(string $targetFormat): bool
    {
        return $this->queryImagickFormat(self::IMAGICK_WRITE_TOKENS, $this->imagickWriteCache, $targetFormat);
    }

    public function supports(string $targetFormat): bool
    {
        return match ($targetFormat) {
            // Either engine producing the format is enough — an Imagick build with a WebP/AVIF
            // delegate can serve a format GD's own build happens to lack, and vice versa.
            'webp'  => $this->supportsWebp() || $this->supportsImagickWrite('webp'),
            'avif'  => $this->supportsAvif() || $this->supportsImagickWrite('avif'),
            'ico'   => $this->supportsIco(),
            default => false,
        };
    }

    /** @param array<string, string> $tokens @param array<string, bool> $cache */
    private function queryImagickFormat(array $tokens, array &$cache, string $key): bool
    {
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $token = $tokens[$key] ?? null;

        if (null === $token || !class_exists(\Imagick::class)) {
            return $cache[$key] = false;
        }

        try {
            return $cache[$key] = \in_array($token, \Imagick::queryFormats($token), true);
        } catch (\Throwable) {
            return $cache[$key] = false;
        }
    }
}
