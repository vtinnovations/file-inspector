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
 * Persists the user-configurable scan-history retention policy to
 * var/fi_retention.json.
 *
 * Stored as a plain JSON file (like SettingsStore) so it survives cache
 * clears and container rebuilds without a DB migration:
 *
 *   enabled    — whether old scans are auto-deleted at all.
 *   maxAgeDays — scans older than this many days are removed on the next
 *                cleanup (after a scan run). Clamped to a sane range on save.
 *
 * The count-based safety cap (keep last N scans) lives on ScanRetentionManager
 * and is independent of this age policy.
 */
final class RetentionStore
{
    public const DEFAULT_ENABLED      = true;
    public const DEFAULT_MAX_AGE_DAYS = 30;
    public const MIN_DAYS             = 1;
    public const MAX_DAYS             = 3650; // 10 years

    private readonly string $path;

    public function __construct(string $projectDir)
    {
        $this->path = rtrim($projectDir, '/') . '/var/fi_retention.json';
    }

    /**
     * Load the retention policy, falling back to defaults when the file is
     * absent or unreadable.
     *
     * @return array{enabled: bool, maxAgeDays: int}
     */
    public function load(): array
    {
        if (!is_file($this->path)) {
            return $this->defaults();
        }

        $json = file_get_contents($this->path);

        if (false === $json || '' === $json) {
            return $this->defaults();
        }

        try {
            $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->defaults();
        }

        if (!\is_array($data)) {
            return $this->defaults();
        }

        return [
            'enabled'    => (bool) ($data['enabled'] ?? self::DEFAULT_ENABLED),
            'maxAgeDays' => $this->clampDays((int) ($data['maxAgeDays'] ?? self::DEFAULT_MAX_AGE_DAYS)),
        ];
    }

    /**
     * Persist a new retention policy. The day count is clamped to
     * [MIN_DAYS, MAX_DAYS] before writing.
     *
     * @param array{enabled: bool, maxAgeDays: int} $settings
     */
    public function save(array $settings): void
    {
        $dir = \dirname($this->path);

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create settings directory: ' . $dir);
        }

        $normalised = [
            'enabled'    => (bool) ($settings['enabled'] ?? self::DEFAULT_ENABLED),
            'maxAgeDays' => $this->clampDays((int) ($settings['maxAgeDays'] ?? self::DEFAULT_MAX_AGE_DAYS)),
        ];

        file_put_contents(
            $this->path,
            json_encode($normalised, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array{enabled: bool, maxAgeDays: int}
     */
    public function defaults(): array
    {
        return [
            'enabled'    => self::DEFAULT_ENABLED,
            'maxAgeDays' => self::DEFAULT_MAX_AGE_DAYS,
        ];
    }

    private function clampDays(int $days): int
    {
        return max(self::MIN_DAYS, min(self::MAX_DAYS, $days));
    }
}
