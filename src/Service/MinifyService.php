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

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Dbafs;
use MatthiasMullie\Minify\CSS;
use MatthiasMullie\Minify\JS;
use Vtinnovations\FileInspector\Dto\MinifiableFile;
use Vtinnovations\FileInspector\Dto\MinifyResult;
use Vtinnovations\FileInspector\Dto\MinifySelectionSummary;
use Vtinnovations\FileInspector\Scanner\FileSystemScanner;
use Vtinnovations\FileInspector\Scanner\LegacyPathEncoding;

/**
 * Lists every CSS/JS file under the upload directory and minifies a selection of them in place.
 *
 * Unlike the unused-file scan, the list here is not filtered by usage status — every .css/.js file
 * is shown regardless of whether anything references it, since a file being unreferenced has
 * nothing to do with whether it's worth minifying.
 *
 * Minification overwrites the original file's content at its original path; there is no new
 * "foo.min.css" sibling. Only whitespace/comment-level minification is performed (matthiasmullie/
 * minify), never variable renaming or other transforms that could change behaviour. Before each
 * overwrite the original bytes are copied to {@see MinifyBackupStore} so a bad minify can be rolled
 * back manually; a file the minifier cannot shrink is left untouched entirely (see minifyFiles()).
 */
final class MinifyService
{
    /** Maximum number of files that may be processed in a single batch. Mirrors CleanupService. */
    public const MAX_BATCH_SIZE = 500;

    private const EXTENSIONS = ['css', 'js'];

    /** Prefix of the error reason for a file left untouched because it looks syntactically broken. */
    public const BROKEN_PREFIX = 'not minified, the file looks broken: ';

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly EntitlementPolicy $policy,
        private readonly FileSystemScanner $scanner,
        private readonly MinifyBackupStore $backups,
        private readonly MinifyLogger $logger,
        private readonly MinifiedFileRegistry $registry,
        private readonly string $projectDir,
        private readonly string $uploadPath,
    ) {
    }

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Every .css/.js file under the upload directory, sorted the same way the scanner yields them.
     *
     * @return list<MinifiableFile>
     */
    public function listFiles(): array
    {
        $files = [];

        foreach ($this->scanner->scan() as $item) {
            $extension = $this->extensionOf($item->relativePath);

            if (null === $extension) {
                continue;
            }

            // "Already minified" is two independent signals: a filename hint (vendor files named
            // *.min.css/*.min.js) and this tool's own record of having minified — or confirmed
            // minimal — this exact path at this exact size. Filename alone can't reflect a file we
            // just minified in place, since minifying never renames it.
            $looksMinified = str_contains(strtolower(basename($item->relativePath)), '.min.')
                || $this->registry->isKnownMinified($item->relativePath, $item->size);

            $files[] = new MinifiableFile(
                $item->relativePath,
                $item->absolutePath,
                $item->size,
                $item->modifiedAt,
                $extension,
                $looksMinified,
            );
        }

        return $files;
    }

    /**
     * Validate raw POST input and build a {@see MinifySelectionSummary}.
     *
     * $rawPaths is the `fi_minify_sel` POST array: a plain list of relative paths.
     *
     * @param list<string> $rawPaths
     * @return array{summary: MinifySelectionSummary, invalidPaths: list<string>}
     */
    public function buildSelection(array $rawPaths): array
    {
        $uploadBase = realpath($this->projectDir . \DIRECTORY_SEPARATOR . $this->uploadPath);

        if (false === $uploadBase) {
            return ['summary' => new MinifySelectionSummary(0, 0, []), 'invalidPaths' => []];
        }

        $files        = [];
        $invalidPaths = [];
        $processed    = 0;

        foreach ($rawPaths as $rawPath) {
            // Hard cap: reject anything beyond MAX_BATCH_SIZE silently.
            if ($processed >= self::MAX_BATCH_SIZE) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            $sanitised = $this->sanitiseRelativePath($rawPath);

            if (null === $sanitised) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            $extension = $this->extensionOf($sanitised);

            if (null === $extension) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            // Also finds a Latin-1 named file that the scanner reported under its UTF-8 name.
            $realPath = LegacyPathEncoding::realpath($this->projectDir, $sanitised);

            if (false === $realPath) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            // Containment check: resolved path must be strictly inside the upload directory.
            if (!str_starts_with($realPath, $uploadBase . \DIRECTORY_SEPARATOR)) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            if (!is_file($realPath) || is_link($realPath)) {
                $invalidPaths[] = $rawPath;
                continue;
            }

            $files[] = [
                'path'         => $sanitised,
                'absolutePath' => $realPath,
                'size'         => (int) filesize($realPath),
                'extension'    => $extension,
            ];

            ++$processed;
        }

        $totalBytes = (int) array_sum(array_column($files, 'size'));

        return [
            'summary'      => new MinifySelectionSummary(\count($files), $totalBytes, $files),
            'invalidPaths' => $invalidPaths,
        ];
    }

    /**
     * Minify every file in the summary in place.
     *
     * A file the minifier cannot shrink (already minimal) is left entirely untouched: no backup,
     * no write, no DBAFS refresh — just counted as skipped. Every other file is backed up, then
     * overwritten via a temp-file-plus-rename (atomic on the same filesystem, so a mid-write
     * failure never leaves the live file half-written). One file's failure never blocks the rest
     * of the batch.
     */
    public function minifyFiles(MinifySelectionSummary $summary, string $operator): MinifyResult
    {
        // The gated operation in this package: checked here, whatever checked before.
        $this->policy->mustAllow(EntitlementPolicy::MINIFY);

        $batchId     = $this->generateBatchId();
        $minified    = 0;
        $skipped     = 0;
        $failed      = 0;
        $bytesBefore = 0;
        $bytesAfter  = 0;
        $errors      = [];

        $this->logger->logBatchStart($batchId, $operator, $summary->totalCount);

        foreach ($summary->files as $file) {
            $path      = $file['path'];
            $absPath   = $file['absolutePath'];
            $extension = $file['extension'];

            // Re-verify containment just before touching the file (defence-in-depth).
            $uploadBase = realpath($this->projectDir . \DIRECTORY_SEPARATOR . $this->uploadPath);
            $realPath   = realpath($absPath);

            if (false === $realPath || false === $uploadBase
                || !str_starts_with($realPath, $uploadBase . \DIRECTORY_SEPARATOR)
                || is_link($realPath)
                || !is_file($realPath)
            ) {
                $reason = 'pre-minify safety check failed';
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            $original = file_get_contents($realPath);

            if (false === $original) {
                $reason = 'could not read file';
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            // The minifier does not parse: a broken file would come out broken and harder to
            // repair. Leave it untouched and say why instead.
            $problem = SyntaxSanityCheck::problem($extension, $original);

            if (null !== $problem) {
                $reason = self::BROKEN_PREFIX . $problem;
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            try {
                $minifiedContent = $this->minify($extension, $original);
            } catch (\Throwable $e) {
                $reason = 'minify error: ' . $e->getMessage();
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            $sizeBefore = \strlen($original);
            $sizeAfter  = \strlen($minifiedContent);

            // Already minimal: the minifier found nothing to strip. Leave the file untouched —
            // no backup, no write, no DBAFS refresh — writing an identical-or-larger "minified"
            // copy would only churn the mtime and bloat the backup directory for no benefit.
            if ($sizeAfter >= $sizeBefore) {
                $this->logger->logSkipped($batchId, $path, 'already minimal');
                $this->registry->markMinified($path, $sizeBefore);
                ++$skipped;
                continue;
            }

            try {
                $token = $this->backups->backup($batchId, $path, $realPath);
            } catch (\Throwable $e) {
                $reason = 'could not back up original: ' . $e->getMessage();
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            if (!$this->writeAtomically($realPath, $minifiedContent)) {
                $reason = 'could not write minified content';
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            $this->refreshDbafsHash($path);
            $this->registry->markMinified($path, $sizeAfter);

            $this->logger->logMinified($batchId, $path, $sizeBefore, $sizeAfter, $token);
            ++$minified;
            $bytesBefore += $sizeBefore;
            $bytesAfter  += $sizeAfter;
        }

        $this->logger->logBatchEnd($batchId, $minified, $skipped, $failed, $bytesBefore, $bytesAfter);

        return new MinifyResult($summary->totalCount, $minified, $skipped, $failed, $bytesBefore, $bytesAfter, $batchId, $errors);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function minify(string $extension, string $content): string
    {
        // Passed as raw content, never a file path: matthiasmullie/minify accepts either, and
        // giving it content only (rather than a path) sidesteps that ambiguity entirely. It also
        // means CSS url()/@import paths are never rewritten — correct here, since the file never
        // moves, it's only overwritten in place.
        $minifier = 'css' === $extension ? new CSS() : new JS();
        $minifier->add($content);

        return $minifier->minify();
    }

    /**
     * Write via a temp file in the same directory, then an atomic rename over the original —
     * avoids leaving the live file half-written if the process is interrupted mid-write.
     */
    private function writeAtomically(string $absPath, string $content): bool
    {
        $tmpPath = $absPath . '.fi_minify_tmp';

        if (false === @file_put_contents($tmpPath, $content, \LOCK_EX)) {
            return false;
        }

        if (!@rename($tmpPath, $absPath)) {
            @unlink($tmpPath);
            return false;
        }

        return true;
    }

    /**
     * Tell Contao's DBAFS the file's content changed on disk outside its own file manager, so the
     * stored hash is recalculated. Best-effort: a stale hash does not affect the minified file on
     * disk, and Contao recomputes it on the next sync regardless.
     */
    private function refreshDbafsHash(string $relativePath): void
    {
        try {
            $this->framework->initialize();

            /** @var Dbafs $dbafs */
            $dbafs = $this->framework->getAdapter(Dbafs::class);
            $dbafs->addResource($relativePath);
        } catch (\Throwable) {
            // Non-fatal: see docblock above.
        }
    }

    /** 'css' or 'js' if the path has one of those extensions, else null. */
    private function extensionOf(string $relativePath): ?string
    {
        $extension = strtolower(pathinfo($relativePath, \PATHINFO_EXTENSION));

        return \in_array($extension, self::EXTENSIONS, true) ? $extension : null;
    }

    /**
     * Ensure the submitted relative path is safe before any filesystem operation.
     *
     * Rejects paths not starting with the configured upload path, containing ".." traversal
     * sequences, or containing null bytes. Returns the normalised relative path (forward slashes)
     * or null on rejection. Mirrors CleanupService::sanitiseRelativePath() exactly.
     */
    private function sanitiseRelativePath(string $raw): ?string
    {
        $normalised = str_replace('\\', '/', $raw);
        $prefix     = rtrim(str_replace('\\', '/', $this->uploadPath), '/') . '/';

        if (!str_starts_with($normalised, $prefix)) {
            return null;
        }

        if (str_contains($normalised, '..') || str_contains($normalised, "\0")) {
            return null;
        }

        return $normalised;
    }

    private function generateBatchId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
