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
 * Persists ignore-rule configuration to var/fi_settings.json.
 *
 * Settings are stored as a plain JSON file so they survive cache clears and
 * container rebuilds without requiring a database migration. The defaults
 * (applied when no settings file exists) cover the most common cases:
 *
 *   ignoredFolders    — folder names to skip inside the upload directory.
 *   ignoredExtensions — file extensions (without dot) to skip everywhere.
 *
 * Each entry supports exact names OR wildcard glob patterns (*, ?, [...]).
 * Regex is reserved for a future version; entries that look like regex are
 * rejected at validation time with a clear error message.
 */
final class SettingsStore
{
    /** Defaults applied when no settings file exists yet. */
    public const DEFAULT_FOLDERS    = ['archive', 'backup', 'import', 'old', 'legacy'];
    public const DEFAULT_EXTENSIONS = ['php', 'phar', 'phtml'];

    private readonly string $path;

    public function __construct(string $projectDir)
    {
        $this->path = rtrim($projectDir, '/') . '/var/fi_settings.json';
    }

    /**
     * Load current settings, falling back to defaults when the file is absent
     * or unreadable. Always returns a canonical array with both keys present.
     *
     * @return array{ignoredFolders: string[], ignoredExtensions: string[]}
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
            'ignoredFolders'    => self::sanitiseList($data['ignoredFolders'] ?? self::DEFAULT_FOLDERS),
            'ignoredExtensions' => self::sanitiseList($data['ignoredExtensions'] ?? self::DEFAULT_EXTENSIONS),
        ];
    }

    /**
     * Persist a new set of settings.
     *
     * @param array{ignoredFolders: string[], ignoredExtensions: string[]} $settings
     */
    public function save(array $settings): void
    {
        $dir = \dirname($this->path);

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create settings directory: ' . $dir);
        }

        file_put_contents(
            $this->path,
            json_encode($settings, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Delete the settings file, causing the next load() to return defaults.
     */
    public function reset(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /**
     * Whether the saved settings differ from the defaults. A file that was saved
     * back to exactly the defaults (e.g. a rule added, then removed) is not custom.
     */
    public function hasCustomSettings(): bool
    {
        if (!is_file($this->path)) {
            return false;
        }

        $normalise = static function (array $settings): array {
            foreach ($settings as $key => $list) {
                $list = array_map('strtolower', $list);
                sort($list);
                $settings[$key] = $list;
            }
            ksort($settings);

            return $settings;
        };

        return $normalise($this->load()) !== $normalise($this->defaults());
    }

    /**
     * @return array{ignoredFolders: string[], ignoredExtensions: string[]}
     */
    public function defaults(): array
    {
        return [
            'ignoredFolders'    => self::DEFAULT_FOLDERS,
            'ignoredExtensions' => self::DEFAULT_EXTENSIONS,
        ];
    }

    /** @return string[] */
    private static function sanitiseList(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), $raw),
            static fn (string $v): bool => '' !== $v,
        )));
    }
}
