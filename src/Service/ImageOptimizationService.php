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

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Dbafs;
use Vtinnovations\FileInspector\Dto\ConvertibleImage;
use Vtinnovations\FileInspector\Dto\ImageConversionResult;
use Vtinnovations\FileInspector\Dto\ImageConversionSelectionSummary;
use Vtinnovations\FileInspector\Scanner\FileSystemScanner;
use Vtinnovations\FileInspector\Scanner\LegacyPathEncoding;

/**
 * Lists every image file under the upload directory and converts a selection of them to a new file
 * in one chosen target format, at the same location.
 *
 * The original is never touched: a converted file is always a new sibling path (same directory,
 * same basename, new extension). If that sibling already exists, the conversion for that file is
 * skipped and reported — never overwritten, never auto-suffixed. Same-to-same conversion (e.g. a
 * .webp file targeting webp) is impossible by construction: it's excluded from the candidate target
 * list per file and re-rejected server-side in buildSelection() even if a stale form submits it.
 *
 * Only GD and (optionally) Imagick are used — this bundle's own SourceLayoutTest bans shelling out
 * to an external process anywhere in src/, so there is no fallback to an external converter binary
 * for whatever the installed extensions can't do. Where both can produce a target format, Imagick is
 * preferred (see encode()) for its generally better encoders and alpha/ICC handling; GD remains the
 * baseline every server has, and the automatic fallback whenever Imagick lacks a delegate for the
 * source or target format at hand. ICO output is always GD — see ImageCapabilities' docblock.
 */
final class ImageOptimizationService
{
    /** Maximum number of files that may be processed in a single batch. Mirrors MinifyService. */
    public const MAX_BATCH_SIZE = 500;

    /** SVG is source-only: converting a photo "to SVG" isn't a real vectorization. Not "ico" as a
     *  source — GD has no imagecreatefromico(). */
    private const SOURCE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'];

    private const TARGET_FORMATS = ['webp', 'avif', 'ico'];

    /** The three resolutions packed into every generated ICO, matching real favicon generators. */
    private const ICO_SIZES = [16, 32, 48];

    /** Fixed canvas an SVG source is rasterized to before any target-specific downscaling, so a
     *  48x48 ICO entry is never an upscale of a source that happened to declare a tiny intrinsic size. */
    private const SVG_RASTER_SIZE = 512;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly EntitlementPolicy $policy,
        private readonly FileSystemScanner $scanner,
        private readonly ImageCapabilities $capabilities,
        private readonly ImageOptimizationLogger $logger,
        private readonly string $projectDir,
        private readonly string $uploadPath,
    ) {
    }

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * What this server can actually produce — exposed here (rather than making ImageCapabilities
     * its own public service) so the BackendModule callback, which fetches services directly from
     * the container, only needs this one public orchestrator.
     */
    public function capabilities(): ImageCapabilities
    {
        return $this->capabilities;
    }

    /**
     * Every convertible image file under the upload directory.
     *
     * @return list<ConvertibleImage>
     */
    public function listFiles(): array
    {
        $files = [];

        foreach ($this->scanner->scan() as $item) {
            $extension = $this->extensionOf($item->relativePath);

            if (null === $extension) {
                continue;
            }

            [$width, $height] = $this->dimensionsOf($item->absolutePath, $extension);

            $availableTargets = array_values(array_diff(self::TARGET_FORMATS, [$extension]));
            $existingTargets  = [];

            foreach ($availableTargets as $target) {
                if (is_file($this->targetPathFor($item->absolutePath, $target))) {
                    $existingTargets[] = $target;
                }
            }

            $files[] = new ConvertibleImage(
                $item->relativePath,
                $item->absolutePath,
                $item->size,
                $item->modifiedAt,
                $extension,
                $width,
                $height,
                $availableTargets,
                $existingTargets,
            );
        }

        return $files;
    }

    /**
     * Validate raw POST input and build an {@see ImageConversionSelectionSummary}.
     *
     * $rawPaths is the `fi_images_sel` POST array: a plain list of relative paths. Every file in the
     * batch shares the same $targetFormat.
     *
     * @param list<string> $rawPaths
     * @return array{summary: ImageConversionSelectionSummary, invalidPaths: list<string>}
     */
    public function buildSelection(array $rawPaths, string $targetFormat): array
    {
        if (!\in_array($targetFormat, self::TARGET_FORMATS, true)) {
            return ['summary' => new ImageConversionSelectionSummary($targetFormat, 0, 0, []), 'invalidPaths' => $rawPaths];
        }

        $uploadBase = realpath($this->projectDir . \DIRECTORY_SEPARATOR . $this->uploadPath);

        if (false === $uploadBase) {
            return ['summary' => new ImageConversionSelectionSummary($targetFormat, 0, 0, []), 'invalidPaths' => []];
        }

        $files        = [];
        $invalidPaths = [];
        $processed    = 0;

        foreach ($rawPaths as $rawPath) {
            // Hard cap: reject anything beyond MAX_BATCH_SIZE silently.
            if ($processed >= self::MAX_BATCH_SIZE) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            $sanitised = $this->sanitiseRelativePath($rawPath);

            if (null === $sanitised) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            $extension = $this->extensionOf($sanitised);

            if (null === $extension) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            // Same-to-same is impossible by construction: rejected server-side even though the UI
            // won't offer it either.
            if ($extension === $targetFormat) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            // Also finds a Latin-1 named file that the scanner reported under its UTF-8 name.
            $realPath = LegacyPathEncoding::realpath($this->projectDir, $sanitised);

            if (false === $realPath) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            // Containment check: resolved path must be strictly inside the upload directory.
            if (!str_starts_with($realPath, $uploadBase . \DIRECTORY_SEPARATOR)) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            if (!is_file($realPath) || is_link($realPath)) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            [$width, $height] = $this->dimensionsOf($realPath, $extension);

            $files[] = [
                'path'         => $sanitised,
                'absolutePath' => $realPath,
                'size'         => (int) filesize($realPath),
                'extension'    => $extension,
                'width'        => $width,
                'height'       => $height,
            ];

            ++$processed;
        }

        $totalBytes = (int) array_sum(array_column($files, 'size'));

        return [
            'summary'      => new ImageConversionSelectionSummary($targetFormat, \count($files), $totalBytes, $files),
            'invalidPaths' => $invalidPaths,
        ];
    }

    /**
     * Convert every file in the summary to the batch's target format, as a new sibling file.
     *
     * A file whose target path already exists is skipped and recorded in the result's collisions
     * map — the existing file is never touched. One file's failure never blocks the rest of the batch.
     */
    public function convertFiles(ImageConversionSelectionSummary $summary, string $operator): ImageConversionResult
    {
        // The gated operation in this package: checked here, whatever checked before.
        $this->policy->mustAllow(EntitlementPolicy::IMAGE_OPTIMIZATION);

        if (!$this->capabilities->supports($summary->targetFormat)) {
            // Defence-in-depth: the UI already disables this pill, but a stale/tampered form must
            // still fail cleanly rather than call imagewebp()/imageavif() and fatal.
            throw new \RuntimeException(sprintf('Target format "%s" is not supported by this server.', $summary->targetFormat));
        }

        $batchId     = $this->generateBatchId();
        $converted   = 0;
        $skipped     = 0;
        $failed      = 0;
        $bytesBefore = 0;
        $bytesAfter  = 0;
        $collisions  = [];
        $errors      = [];

        $this->logger->logBatchStart($batchId, $operator, $summary->totalCount, $summary->targetFormat);

        foreach ($summary->files as $file) {
            $path      = $file['path'];
            $absPath   = $file['absolutePath'];
            $extension = $file['extension'];

            // Re-verify containment just before touching the file (defence-in-depth).
            $uploadBase = realpath($this->projectDir . \DIRECTORY_SEPARATOR . $this->uploadPath);
            $realPath   = realpath($absPath);

            if (false === $realPath || false === $uploadBase
                || !str_starts_with($realPath, $uploadBase . \DIRECTORY_SEPARATOR)
                || is_link($realPath)
                || !is_file($realPath)
            ) {
                $reason = 'pre-convert safety check failed';
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            if ('svg' === $extension && !$this->capabilities->supportsSvgSource()) {
                $reason = 'SVG source requires Imagick with SVG support, not available on this server';
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            $targetPath = $this->targetPathFor($realPath, $summary->targetFormat);

            // Collision: leave the existing file untouched, don't convert, report afterward.
            if (is_file($targetPath)) {
                $this->logger->logSkipped($batchId, $path, 'target already exists: ' . basename($targetPath));
                $collisions[$path] = $this->toRelative($targetPath);
                ++$skipped;
                continue;
            }

            try {
                $sizeAfter = $this->encode($realPath, $extension, $targetPath, $summary->targetFormat);
            } catch (\Throwable $e) {
                $reason = 'conversion error: ' . $e->getMessage();
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            $targetRelative = $this->toRelative($targetPath);
            $this->refreshDbafsHash($targetRelative);

            $this->logger->logConverted($batchId, $path, $targetRelative, $file['size'], $sizeAfter);
            ++$converted;
            $bytesBefore += $file['size'];
            $bytesAfter  += $sizeAfter;
        }

        $this->logger->logBatchEnd($batchId, $converted, $skipped, $failed, $bytesBefore, $bytesAfter);

        return new ImageConversionResult(
            $summary->targetFormat,
            $summary->totalCount,
            $converted,
            $skipped,
            $failed,
            $bytesBefore,
            $bytesAfter,
            $batchId,
            $collisions,
            $errors,
        );
    }

    // ── Encoding ──────────────────────────────────────────────────────────────

    private function encode(string $sourcePath, string $sourceExt, string $targetPath, string $targetFormat): int
    {
        // ICO stays GD-only by design (see class docblock); for webp/avif, prefer Imagick per format
        // whenever this server's build can both read the source and write the target through it —
        // otherwise fall through to the GD path below exactly as if Imagick weren't installed.
        if ('ico' !== $targetFormat
            && $this->capabilities->supportsImagickWrite($targetFormat)
            && $this->capabilities->supportsImagickRead($sourceExt)
        ) {
            return $this->encodeWithImagick($sourcePath, $sourceExt, $targetPath, $targetFormat);
        }

        $image = 'svg' === $sourceExt ? $this->rasterizeSvg($sourcePath) : $this->loadGdImage($sourcePath, $sourceExt);

        try {
            match ($targetFormat) {
                'webp'  => $this->writeWebp($image, $targetPath),
                'avif'  => $this->writeAvif($image, $targetPath),
                'ico'   => $this->writeIco($image, $targetPath),
                default => throw new \RuntimeException(sprintf('Unsupported target format: %s', $targetFormat)),
            };
        } finally {
            imagedestroy($image);
        }

        return $this->finalizeEncodedFile($targetPath);
    }

    /**
     * Encode straight through Imagick, source to target, with no GD round-trip. Used whenever this
     * server's Imagick build supports both the source's read format and the target's write format
     * (checked by the caller) — including an SVG source, rasterized here the same way rasterizeSvg()
     * does for the GD path, so both paths produce the same canvas size.
     */
    private function encodeWithImagick(string $sourcePath, string $sourceExt, string $targetPath, string $targetFormat): int
    {
        $imagick = new \Imagick();

        try {
            if ('svg' === $sourceExt) {
                $imagick->setBackgroundColor(new \ImagickPixel('transparent'));
                $imagick->readImage($sourcePath);
                $this->scaleToSvgRasterSize($imagick);
            } else {
                $imagick->readImage($sourcePath);
            }

            $imagick->setImageFormat(strtoupper($targetFormat));

            match ($targetFormat) {
                'webp'  => $imagick->setImageCompressionQuality(90),
                'avif'  => $imagick->setImageCompressionQuality(80),
                default => null,
            };

            if (!$imagick->writeImage($targetPath)) {
                throw new \RuntimeException('Imagick::writeImage() failed.');
            }
        } finally {
            $imagick->clear();
            $imagick->destroy();
        }

        return $this->finalizeEncodedFile($targetPath);
    }

    /**
     * Validates the file an encoder just wrote, and removes it if that validation fails.
     *
     * A "successful" write per the encoder's own return value is not proof the file is usable: seen
     * in the wild on servers where GD reports imageavif() as callable but the codec is compiled
     * disabled — imageavif() then returns true while silently writing a 0-byte file. Treating that as
     * success would both misreport the batch and permanently block every future conversion attempt
     * for that file, since a target that already exists is never overwritten (see class docblock) —
     * so the bad file is deleted here rather than left behind for the caller to trip over.
     */
    private function finalizeEncodedFile(string $targetPath): int
    {
        $size = @filesize($targetPath);

        if (false === $size || 0 === $size) {
            @unlink($targetPath);

            throw new \RuntimeException('Converted file is missing or empty — the encoder likely failed silently.');
        }

        return $size;
    }

    private function loadGdImage(string $path, string $extension): \GdImage
    {
        $loader = match ($extension) {
            'jpg', 'jpeg' => 'imagecreatefromjpeg',
            'png'         => 'imagecreatefrompng',
            'gif'         => 'imagecreatefromgif',
            'webp'        => 'imagecreatefromwebp',
            'bmp'         => 'imagecreatefrombmp',
            default       => throw new \RuntimeException(sprintf('Unsupported source extension: %s', $extension)),
        };

        $image = @$loader($path);

        if (false === $image) {
            throw new \RuntimeException(sprintf('Could not decode source image (%s).', $extension));
        }

        // Preserve transparency through every subsequent encode/resample step.
        imagepalettetotruecolor($image);
        imagealphablending($image, true);
        imagesavealpha($image, true);

        return $image;
    }

    /**
     * Rasterize an SVG via Imagick, then hand back a GdImage for the GD encode path. Used for ICO
     * (always GD) and as the webp/avif fallback when Imagick can read SVG but has no write delegate
     * for the requested target — when it does, encodeWithImagick() rasterizes and encodes the SVG
     * itself instead, skipping this GD round-trip entirely.
     *
     * Normalises to a fixed, reasonably large canvas first (see SVG_RASTER_SIZE) rather than
     * trusting the SVG's own declared intrinsic size, which is often tiny or entirely undeclared —
     * rasterizing small and then upscaling for a target would produce a visibly blurry result.
     */
    private function rasterizeSvg(string $path): \GdImage
    {
        $imagick = new \Imagick();
        $imagick->setBackgroundColor(new \ImagickPixel('transparent'));
        $imagick->readImage($path);
        $this->scaleToSvgRasterSize($imagick);

        $imagick->setImageFormat('png32');
        $blob = $imagick->getImageBlob();
        $imagick->clear();
        $imagick->destroy();

        $image = imagecreatefromstring($blob);

        if (false === $image) {
            throw new \RuntimeException('Rasterized SVG could not be decoded.');
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, true);
        imagesavealpha($image, true);

        return $image;
    }

    /** Scales an Imagick SVG read down/up to SVG_RASTER_SIZE on its longest side — shared by
     *  rasterizeSvg() (GD path) and encodeWithImagick(), so both produce the same canvas size. */
    private function scaleToSvgRasterSize(\Imagick $imagick): void
    {
        $currentWidth  = $imagick->getImageWidth();
        $currentHeight = $imagick->getImageHeight();

        if ($currentWidth > 0 && $currentHeight > 0) {
            $scale     = self::SVG_RASTER_SIZE / max($currentWidth, $currentHeight);
            $newWidth  = max(1, (int) round($currentWidth * $scale));
            $newHeight = max(1, (int) round($currentHeight * $scale));
            $imagick->scaleImage($newWidth, $newHeight);
        }
    }

    private function writeWebp(\GdImage $image, string $targetPath): void
    {
        if (!imagewebp($image, $targetPath, 90)) {
            throw new \RuntimeException('imagewebp() failed.');
        }
    }

    private function writeAvif(\GdImage $image, string $targetPath): void
    {
        if (!imageavif($image, $targetPath, 80)) {
            throw new \RuntimeException('imageavif() failed.');
        }
    }

    /**
     * Hand-assemble a multi-resolution ICO (16/32/48) wrapping GD-rendered PNGs — the modern
     * "PNG-in-ICO" convention, valid since Windows Vista and what every real favicon generator
     * produces. No Imagick and no external tool involved.
     *
     * Byte layout:
     *   ICONDIR (6 bytes):        WORD reserved=0, WORD type=1, WORD count=N
     *   N x ICONDIRENTRY (16B):   BYTE width, BYTE height, BYTE colorCount=0, BYTE reserved=0,
     *                             WORD planes=1, WORD bitCount=32, DWORD bytesInRes, DWORD imageOffset
     *   N x raw PNG payload, back to back, in ICONDIRENTRY order
     */
    private function writeIco(\GdImage $source, string $targetPath): void
    {
        $sourceWidth  = imagesx($source);
        $sourceHeight = imagesy($source);
        $entries      = [];

        foreach (self::ICO_SIZES as $size) {
            $resized = imagecreatetruecolor($size, $size);

            // Explicit alpha-safe canvas: GD silently corrupts transparency on resample unless
            // blending is disabled on the destination before drawing and re-enabled for saving.
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
            imagefilledrectangle($resized, 0, 0, $size, $size, $transparent);

            imagecopyresampled($resized, $source, 0, 0, 0, 0, $size, $size, $sourceWidth, $sourceHeight);

            ob_start();
            imagepng($resized);
            $png = ob_get_clean();
            imagedestroy($resized);

            if (false === $png || '' === $png) {
                throw new \RuntimeException(sprintf('Could not PNG-encode the %dx%d ICO entry.', $size, $size));
            }

            $entries[] = ['size' => $size, 'blob' => $png];
        }

        $count  = \count($entries);
        $header = pack('vvv', 0, 1, $count);

        $dirEntries = '';
        $offset     = 6 + $count * 16;

        foreach ($entries as $entry) {
            $dirEntries .= pack('CCCCvvVV', $entry['size'], $entry['size'], 0, 0, 1, 32, \strlen($entry['blob']), $offset);
            $offset += \strlen($entry['blob']);
        }

        $payload = implode('', array_column($entries, 'blob'));

        if (false === @file_put_contents($targetPath, $header . $dirEntries . $payload, \LOCK_EX)) {
            throw new \RuntimeException('Could not write ICO file.');
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function targetPathFor(string $sourceAbsolutePath, string $targetFormat): string
    {
        $dir  = \dirname($sourceAbsolutePath);
        $base = pathinfo($sourceAbsolutePath, \PATHINFO_FILENAME);

        return $dir . \DIRECTORY_SEPARATOR . $base . '.' . $targetFormat;
    }

    private function toRelative(string $absolutePath): string
    {
        $prefix = rtrim($this->projectDir, '/\\') . \DIRECTORY_SEPARATOR;

        return str_starts_with($absolutePath, $prefix)
            ? str_replace('\\', '/', substr($absolutePath, \strlen($prefix)))
            : str_replace('\\', '/', $absolutePath);
    }

    /** @return array{0: int|null, 1: int|null} */
    private function dimensionsOf(string $absolutePath, string $extension): array
    {
        if ('svg' === $extension) {
            // getimagesize() cannot read SVG dimensions (it's not a raster format); an honest blank
            // beats a wrong guess parsed from a possibly-absent viewBox.
            return [null, null];
        }

        $info = @getimagesize($absolutePath);

        return false === $info ? [null, null] : [$info[0], $info[1]];
    }

    /**
     * Tell Contao's DBAFS about the newly-created file so it appears correctly in the file manager.
     * Best-effort: a missing DBAFS row does not affect the file on disk, and Contao's own sync
     * picks it up regardless.
     */
    private function refreshDbafsHash(string $relativePath): void
    {
        try {
            $this->framework->initialize();

            /** @var Dbafs $dbafs */
            $dbafs = $this->framework->getAdapter(Dbafs::class);
            $dbafs->addResource($relativePath);
        } catch (\Throwable) {
            // Non-fatal: see docblock above.
        }
    }

    /** One of SOURCE_EXTENSIONS if the path has it, lower-cased, else null. */
    private function extensionOf(string $relativePath): ?string
    {
        $extension = strtolower(pathinfo($relativePath, \PATHINFO_EXTENSION));

        return \in_array($extension, self::SOURCE_EXTENSIONS, true) ? $extension : null;
    }

    /**
     * Ensure the submitted relative path is safe before any filesystem operation.
     *
     * Rejects paths not starting with the configured upload path, containing ".." traversal
     * sequences, or containing null bytes. Returns the normalised relative path (forward slashes)
     * or null on rejection. Mirrors MinifyService::sanitiseRelativePath() exactly.
     */
    private function sanitiseRelativePath(string $raw): ?string
    {
        $normalised = str_replace('\\', '/', $raw);
        $prefix     = rtrim(str_replace('\\', '/', $this->uploadPath), '/') . '/';

        if (!str_starts_with($normalised, $prefix)) {
            return null;
        }

        if (str_contains($normalised, '..') || str_contains($normalised, "\0")) {
            return null;
        }

        return $normalised;
    }

    private function generateBatchId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
