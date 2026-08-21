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
 * Safety net for in-place minification: a copy of each original file's bytes, taken immediately
 * before {@see MinifyService::minifyFiles()} overwrites it.
 *
 * Layout: var/fi_minify_backups/{batchId}/{token} — one file per backed-up original, named by a
 * random token rather than its original relative path, so no directory nesting or path
 * sanitisation is needed here. Each batch directory also holds a manifest.jsonl, an append-only
 * JSON-Lines file recording which token corresponds to which original path.
 *
 * Unlike {@see BinStore}, this is not a restore workflow: the original file is never moved, only
 * copied, and it still exists at its original path (with new, minified content) the moment this
 * returns. There is deliberately no restore() method and no backend UI for it in this version —
 * recovering a bad minify is a manual operation: read manifest.jsonl in the batch directory and
 * copy the token file back over the live path.
 */
final class MinifyBackupStore
{
    private const TOKEN_BYTES = 16;

    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * Copy $absolutePath's current bytes into this batch's backup directory and record the mapping.
     *
     * @throws \RuntimeException if the original file cannot be copied.
     */
    public function backup(string $batchId, string $relativePath, string $absolutePath): string
    {
        $batchDir = $this->batchDir($batchId);

        if (!is_dir($batchDir) && !@mkdir($batchDir, 0750, true) && !is_dir($batchDir)) {
            throw new \RuntimeException('The minify backup directory could not be created.');
        }

        $token  = bin2hex(random_bytes(self::TOKEN_BYTES));
        $target = $batchDir . \DIRECTORY_SEPARATOR . $token;

        if (!@copy($absolutePath, $target)) {
            throw new \RuntimeException(\sprintf('Could not back up "%s" before minifying it.', $relativePath));
        }

        $this->appendManifest($batchDir, [
            'time'  => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'token' => $token,
            'path'  => $relativePath,
            'size'  => (int) filesize($target),
        ]);

        return $token;
    }

    /**
     * Keep only the newest $maxBatches batch directories (by modification time); delete the rest.
     *
     * Best-effort: called opportunistically after each minify batch, never on a schedule of its
     * own, so a failure here must never surface as an error to the operator.
     */
    public function purgeOldBatches(int $maxBatches = 20): void
    {
        $root = $this->rootDir();

        if (!is_dir($root)) {
            return;
        }

        $batchDirs = glob($root . \DIRECTORY_SEPARATOR . '*', \GLOB_ONLYDIR) ?: [];

        if (\count($batchDirs) <= $maxBatches) {
            return;
        }

        usort($batchDirs, static fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));

        foreach (\array_slice($batchDirs, $maxBatches) as $stale) {
            $this->removeDirectory($stale);
        }
    }

    /** @param array<string, mixed> $entry */
    private function appendManifest(string $batchDir, array $entry): void
    {
        $line = json_encode($entry, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n";

        @file_put_contents($batchDir . \DIRECTORY_SEPARATOR . 'manifest.jsonl', $line, \FILE_APPEND | \LOCK_EX);
    }

    private function removeDirectory(string $dir): void
    {
        $items = scandir($dir);

        if (false === $items) {
            return;
        }

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }

            $path = $dir . \DIRECTORY_SEPARATOR . $item;

            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    private function batchDir(string $batchId): string
    {
        return $this->rootDir() . \DIRECTORY_SEPARATOR . $batchId;
    }

    private function rootDir(): string
    {
        return $this->projectDir . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fi_minify_backups';
    }
}
