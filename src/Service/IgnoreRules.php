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
 * Determines which files inside the upload directory should be excluded from
 * all scan modes.
 *
 * Configuration is read at construction time from SettingsStore (persisted in
 * var/fi_settings.json). Two exclusion axes are supported:
 *
 *   ignoredFolderSuffixes — folder names relative to the upload root.
 *     Default: ['archive', 'backup', 'import', 'old', 'legacy'].
 *     A file at files/archive/old.jpg is ignored when 'archive' is listed.
 *
 *   ignoredExtensions — lowercase file extensions WITHOUT a leading dot.
 *     Default: ['php', 'phar', 'phtml'].
 *     Example: 'tmp' ignores all *.tmp files.
 *
 * Both lists support exact names AND wildcard glob patterns (*, ?, [...]).
 * Regex support is reserved for a future version.
 */
final class IgnoreRules
{
    private readonly string $uploadPrefix;
    private readonly array  $ignoredFolderSuffixes;
    private readonly array  $ignoredExtensions;

    public function __construct(
        private readonly string $uploadPath,
        SettingsStore $settingsStore,
    ) {
        $settings                    = $settingsStore->load();
        $this->ignoredFolderSuffixes = $settings['ignoredFolders'];
        $this->ignoredExtensions     = $settings['ignoredExtensions'];
        $this->uploadPrefix          = rtrim($uploadPath, '/') . '/';
    }

    /**
     * Returns true when the given DBAFS-relative path should be excluded from
     * the scan entirely.
     */
    public function shouldIgnore(string $relativePath): bool
    {
        $localPath = str_starts_with($relativePath, $this->uploadPrefix)
            ? substr($relativePath, \strlen($this->uploadPrefix))
            : $relativePath;

        foreach ($this->ignoredFolderSuffixes as $pattern) {
            if ($this->matchesFolderPattern($localPath, (string) $pattern)) {
                return true;
            }
        }

        if ([] !== $this->ignoredExtensions) {
            $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));

            foreach ($this->ignoredExtensions as $pattern) {
                if ($this->matchesExtensionPattern($ext, (string) $pattern)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return string[] */
    public function ignoredFolderSuffixes(): array
    {
        return $this->ignoredFolderSuffixes;
    }

    /** @return string[] */
    public function ignoredExtensions(): array
    {
        return $this->ignoredExtensions;
    }

    /**
     * Exact patterns: check whether the local path starts with the folder prefix.
     * Wildcard patterns: match the first path segment only (fnmatch, case-fold).
     */
    private function matchesFolderPattern(string $localPath, string $pattern): bool
    {
        if (!$this->isGlob($pattern)) {
            return str_starts_with($localPath, rtrim($pattern, '/') . '/');
        }

        $firstSegment = explode('/', $localPath)[0] ?? '';

        return fnmatch($pattern, $firstSegment, \FNM_CASEFOLD);
    }

    /**
     * Exact patterns: direct equality check (case-insensitive).
     * Wildcard patterns: fnmatch against the file extension (case-fold).
     */
    private function matchesExtensionPattern(string $ext, string $pattern): bool
    {
        if (!$this->isGlob($pattern)) {
            return $ext === strtolower($pattern);
        }

        return fnmatch($pattern, $ext, \FNM_CASEFOLD);
    }

    private function isGlob(string $pattern): bool
    {
        return str_contains($pattern, '*')
            || str_contains($pattern, '?')
            || str_contains($pattern, '[');
    }
}
