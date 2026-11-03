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

namespace Vtinnovations\FileInspector\Repository;

/**
 * Holds the signed record exactly as the vendor issued it, together with the seal it arrived under.
 *
 * The bytes are stored verbatim and never re-encoded: the signature covers a canonical byte
 * sequence, so pretty-printing or re-serialising the file would break verification.
 *
 * Record and seal are one logical transaction. They are validated, staged, backed up, activated and
 * re-read under an exclusive lock, and rolled back together if the activated pair does not verify —
 * an installation must never end up with bytes and a seal that disagree.
 *
 * Beside them it keeps the vendor's signed withdrawal notices — one per licence, named after a
 * digest of the key they concern, never the key itself. They are the floor rollback protection
 * compares against, so they deliberately survive both a replacement and a removal: a record
 * restored from a backup that predates a withdrawal must not win the entitlement back.
 *
 * The directory is private (`var/`), outside the document root, and no path here is ever derived
 * from request data.
 */
final class EditionRecordStore
{
    private readonly string $dir;

    /** The pre-relocation single-file store, adopted once and then removed. */
    private readonly string $legacyPath;

    public function __construct(string $projectDir)
    {
        $base             = rtrim($projectDir, '/\\') . '/var/file_inspector';
        $this->dir        = $base . '/state';
        $this->legacyPath = $base . '/license.json';
    }

    /** The raw record bytes, or null when nothing is stored. */
    public function readRecord(): ?string
    {
        $raw = $this->read($this->path('record'));

        if (null !== $raw) {
            return $raw;
        }

        return $this->adoptLegacy();
    }

    /**
     * The seal the current record arrived under, or null for a record adopted from the pre-seal
     * store. Absence is not a failure — the record's own signature is the local authority — but a
     * present seal must describe the present bytes.
     *
     * @return array<string, mixed>|null
     */
    public function readSeal(): ?array
    {
        $raw = $this->read($this->path('seal'));

        if (null === $raw) {
            return null;
        }

        $seal = json_decode($raw, true);

        return \is_array($seal) ? $seal : null;
    }

    /**
     * The signed withdrawal notice held for one licence, or null when none was ever delivered.
     *
     * Returned as the bytes it arrived as: its own signature is what makes it trustworthy, so it is
     * re-proven on every read rather than believed because it is on disk.
     */
    public function readWithdrawal(string $licenseKey): ?string
    {
        return $this->read($this->withdrawalPath($licenseKey));
    }

    /** Stores one signed withdrawal notice verbatim, atomically. */
    public function writeWithdrawal(string $licenseKey, string $bytes): bool
    {
        if (!$this->ensureDir()) {
            return false;
        }

        $lock = $this->acquireLock();

        if (null === $lock) {
            return false;
        }

        $path   = $this->withdrawalPath($licenseKey);
        $staged = $path . '.new';

        try {
            return $this->writeAtomicCandidate($staged, $bytes) && @rename($staged, $path);
        } finally {
            $this->drop([$staged]);
            $this->releaseLock($lock);
        }
    }

    /**
     * Replaces record and seal as one transaction.
     *
     * `$verify` is handed the candidate bytes and must say whether they are acceptable. It runs
     * twice: once against the staged copy before anything is activated, and once against the
     * activated pair afterwards. A failure at either point restores the previous state.
     *
     * @param array<string, mixed>|null $seal
     * @param callable(string): bool    $verify
     */
    public function replace(string $bytes, ?array $seal, callable $verify): bool
    {
        if (!$this->ensureDir()) {
            return false;
        }

        $lock = $this->acquireLock();

        if (null === $lock) {
            return false;
        }

        $recordPath = $this->path('record');
        $sealPath   = $this->path('seal');
        $stagedPair = [$recordPath . '.new', $sealPath . '.new'];
        $backupPair = [$recordPath . '.bak', $sealPath . '.bak'];

        try {
            $sealBytes = null === $seal
                ? null
                : json_encode($seal, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if (false === $sealBytes) {
                return false;
            }

            // 1. Stage on the same filesystem, so activation below is a rename and not a copy.
            if (!$this->writeAtomicCandidate($stagedPair[0], $bytes)) {
                return false;
            }

            if (null !== $sealBytes && !$this->writeAtomicCandidate($stagedPair[1], $sealBytes)) {
                $this->drop($stagedPair);

                return false;
            }

            // 2. Re-read what actually landed and judge that, not what we meant to write.
            $staged = $this->read($stagedPair[0]);

            if (null === $staged || !$verify($staged)) {
                $this->drop($stagedPair);

                return false;
            }

            // 3. Keep the outgoing pair so a failed activation has something to return to.
            $this->backup($recordPath, $backupPair[0]);
            $this->backup($sealPath, $backupPair[1]);

            // 4. Activate both.
            if (!@rename($stagedPair[0], $recordPath)) {
                $this->drop($stagedPair);

                return false;
            }

            if (null === $sealBytes) {
                @unlink($sealPath);
            } elseif (!@rename($stagedPair[1], $sealPath)) {
                $this->rollback($recordPath, $sealPath, $backupPair);
                $this->drop($stagedPair);

                return false;
            }

            // 5. Prove the activated state reads back and still verifies; otherwise roll back.
            $active = $this->read($recordPath);

            if (null === $active || !hash_equals($bytes, $active) || !$verify($active)) {
                $this->rollback($recordPath, $sealPath, $backupPair);

                return false;
            }

            $this->drop($backupPair);

            return true;
        } finally {
            $this->drop($stagedPair);
            $this->releaseLock($lock);
        }
    }

    /**
     * Removes the record, its seal and any staged or backed-up remnant.
     *
     * The withdrawal notices are deliberately left in place. Removing the licence is an
     * administrator's own housekeeping; it is not permission to forget that the vendor withdrew one,
     * or "Remove Licence" followed by restoring a backup would be the way around a revocation.
     */
    public function clear(): void
    {
        $lock = $this->acquireLock();

        foreach (['record', 'seal'] as $name) {
            foreach (['', '.new', '.bak'] as $suffix) {
                $path = $this->path($name) . $suffix;

                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }

        if (is_file($this->legacyPath)) {
            @unlink($this->legacyPath);
        }

        if (null !== $lock) {
            $this->releaseLock($lock);
        }
    }

    private function path(string $name): string
    {
        return $this->dir . '/' . $name . '.json';
    }

    /**
     * One notice per licence, addressed by a truncated digest of its key.
     *
     * A digest rather than the key so nothing on disk carries it, and per licence rather than one
     * shared file so a later withdrawal of a second licence cannot overwrite — and thereby
     * forget — the first one's floor.
     */
    private function withdrawalPath(string $licenseKey): string
    {
        return $this->path('withdrawn-' . substr(hash('sha256', $licenseKey), 0, 32));
    }

    private function read(string $path): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $raw = file_get_contents($path);

        return false === $raw || '' === $raw ? null : $raw;
    }

    /**
     * Moves a record written by the pre-relocation store into the new one.
     *
     * It arrives without a seal and, being older than the multi-domain fields, without them either —
     * so it is rollback material that requires a refresh before it can grant anything. Migrating it
     * rather than reading both locations is what keeps two stores from ever disagreeing.
     */
    private function adoptLegacy(): ?string
    {
        $raw = $this->read($this->legacyPath);

        if (null === $raw || !$this->ensureDir()) {
            return null;
        }

        if ($this->writeAtomicCandidate($this->path('record') . '.new', $raw)
            && @rename($this->path('record') . '.new', $this->path('record'))
        ) {
            @unlink($this->legacyPath);
        }

        return $raw;
    }

    private function writeAtomicCandidate(string $path, string $contents): bool
    {
        $handle = @fopen($path, 'wb');

        if (false === $handle) {
            return false;
        }

        try {
            if (false === fwrite($handle, $contents)) {
                return false;
            }

            // Durability before the rename: a crash between the two must not leave a file whose
            // name says "active" and whose contents are half a record.
            fflush($handle);

            if (\function_exists('fsync')) {
                @fsync($handle);
            }
        } finally {
            fclose($handle);
        }

        @chmod($path, 0640);

        return true;
    }

    private function backup(string $path, string $backup): void
    {
        if (is_file($path)) {
            @copy($path, $backup);
        } else {
            @unlink($backup);
        }
    }

    /**
     * @param array{0: string, 1: string} $backupPair
     */
    private function rollback(string $recordPath, string $sealPath, array $backupPair): void
    {
        foreach ([[$backupPair[0], $recordPath], [$backupPair[1], $sealPath]] as [$backup, $target]) {
            if (is_file($backup)) {
                @rename($backup, $target);
            } else {
                @unlink($target);
            }
        }
    }

    /**
     * @param list<string> $paths
     */
    private function drop(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function ensureDir(): bool
    {
        return is_dir($this->dir) || @mkdir($this->dir, 0750, true) || is_dir($this->dir);
    }

    /** @return resource|null */
    private function acquireLock()
    {
        if (!$this->ensureDir()) {
            return null;
        }

        $handle = @fopen($this->dir . '/.lock', 'c');

        if (false === $handle) {
            return null;
        }

        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param resource $handle */
    private function releaseLock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
