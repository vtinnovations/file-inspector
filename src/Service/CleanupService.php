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
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Vtinnovations\FileInspector\Dto\CleanupResult;
use Vtinnovations\FileInspector\Dto\SelectionSummary;
use Vtinnovations\FileInspector\Scanner\LegacyPathEncoding;

/**
 * Orchestrates all file-cleanup operations: selection validation, ZIP-export creation, and deletion.
 *
 * Security guarantees applied to every operation:
 *
 *   Path containment — every submitted path is normalised with realpath() and verified to lie inside
 *   the configured upload directory. Paths containing traversal sequences (..) or null bytes are
 *   rejected before realpath() is even called.
 *
 *   Symlink rejection — is_link() is checked on the resolved path; symlinks are never deleted.
 *
 *   Type check — only regular files (is_file()) are accepted; directories are silently excluded.
 *
 *   Batch cap — {@see MAX_BATCH_SIZE} limits the number of files that can be processed in a single
 *   operation, preventing accidental mass deletion via a crafted form submission.
 *
 * The deletion pipeline is:
 *   1. Log batch_start (before any disk mutation).
 *   2. For each file: log deleted/failed, unlink(), purge row from tl_files.
 *   3. Log batch_end.
 *
 * DBAFS cleanup (tl_files) is best-effort: if the DELETE query fails the file is already gone from
 * disk and we do not want to surface a fatal error. The failure is logged as a note on the entry.
 */
final class CleanupService
{
    /** Maximum number of files that may be processed in a single batch. */
    public const MAX_BATCH_SIZE = 500;

    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly DeletionLogger $logger,
        private readonly EntitlementPolicy $policy,
        private readonly DbafsGateway $dbafs,
        private readonly BinStore $bin,
        private readonly string $projectDir,
        private readonly string $uploadPath,
        private readonly ?LoggerInterface $systemLogger = null,
    ) {
    }

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Validate raw POST input and build a {@see SelectionSummary}.
     *
     * $rawSelection is the `fi_sel` POST array: keys are relative paths (e.g. "files/img/x.jpg"),
     * values are FileStatus value strings ("NO_REFERENCES_FOUND", "UNCERTAIN", "REFERENCED").
     *
     * Returns an associative array with two keys:
     *   'summary'      — SelectionSummary of valid, resolvable files (may be empty)
     *   'invalidPaths' — list of paths that failed validation (for diagnostic display)
     *
     * @param array<string, string> $rawSelection
     * @param int|null              $maxItems      Maximum files to accept; null = unlimited.
     *                                             Defaults to MAX_BATCH_SIZE for the synchronous path;
     *                                             the async delete runner passes null.
     * @return array{summary: SelectionSummary, invalidPaths: list<string>}
     */
    public function buildSummary(array $rawSelection, ?int $maxItems = self::MAX_BATCH_SIZE): array
    {
        $uploadBase = realpath($this->projectDir . \DIRECTORY_SEPARATOR . $this->uploadPath);

        if (false === $uploadBase) {
            return ['summary' => new SelectionSummary(0, 0, 0, []), 'invalidPaths' => []];
        }

        $files         = [];
        $invalidPaths  = [];
        $uncertainCount = 0;
        $processed     = 0;

        foreach ($rawSelection as $rawPath => $rawStatus) {
            // Hard cap: reject anything beyond the batch limit silently.
            if (null !== $maxItems && $processed >= $maxItems) {
                $invalidPaths[] = (string) $rawPath;
                continue;
            }

            $sanitised = $this->sanitiseRelativePath((string) $rawPath);

            if (null === $sanitised) {
                $invalidPaths[] = (string) $rawPath;
                continue;
            }

            // Also finds a Latin-1 named file that the scanner reported under its UTF-8 name.
            $realPath = LegacyPathEncoding::realpath($this->projectDir, $sanitised);

            if (false === $realPath) {
                $invalidPaths[] = (string) $rawPath;
                continue;
            }

            // Containment check: resolved path must be strictly inside the upload directory.
            if (!str_starts_with($realPath, $uploadBase . \DIRECTORY_SEPARATOR)) {
                $invalidPaths[] = (string) $rawPath;
                continue;
            }

            if (!is_file($realPath) || is_link($realPath)) {
                $invalidPaths[] = (string) $rawPath;
                continue;
            }

            $status = $this->normaliseStatus((string) $rawStatus);

            if ('UNCERTAIN' === $status) {
                ++$uncertainCount;
            }

            $files[] = [
                'path'         => $sanitised,
                'absolutePath' => $realPath,
                'size'         => (int) filesize($realPath),
                'status'       => $status,
            ];

            ++$processed;
        }

        $totalBytes = (int) array_sum(array_column($files, 'size'));

        return [
            'summary'      => new SelectionSummary(\count($files), $totalBytes, $uncertainCount, $files),
            'invalidPaths' => $invalidPaths,
        ];
    }

    /**
     * Create a ZIP archive containing all files in the summary and return the path to the
     * temporary archive file.
     *
     * Files are stored inside the ZIP using their relative upload-directory path, preserving the
     * original directory hierarchy. The caller is responsible for deleting the returned file.
     *
     * @throws \RuntimeException if the zip extension is missing or the archive cannot be created.
     */
    public function createZip(SelectionSummary $summary): string
    {
        // Exporting a selection is part of the paid cleanup workflow, and this is its boundary.
        $this->policy->mustAllow(EntitlementPolicy::CLEANUP);

        if (!\extension_loaded('zip')) {
            throw new \RuntimeException('The PHP zip extension is required to create exports.');
        }

        $zipPath = sys_get_temp_dir()
            . \DIRECTORY_SEPARATOR
            . 'fi_export_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.zip';

        $zip    = new \ZipArchive();
        $result = $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        if (true !== $result) {
            throw new \RuntimeException(sprintf('Cannot create ZIP archive (ZipArchive error code %d).', $result));
        }

        foreach ($summary->files as $file) {
            // Use the relative path as the in-archive name so the directory structure is preserved.
            $localName = str_replace('\\', '/', $file['path']);
            $zip->addFile($file['absolutePath'], $localName);
        }

        if (!$zip->close()) {
            @unlink($zipPath);
            throw new \RuntimeException('Failed to finalise the ZIP archive.');
        }

        $this->systemLogger?->info(sprintf(
            'File Inspector: export archive created with %s file(s), %s bytes.',
            number_format($summary->totalCount),
            number_format($summary->totalBytes),
        ));

        return $zipPath;
    }

    /**
     * Delete every file in the summary by moving it into the recycle bin and purging its
     * row from tl_files.
     *
     * Rather than unlinking, each file's bytes are moved into var/fi_bin/ together with a
     * snapshot of its DBAFS row, so it can later be restored verbatim (see {@see BinStore}).
     * All deletions are logged. A file that is already absent from disk is counted as deleted
     * (idempotent) but cannot be binned — there are no bytes to recover. Failures are collected
     * and returned; the batch continues on failure so one unwritable file does not block the rest.
     */
    public function deleteFiles(SelectionSummary $summary, string $operator): CleanupResult
    {
        // The gated operation in this package: checked here, whatever checked before.
        $this->policy->mustAllow(EntitlementPolicy::CLEANUP);

        $batchId = $this->generateBatchId();

        $this->logger->logBatchStart($batchId, $operator, $summary->totalCount, $summary->totalBytes);

        $result = $this->deleteFileSlice($summary->files, $batchId, $operator);

        $this->logger->logBatchEnd($batchId, $result->deletedCount, $result->failedCount, $result->totalBytesFreed);

        $this->systemLogger?->info(sprintf(
            'File Inspector: cleanup batch %s — %s file(s) deleted, %s failed, %s bytes freed (operator: %s).',
            $batchId,
            number_format($result->deletedCount),
            number_format($result->failedCount),
            number_format($result->totalBytesFreed),
            '' !== $operator ? $operator : 'system',
        ));

        return $result;
    }

    /**
     * Delete a slice of already-validated files.
     *
     * This is the inner loop extracted from {@see deleteFiles()} so that the async
     * delete runner can call it per tick without re-logging batch boundaries.
     *
     * @param list<array{path: string, absolutePath: string, size: int, status: string}> $files
     */
    public function deleteFileSlice(array $files, string $batchId, string $operator): CleanupResult
    {
        $this->policy->mustAllow(EntitlementPolicy::CLEANUP);

        $deleted    = 0;
        $failed     = 0;
        $bytesFreed = 0;
        $errors     = [];

        foreach ($files as $file) {
            $path    = $file['path'];
            $absPath = $file['absolutePath'];
            $size    = $file['size'];

            // File already gone (e.g. deleted by another process between confirm and execute).
            // Nothing to move into the bin; just clear the stale DBAFS row.
            if (!file_exists($absPath)) {
                $uuid = $this->lookupUuid($path);
                $this->logger->logDeleted($batchId, $path, $size, $uuid, 'already_absent');
                $this->dbafs->purge($path);
                ++$deleted;
                $bytesFreed += $size;
                continue;
            }

            // Re-verify containment just before touching the file (defence-in-depth).
            $uploadBase = realpath($this->projectDir . \DIRECTORY_SEPARATOR . $this->uploadPath);
            $realPath   = realpath($absPath);

            if (false === $realPath || false === $uploadBase
                || !str_starts_with($realPath, $uploadBase . \DIRECTORY_SEPARATOR)
                || is_link($realPath)
                || !is_file($realPath)
            ) {
                $reason = 'pre-delete safety check failed';
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            // Capture the full DBAFS row before deletion so the bin can restore it faithfully.
            $snapshot = $this->dbafs->snapshot($path);
            $uuid     = $this->lookupUuid($path);

            try {
                // Moves the bytes off the original path and into the bin (replaces unlink()).
                $binId = $this->bin->enqueue(
                    $snapshot ?? [],
                    $realPath,
                    $path,
                    $size,
                    $batchId,
                    $operator,
                    0,
                    (string) $file['status'],
                );
            } catch (\Throwable $e) {
                $reason = 'could not move file to recycle bin: ' . $e->getMessage();
                $this->logger->logFailed($batchId, $path, $reason);
                $errors[$path] = $reason;
                ++$failed;
                continue;
            }

            $this->logger->logDeleted($batchId, $path, $size, $uuid, 'bin#' . $binId);
            $this->dbafs->purge($path);
            ++$deleted;
            $bytesFreed += $size;
        }

        return new CleanupResult($deleted, $failed, $bytesFreed, $errors);
    }

    /** Generate a unique batch ID for the deletion audit log. */
    public function generateBatchId(): string
    {
        return bin2hex(random_bytes(8));
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Ensure the submitted relative path is safe before any filesystem operation.
     *
     * Rejects:
     *   - paths not starting with the configured upload path
     *   - paths containing ".." traversal sequences
     *   - paths containing null bytes
     *
     * Returns the normalised relative path (forward slashes) or null on rejection.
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

    private function normaliseStatus(string $raw): string
    {
        return match ($raw) {
            'UNCERTAIN'          => 'UNCERTAIN',
            'NO_REFERENCES_FOUND' => 'NO_REFERENCES_FOUND',
            default              => 'REFERENCED',
        };
    }

    private function lookupUuid(string $relativePath): ?string
    {
        $this->framework->initialize();

        /** @var StringUtil $stringUtil */
        $stringUtil = $this->framework->getAdapter(StringUtil::class);

        $row = $this->connection->fetchAssociative(
            "SELECT uuid FROM tl_files WHERE path = ? AND type = 'file' LIMIT 1",
            [$relativePath],
        );

        if (false === $row || null === $row['uuid']) {
            return null;
        }

        try {
            return strtolower($stringUtil->binToUuid($row['uuid']));
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return DeletionLogger */
    public function getDeletionLogger(): DeletionLogger
    {
        return $this->logger;
    }
}
