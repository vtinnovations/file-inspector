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
 * Remembers which files this tool has minified, so the Minify list can show an accurate
 * "already minified" badge after the fact.
 *
 * Filename alone cannot tell this: minifying in place never renames the file, so "app.css" looks
 * exactly the same before and after. This is a flat JSON map of relative path => size at the
 * moment it was last confirmed minified (var/fi_minified.json).
 *
 * A stored entry is only trusted while the file's current size still matches what was recorded —
 * if the size differs, the file has been replaced (re-uploaded, edited, restored from the bin)
 * since then, so the mark is simply not honoured. No explicit invalidation step is needed.
 */
final class MinifiedFileRegistry
{
    private readonly string $path;

    public function __construct(string $projectDir)
    {
        $this->path = rtrim($projectDir, '/') . '/var/fi_minified.json';
    }

    /** Record that $relativePath is minified at $size bytes (whether just minified or already minimal). */
    public function markMinified(string $relativePath, int $size): void
    {
        $map                = $this->load();
        $map[$relativePath] = $size;
        $this->save($map);
    }

    /** Whether $relativePath is known-minified at its current size. */
    public function isKnownMinified(string $relativePath, int $currentSize): bool
    {
        $map = $this->load();

        return isset($map[$relativePath]) && $map[$relativePath] === $currentSize;
    }

    /** @return array<string, int> */
    private function load(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $json = file_get_contents($this->path);

        if (false === $json || '' === $json) {
            return [];
        }

        try {
            $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!\is_array($data)) {
            return [];
        }

        $map = [];

        foreach ($data as $path => $size) {
            if (\is_string($path) && \is_int($size)) {
                $map[$path] = $size;
            }
        }

        return $map;
    }

    /**
     * Best-effort: this registry only drives a cosmetic badge, so a write failure must never
     * surface as an error to the operator.
     *
     * @param array<string, int> $map
     */
    private function save(array $map): void
    {
        $dir = \dirname($this->path);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        @file_put_contents(
            $this->path,
            json_encode($map, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
        );
    }
}
