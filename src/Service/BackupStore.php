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

use Vtinnovations\FileInspector\Dto\BackupManifest;

/**
 * Persists pending "Backup & Delete" sessions to disk so the workflow can span
 * multiple HTTP requests without ever downloading a ZIP and deleting files in
 * the same request.
 *
 * For each pending backup two files are written to var/fi_backups/:
 *
 *   {token}.zip   — the archive produced by {@see CleanupService::createZip()}.
 *   {token}.json  — a manifest (see {@see BackupManifest}) enriched with the
 *                   validated selection map, totals, and originating scan mode.
 *
 * The token is a 32-character hex string (16 random bytes). It is both the
 * filename stem and the only credential needed to download or finalise the
 * backup; combined with the authenticated backend session it gates access.
 * Token format is strictly validated before any path is built, so a crafted
 * value can never escape the storage directory.
 *
 * Records are removed explicitly when the user confirms deletion or cancels,
 * and {@see purgeStale()} clears orphans left behind by closed browser tabs.
 */
final class BackupStore
{
    /** Number of random bytes in a token; the hex string is twice this length. */
    private const TOKEN_BYTES = 16;

    /** Default age after which an untouched pending backup is considered orphaned. */
    private const DEFAULT_MAX_AGE_SECONDS = 1800; // 30 minutes

    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * Move a freshly created ZIP into managed storage and write its manifest.
     *
     * @param array<string, string> $selection Validated path => FileStatus-value map.
     *
     * @return string The opaque token identifying the stored backup.
     *
     * @throws \RuntimeException if storage cannot be prepared or the archive cannot be moved.
     */
    public function store(
        string $zipPath,
        array $selection,
        int $count,
        int $bytes,
        string $mode,
        int $scanId = 0,
    ): string {
        $dir = $this->dir();

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create the backup storage directory.');
        }

        $token   = bin2hex(random_bytes(self::TOKEN_BYTES));
        $destZip = $dir . \DIRECTORY_SEPARATOR . $token . '.zip';

        if (!$this->moveFile($zipPath, $destZip)) {
            throw new \RuntimeException('Could not move the backup archive into storage.');
        }

        $manifest = new BackupManifest(new \DateTimeImmutable(), $scanId, array_keys($selection));

        $payload = $manifest->toArray() + [
            'selection' => $selection,
            'count'     => $count,
            'bytes'     => $bytes,
            'mode'      => $mode,
            'zip'       => $token . '.zip',
        ];

        $json = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT);

        if (false === @file_put_contents($dir . \DIRECTORY_SEPARATOR . $token . '.json', $json, \LOCK_EX)) {
            @unlink($destZip);
            throw new \RuntimeException('Could not write the backup manifest.');
        }

        return $token;
    }

    /**
     * Load a pending backup record by token.
     *
     * @return array{token: string, selection: array<string, string>, count: int, bytes: int, mode: string, createdAt: string, zipPath: string}|null
     *         Null when the token is malformed, the manifest is missing, or it cannot be parsed.
     */
    public function load(string $token): ?array
    {
        if (!$this->isValidToken($token)) {
            return null;
        }

        $jsonFile = $this->dir() . \DIRECTORY_SEPARATOR . $token . '.json';

        if (!is_file($jsonFile)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($jsonFile), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (!\is_array($data)) {
            return null;
        }

        $selection = [];

        foreach ((array) ($data['selection'] ?? []) as $path => $status) {
            if (\is_string($path) && \is_string($status)) {
                $selection[$path] = $status;
            }
        }

        return [
            'token'     => $token,
            'selection' => $selection,
            'count'     => (int) ($data['count'] ?? \count($selection)),
            'bytes'     => (int) ($data['bytes'] ?? 0),
            'mode'      => (string) ($data['mode'] ?? 'normal'),
            'createdAt' => (string) ($data['createdAt'] ?? ''),
            'zipPath'   => $this->dir() . \DIRECTORY_SEPARATOR . $token . '.zip',
        ];
    }

    /**
     * Return the absolute path to a stored ZIP archive, or null when it does not exist.
     */
    public function zipPath(string $token): ?string
    {
        if (!$this->isValidToken($token)) {
            return null;
        }

        $zip = $this->dir() . \DIRECTORY_SEPARATOR . $token . '.zip';

        return is_file($zip) ? $zip : null;
    }

    /**
     * Remove a pending backup's archive and manifest. Safe to call with an
     * unknown or already-removed token.
     */
    public function discard(string $token): void
    {
        if (!$this->isValidToken($token)) {
            return;
        }

        foreach (['.zip', '.json'] as $ext) {
            $file = $this->dir() . \DIRECTORY_SEPARATOR . $token . $ext;

            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Delete pending backups older than $maxAgeSeconds. Called before creating a
     * new backup so abandoned sessions (closed tabs) never accumulate on disk.
     */
    public function purgeStale(int $maxAgeSeconds = self::DEFAULT_MAX_AGE_SECONDS): void
    {
        $dir = $this->dir();

        if (!is_dir($dir)) {
            return;
        }

        $cutoff = time() - max(60, $maxAgeSeconds);

        foreach (glob($dir . \DIRECTORY_SEPARATOR . '*.json') ?: [] as $jsonFile) {
            if ((int) @filemtime($jsonFile) < $cutoff) {
                $this->discard(basename($jsonFile, '.json'));
            }
        }

        // Sweep orphan archives whose manifest is already gone.
        foreach (glob($dir . \DIRECTORY_SEPARATOR . '*.zip') ?: [] as $zipFile) {
            if ((int) @filemtime($zipFile) < $cutoff) {
                @unlink($zipFile);
            }
        }
    }

    // ── Internals ──────────────────────────────────────────────────────────────

    private function dir(): string
    {
        return $this->projectDir . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fi_backups';
    }

    private function isValidToken(string $token): bool
    {
        return self::TOKEN_BYTES * 2 === \strlen($token) && ctype_xdigit($token);
    }

    /**
     * Move a file, falling back to copy+unlink when rename() fails across
     * filesystem boundaries (e.g. temp dir on a different mount).
     */
    private function moveFile(string $src, string $dest): bool
    {
        if (@rename($src, $dest)) {
            return true;
        }

        if (@copy($src, $dest)) {
            @unlink($src);
            return true;
        }

        return false;
    }
}
