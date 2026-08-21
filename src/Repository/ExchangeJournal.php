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
 * Remembers which vendor deliveries have already been handled, so a redelivery is answered instead
 * of being applied a second time, and a captured one cannot be replayed as something new.
 *
 * Per delivery it keeps only: the request id, a digest of its nonce, a digest of the exact body that
 * was authenticated, the version that resulted and when it happened. No packet, no payload, no key,
 * no signature — an entry is enough to recognise a repeat and nothing else.
 *
 * The distinction that matters: the same id with the same authenticated body is a retry and is
 * idempotent; the same id with a different body is an attempt to reuse an id and is refused.
 *
 * Reads and writes happen under an exclusive lock. On a multi-node deployment the state directory
 * must therefore be on shared storage — see Documentation/Licensing.en.md.
 */
final class ExchangeJournal
{
    /** Comfortably longer than any retry window, short enough that the file stays small. */
    private const RETENTION_SECONDS = 30 * 86400;

    /** Hard cap in case deliveries ever arrive far more often than expected. */
    private const MAX_ENTRIES = 500;

    private readonly string $dir;
    private readonly string $path;

    public function __construct(string $projectDir)
    {
        $this->dir  = rtrim($projectDir, '/\\') . '/var/file_inspector/state';
        $this->path = $this->dir . '/deliveries.json';
    }

    /**
     * The recorded outcome of a request id, or null when it has not been seen.
     *
     * @return array{body: string, version: int, at: int}|null
     */
    public function find(string $requestId): ?array
    {
        return $this->load()[$requestId] ?? null;
    }

    /** Whether a nonce has already been spent, whatever request id carried it. */
    public function nonceSpent(string $nonce): bool
    {
        $digest = $this->digest($nonce);

        foreach ($this->load() as $entry) {
            if (hash_equals($entry['nonce'], $digest)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $bodyHash lowercase hex SHA-256 of the exact authenticated request body
     */
    public function remember(string $requestId, string $nonce, string $bodyHash, int $version): void
    {
        $handle = $this->lock();

        if (null === $handle) {
            return;
        }

        try {
            $entries             = $this->readEntries();
            $entries[$requestId] = [
                'nonce'   => $this->digest($nonce),
                'body'    => $bodyHash,
                'version' => $version,
                'at'      => time(),
            ];

            $this->persist($this->prune($entries));
        } finally {
            $this->unlock($handle);
        }
    }

    /**
     * @return array<string, array{nonce: string, body: string, version: int, at: int}>
     */
    private function load(): array
    {
        return $this->readEntries();
    }

    /**
     * @param array<string, array{nonce: string, body: string, version: int, at: int}> $entries
     *
     * @return array<string, array{nonce: string, body: string, version: int, at: int}>
     */
    private function prune(array $entries): array
    {
        $cutoff  = time() - self::RETENTION_SECONDS;
        $entries = array_filter($entries, static fn (array $entry): bool => $entry['at'] >= $cutoff);

        if (\count($entries) > self::MAX_ENTRIES) {
            // Oldest first, so the newest — the ones a retry could still reference — survive.
            uasort($entries, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            $entries = \array_slice($entries, -self::MAX_ENTRIES, null, true);
        }

        return $entries;
    }

    /**
     * @return array<string, array{nonce: string, body: string, version: int, at: int}>
     */
    private function readEntries(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $json = file_get_contents($this->path);

        if (false === $json || '' === $json) {
            return [];
        }

        $data = json_decode($json, true);

        if (!\is_array($data)) {
            return [];
        }

        $entries = [];

        foreach ($data as $requestId => $entry) {
            if (\is_string($requestId) && \is_array($entry) && isset($entry['nonce'], $entry['body'], $entry['at'])) {
                $entries[$requestId] = [
                    'nonce'   => (string) $entry['nonce'],
                    'body'    => (string) $entry['body'],
                    'version' => (int) ($entry['version'] ?? 0),
                    'at'      => (int) $entry['at'],
                ];
            }
        }

        return $entries;
    }

    /**
     * @param array<string, array{nonce: string, body: string, version: int, at: int}> $entries
     */
    private function persist(array $entries): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            return;
        }

        // Written atomically: a half-written journal would read back as empty, and every already
        // applied delivery would look new again.
        $tmp = $this->path . '.tmp';

        if (false === file_put_contents($tmp, json_encode($entries, JSON_UNESCAPED_SLASHES))) {
            return;
        }

        @chmod($tmp, 0640);

        if (!@rename($tmp, $this->path)) {
            @unlink($tmp);
        }
    }

    /** A one-way digest: recognising a repeat never requires keeping the value itself. */
    private function digest(string $value): string
    {
        return hash('sha256', $value);
    }

    /** @return resource|null */
    private function lock()
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            return null;
        }

        $handle = @fopen($this->dir . '/.journal.lock', 'c');

        if (false === $handle || !flock($handle, LOCK_EX)) {
            if (false !== $handle) {
                fclose($handle);
            }

            return null;
        }

        return $handle;
    }

    /** @param resource $handle */
    private function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
