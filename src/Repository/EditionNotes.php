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
 * Bookkeeping beside the signed record: when it was last re-verified, and whether this installation
 * was ever on a paid package.
 *
 * Deliberately not an authority on anything. It lives in a file the site owner can write, so it only
 * ever decides *when to ask again* and how to word an administrator message. Whether anything is
 * unlocked is answered by the signed record alone.
 *
 * It holds no key: the key lives inside the signed record, where it cannot be edited, and is read
 * from there when one is needed. The pre-relocation bookkeeping file is removed on first use.
 */
final class EditionNotes
{
    /** The only keys this file owns. Anything else found on disk is discarded. */
    private const FIELDS = ['verified_at', 'last_paid_package', 'attempted_at'];

    private readonly string $path;
    private readonly string $legacyPath;

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    public function __construct(string $projectDir)
    {
        $base             = rtrim($projectDir, '/\\') . '/var/file_inspector';
        $this->path       = $base . '/state/notes.json';
        $this->legacyPath = $base . '/runtime.json';
    }

    public function verifiedAt(): int
    {
        return (int) ($this->data()['verified_at'] ?? 0);
    }

    /**
     * The last paid package this installation held, if any.
     *
     * A lapsed paid record is re-issued on the free package, so without this an installation could
     * not tell "was always free" from "paid term ended". Messaging only, never entitlement.
     */
    public function lastPaidPackage(): string
    {
        return (string) ($this->data()['last_paid_package'] ?? '');
    }

    /**
     * Whether enough time has passed since the last unattended attempt to make another one.
     *
     * A throttle, not a deadline: whether a re-check is *due* is decided by the signed record. This
     * only keeps a vendor outage from turning into one request per page, and a failed attempt from
     * being retried immediately.
     *
     * A timestamp in the future is treated as no attempt at all. It cannot have happened, so the
     * only way it gets there is someone writing it — and reading it back as "just attempted" would
     * make this file a way to switch the re-check off permanently.
     */
    public function mayAttempt(int $minGap): bool
    {
        $attemptedAt = (int) ($this->data()['attempted_at'] ?? 0);
        $now         = time();

        if ($attemptedAt > $now) {
            return true;
        }

        return ($now - $attemptedAt) >= $minGap;
    }

    /** Notes that the vendor was asked, whatever the answer turns out to be. */
    public function recordAttempt(): void
    {
        $this->write(['attempted_at' => time()] + $this->data());
    }

    public function recordVerification(string $package): void
    {
        $fields = ['verified_at' => time(), 'attempted_at' => time()];

        // Never overwritten by the free package a lapsed record is re-issued on.
        if ('' !== $package && 'free' !== $package) {
            $fields['last_paid_package'] = $package;
        }

        $this->write($fields + $this->data());
    }

    /** Forgets when the record was last confirmed, so the next backend request asks again. */
    public function invalidate(): void
    {
        $this->write(['verified_at' => 0] + $this->data());
    }

    public function clear(): void
    {
        $this->write([]);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return $this->data ??= $this->load();
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        foreach ([$this->path, $this->legacyPath] as $path) {
            if (!is_file($path)) {
                continue;
            }

            $json = file_get_contents($path);
            $data = false === $json ? null : json_decode($json, true);

            if ($path === $this->legacyPath) {
                @unlink($path);
            }

            if (\is_array($data)) {
                return $this->filter($this->fromLegacy($data));
            }
        }

        return [];
    }

    /**
     * The pre-relocation file used prefixed names and also carried the key, which is no longer kept
     * outside the signed record. Only the two harmless values survive the move.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function fromLegacy(array $data): array
    {
        if (isset($data['license_verified_at']) && !isset($data['verified_at'])) {
            $data['verified_at'] = $data['license_verified_at'];
        }

        if (isset($data['license_last_paid_package']) && !isset($data['last_paid_package'])) {
            $data['last_paid_package'] = $data['license_last_paid_package'];
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function write(array $fields): void
    {
        $this->data = $this->filter($fields);
        $dir        = \dirname($this->path);

        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return;
        }

        file_put_contents($this->path, json_encode($this->data, JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($this->path, 0640);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function filter(array $data): array
    {
        return array_intersect_key($data, array_flip(self::FIELDS));
    }
}
