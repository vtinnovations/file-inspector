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
 *   ignoredFolderSuffixes — folder rules, matched case-insensitively.
 *     A plain name ("archive", "old stuff") matches a folder of that name at any
 *     depth: files/archive/a.jpg and files/2024/Archive/b.jpg are both ignored.
 *     A path ("Bilder/Archiv") matches that folder relative to the upload root.
 *     Default: ['archive', 'backup', 'import', 'old', 'legacy'].
 *
 *   ignoredExtensions — extensions WITHOUT a leading dot, matched case-insensitively.
 *     A dotted rule ("tar.gz") matches that many trailing name parts.
 *     Default: ['php', 'phar', 'phtml'].
 *
 * Every rule may use glob wildcards (*, ?, [...]), applied per path segment.
 * Ignoring is the safe direction: an ignored file is never offered for deletion.
 */
final class IgnoreRules
{
    /** Longest folder rule accepted (bytes). */
    public const MAX_FOLDER_LENGTH = 255;

    /** Longest extension rule accepted (bytes). */
    public const MAX_EXTENSION_LENGTH = 30;

    private readonly string $uploadPrefix;

    /** @var list<list<string>> folder rules, each split into lower-cased segments */
    private readonly array $folderRules;

    /** @var list<string> lower-cased extension rules */
    private readonly array $extensionRules;

    private readonly array $ignoredFolderSuffixes;
    private readonly array $ignoredExtensions;

    public function __construct(
        private readonly string $uploadPath,
        SettingsStore $settingsStore,
    ) {
        $settings                    = $settingsStore->load();
        $this->ignoredFolderSuffixes = $settings['ignoredFolders'];
        $this->ignoredExtensions     = $settings['ignoredExtensions'];
        $this->uploadPrefix          = rtrim($uploadPath, '/') . '/';

        $folders = [];
        foreach ($this->ignoredFolderSuffixes as $rule) {
            $normalised = self::normaliseFolderRule((string) $rule, $uploadPath);
            if ('' !== $normalised && null === self::folderRuleError($normalised)) {
                $folders[] = explode('/', mb_strtolower($normalised));
            }
        }

        $extensions = [];
        foreach ($this->ignoredExtensions as $rule) {
            $normalised = self::normaliseExtensionRule((string) $rule);
            if ('' !== $normalised && null === self::extensionRuleError($normalised)) {
                $extensions[] = $normalised;
            }
        }

        $this->folderRules    = $folders;
        $this->extensionRules = $extensions;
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

        $segments = explode('/', mb_strtolower($localPath));
        $fileName = (string) array_pop($segments); // what is left are the folders

        foreach ($this->folderRules as $rule) {
            if ($this->matchesFolderRule($segments, $rule)) {
                return true;
            }
        }

        foreach ($this->extensionRules as $rule) {
            if ($this->matchesExtensionRule($fileName, $rule)) {
                return true;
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
     * The form a folder rule is stored and matched in: forward slashes, no leading or trailing
     * slash, no repeated slashes, and no upload-directory prefix — people naturally type
     * "files/archive" or "/archive/" for the folder "archive".
     */
    public static function normaliseFolderRule(string $rule, string $uploadPath): string
    {
        $rule = trim(str_replace('\\', '/', $rule));
        $rule = trim((string) preg_replace('~/+~', '/', $rule), '/');
        $root = trim($uploadPath, '/');

        if ('' !== $root && 0 === mb_stripos($rule . '/', $root . '/')) {
            $rule = trim(mb_substr($rule, mb_strlen($root)), '/');
        }

        return $rule;
    }

    /** Why a normalised folder rule cannot be used, or null when it is fine. */
    public static function folderRuleError(string $rule): ?string
    {
        if ('' === $rule) {
            return 'empty';
        }

        if (\strlen($rule) > self::MAX_FOLDER_LENGTH) {
            return 'too_long';
        }

        if (!mb_check_encoding($rule, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $rule)) {
            return 'invalid_char';
        }

        foreach (explode('/', $rule) as $segment) {
            if ('.' === $segment || '..' === $segment) {
                return 'traversal';
            }
        }

        return null;
    }

    /** Extensions are stored lower-case and without leading dots (".PHP" → "php"). */
    public static function normaliseExtensionRule(string $rule): string
    {
        return mb_strtolower(ltrim(trim($rule), '.'));
    }

    /** Why a normalised extension rule cannot be used, or null when it is fine. */
    public static function extensionRuleError(string $rule): ?string
    {
        if ('' === $rule) {
            return 'empty';
        }

        if (\strlen($rule) > self::MAX_EXTENSION_LENGTH) {
            return 'too_long';
        }

        if (!preg_match('/^[\p{L}\p{N}_\-*?\[\]]+(?:\.[\p{L}\p{N}_\-*?\[\]]+)*$/u', $rule)) {
            return 'invalid_char';
        }

        return null;
    }

    /**
     * One segment: the rule matches a folder of that name anywhere in the path.
     * Several segments: the rule matches that folder chain from the upload root.
     *
     * @param list<string> $folders lower-cased folder segments of the file's path
     * @param list<string> $rule    lower-cased rule segments
     */
    private function matchesFolderRule(array $folders, array $rule): bool
    {
        if (1 === \count($rule)) {
            foreach ($folders as $folder) {
                if ($this->segmentMatches($folder, $rule[0])) {
                    return true;
                }
            }

            return false;
        }

        if (\count($folders) < \count($rule)) {
            return false;
        }

        foreach ($rule as $i => $segment) {
            if (!$this->segmentMatches($folders[$i], $segment)) {
                return false;
            }
        }

        return true;
    }

    /** "tar.gz" is compared with the last two name parts, "php" with the last one. */
    private function matchesExtensionRule(string $fileName, string $rule): bool
    {
        $wanted = substr_count($rule, '.') + 1;
        $parts  = explode('.', $fileName);

        // The base name before the first extension never counts as an extension.
        if (\count($parts) <= $wanted) {
            return false;
        }

        return $this->segmentMatches(implode('.', \array_slice($parts, -$wanted)), $rule);
    }

    /**
     * Both sides are already lower-cased, so this is case-insensitive for umlauts too. An exact
     * match always counts, so a real folder named "Bilder [alt]" is not read as a glob class.
     */
    private function segmentMatches(string $value, string $pattern): bool
    {
        return $value === $pattern || fnmatch($pattern, $value);
    }
}
