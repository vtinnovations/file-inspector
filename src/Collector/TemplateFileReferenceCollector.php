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

namespace Vtinnovations\FileInspector\Collector;

use Symfony\Component\Finder\Finder;
use Vtinnovations\FileInspector\Dto\ContentMatch;
use Vtinnovations\FileInspector\Dto\FileReference;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Scanner\ContentScanner;
use Vtinnovations\FileInspector\Service\FileRegistry;

/**
 * Collects file references found in the project's own templates and code.
 *
 * Scans `templates/`, `contao/`, `src/` and `config/` for template, PHP, config
 * and script files and feeds each file's content through ContentScanner. This
 * catches files referenced via hardcoded paths, e.g.:
 *
 *   <img src="/files/intern/common/icon.svg">
 *   {{ asset('files/theme/img/logo.png') }}
 *   <?php echo $this->asset('files/...') ?>
 *   $GLOBALS['TL_CSS'][] = 'files/theme/css/extra.css';   (src/, contao/config/)
 *
 * These references are invisible to the database collectors because they live
 * in files, not in tl_content/tl_article/etc. rows.
 *
 * Implements NormalCollectorInterface so it runs in both Normal and Deep modes:
 * a file only PHP code uses must not look unreferenced in the default mode, since
 * that is the list operators delete from. These folders are small on a typical
 * site; vendor/ (large, and third-party code rarely names site uploads) stays
 * Deep-only via SourceFileReferenceCollector.
 *
 * Evidence uses the same shape and "source_" match-type prefix as
 * {@see SourceFileReferenceCollector} — table → project-relative template path,
 * column → literal "source", recordId → 1-based line number. In Deep mode both
 * collectors reach these files, and the identical shape means the runners'
 * signature-based de-duplication drops the second copy on its own.
 */
final class TemplateFileReferenceCollector implements NormalCollectorInterface
{
    /** Template, code and config file extensions to scan. */
    private const EXTENSIONS = ['html5', 'twig', 'html', 'htm', 'php', 'yaml', 'yml', 'json', 'xml', 'js'];

    /** Skip template files larger than this (bytes). */
    private const MAX_FILE_SIZE = 1024 * 1024; // 1 MiB

    /**
     * Project directories relative to projectDir (Contao 4.x/5.x conventions):
     *   - templates/ — app-level template overrides
     *   - contao/    — templates, config/config.php, DCA and language overrides
     *   - src/       — the application's own PHP code
     *   - config/    — Symfony/Contao configuration
     */
    private const PROJECT_DIRS = ['templates', 'contao', 'src', 'config'];

    public function __construct(
        private readonly ContentScanner $contentScanner,
        private readonly FileRegistry $fileRegistry,
        private readonly string $projectDir,
    ) {
    }

    public function collect(): iterable
    {
        $pathToUuid = $this->fileRegistry->getPathToUuidMap();
        $base       = rtrim(str_replace('\\', '/', $this->projectDir), '/');

        foreach (self::PROJECT_DIRS as $relDir) {
            $dir = $base . '/' . $relDir;

            if (!is_dir($dir)) {
                continue;
            }

            $finder = (new Finder())
                ->files()
                ->in($dir)
                ->name('/\.(' . implode('|', self::EXTENSIONS) . ')$/i')
                ->followLinks(false)
                // Symlinked folders are still read (path repositories, shared themes hold real
                // references); an unreadable one must not abort the whole scan.
                ->ignoreUnreadableDirs()
                ->ignoreDotFiles(true)
                ->ignoreVCS(true)
                ->size('<= ' . self::MAX_FILE_SIZE);

            foreach ($finder as $file) {
                $content = @file_get_contents($file->getPathname());

                if (false === $content || '' === $content) {
                    continue;
                }

                // Skip accidentally-misnamed binary files (null-byte check).
                if (str_contains(substr($content, 0, 4096), "\0")) {
                    continue;
                }

                // Build a project-relative path for evidence display.
                $relPath = str_replace('\\', '/', $file->getRelativePathname());
                $templatePath = $relDir . '/' . $relPath;

                yield from $this->scanContent($content, $templatePath, $pathToUuid);
            }
        }
    }

    /**
     * @param array<string, string> $pathToUuid
     * @return iterable<FileReference>
     */
    private function scanContent(string $content, string $templatePath, array $pathToUuid): iterable
    {
        foreach ($this->contentScanner->scan($content) as $match) {
            $uuid = $this->resolveUuid($match, $pathToUuid);

            if (null === $uuid) {
                continue;
            }

            yield new FileReference(
                $uuid,
                new ReferenceEvidence(
                    $templatePath,
                    'source',
                    $this->lineOf($content, $match->matchedValue),
                    $this->truncateMatchedValue($match->matchedValue),
                    'source_' . $match->matchType,
                ),
            );
        }
    }

    /**
     * 1-based line number of the first occurrence of $needle in $content.
     *
     * ContentScanner reports matches without offsets, so the line is recovered
     * by locating the matched text. A template that repeats the same reference
     * reports the first occurrence — enough to point an operator at the file.
     * Returns 0 when the needle cannot be located (never expected).
     */
    private function lineOf(string $content, string $needle): int
    {
        if ('' === $needle) {
            return 0;
        }

        $offset = strpos($content, $needle);

        if (false === $offset) {
            return 0;
        }

        return substr_count($content, "\n", 0, $offset) + 1;
    }

    /**
     * @param array<string, string> $pathToUuid
     */
    private function resolveUuid(ContentMatch $match, array $pathToUuid): ?string
    {
        if ($match->isUuid) {
            return $match->extracted;
        }

        return $pathToUuid[$match->extracted] ?? null;
    }

    private function truncateMatchedValue(string $value, int $max = 120): string
    {
        if (\mb_strlen($value) <= $max) {
            return $value;
        }

        return mb_substr($value, 0, $max - 1) . '…';
    }
}
