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

namespace Vtinnovations\FileInspector\Scanner;

use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Vtinnovations\FileInspector\Dto\FileSystemItem;
use Vtinnovations\FileInspector\Service\IgnoreRules;

/**
 * Walks the configured upload directory (default: /files) recursively and
 * yields every regular file as a {@see FileSystemItem}.
 *
 * Symlinks are ignored entirely: the Finder is configured not to follow them
 * and an additional filter drops any entry that is itself a link. Files and
 * folders matched by IgnoreRules (e.g. files/archive) are silently skipped.
 * The result is a generator so that very large installations are streamed
 * rather than held in memory all at once.
 */
final class FileSystemScanner
{
    public function __construct(
        private readonly string $projectDir,
        private readonly string $uploadPath,
        private readonly IgnoreRules $ignoreRules,
    ) {
    }

    /**
     * @return iterable<FileSystemItem>
     */
    public function scan(): iterable
    {
        $baseDir = $this->projectDir.\DIRECTORY_SEPARATOR.$this->uploadPath;

        if (!is_dir($baseDir)) {
            return;
        }

        $finder = (new Finder())
            ->files()
            ->in($baseDir)
            ->followLinks(false)
            // followLinks(false) alone still recurses into symlinked folders; prune them, so a
            // link out of the tree (or to an unreadable one) is neither listed nor walked.
            ->filter(static fn (\SplFileInfo $f): bool => !$f->isLink(), true)
            ->ignoreUnreadableDirs()
            ->ignoreDotFiles(true)
            ->ignoreVCS(true)
            ->filter(static fn (SplFileInfo $file): bool => !is_link($file->getPathname()))
            ->sortByName();

        foreach ($finder as $file) {
            // Defensive: skip anything that resolved to a link despite the filter.
            if (is_link($file->getPathname())) {
                continue;
            }

            $relativePath = $this->uploadPath.'/'.str_replace('\\', '/', $file->getRelativePathname());

            // Filesystem paths may use non-UTF-8 encodings; normalise to UTF-8 so
            // downstream JSON serialisation never throws on malformed byte sequences.
            if (!mb_check_encoding($relativePath, 'UTF-8')) {
                $relativePath = mb_convert_encoding($relativePath, 'UTF-8', 'ISO-8859-1');
            }

            if ($this->ignoreRules->shouldIgnore($relativePath)) {
                continue;
            }

            yield new FileSystemItem(
                $relativePath,
                $file->getPathname(),
                (int) $file->getSize(),
                (new \DateTimeImmutable())->setTimestamp($file->getMTime()),
            );
        }
    }
}
