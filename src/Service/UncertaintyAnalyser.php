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

use Vtinnovations\FileInspector\DeepScan\SourceFileIterator;
use Vtinnovations\FileInspector\Dto\UncertaintyReason;
use Vtinnovations\FileInspector\Scanner\UncertaintyPatternScanner;

/**
 * Analyses unreferenced files for uncertainty indicators.
 *
 * A file is classified UNCERTAIN when its name (or a partial path ending in
 * its name) appears in project source code in a context that cannot be
 * statically resolved to a confirmed DBAFS reference — typically because the
 * full path is assembled at runtime.
 *
 * Algorithm (single pass over source files):
 *
 *   1. Build two lookup indices from $candidateUuidToPath:
 *        basenameIndex  — lowercase basename → list<uuid>
 *        partialIndex   — lowercase upload-stripped path → uuid
 *
 *   2. Walk every source file yielded by SourceFileIterator.  For each file:
 *        a. Read content (skip binary files).
 *        b. Call UncertaintyPatternScanner::scan() to extract suspicious hits.
 *        c. For each hit, look the basename up in basenameIndex and the full
 *           matched string up in partialIndex.
 *        d. Append a raw hit record to a per-uuid accumulator.
 *
 *   3. Convert accumulated raw hits into UncertaintyReason DTOs:
 *        • When a basename matches MORE THAN ONE uuid, all matching uuids get
 *          reason type "ambiguous_match" regardless of the original context type.
 *        • When exactly one uuid matches, the original context type is kept.
 *        • Reasons are capped at MAX_REASONS_PER_FILE.
 *
 * Source files are scanned once regardless of the number of candidates.
 * This keeps complexity at O(total_source_size + n_candidates) rather than
 * O(n_candidates × total_source_size).
 *
 * Database content fields are not scanned here (that would require a second
 * full DBAL pass). Dynamic paths in DB content are uncommon; this is noted
 * as a future extension point.
 */
final class UncertaintyAnalyser
{
    public const MAX_REASONS_PER_FILE = 5;

    public function __construct(
        private readonly SourceFileIterator $sourceIterator,
        private readonly UncertaintyPatternScanner $patternScanner,
        private readonly string $projectDir,
        private readonly string $uploadPath,
    ) {
    }

    /**
     * Analyse the given candidate files for uncertainty indicators.
     *
     * @param array<string, string> $candidateUuidToPath  uuid => DBAFS-relative path
     *                                                    (only unreferenced files)
     * @return array<string, list<UncertaintyReason>>     uuid => reasons (only uncertain files)
     */
    public function analyse(array $candidateUuidToPath): array
    {
        if ([] === $candidateUuidToPath) {
            return [];
        }

        [$basenameIndex, $partialIndex] = $this->buildIndices($candidateUuidToPath);

        // raw accumulator: uuid => list<array{location, snippet, type}>
        /** @var array<string, list<array{location: string, snippet: string, type: string}>> $raw */
        $raw  = [];
        $base = rtrim(str_replace('\\', '/', $this->projectDir), '/') . '/';

        foreach ($this->sourceIterator->iterate() as $file) {
            $content = $this->safeRead($file->getPathname());

            if (null === $content) {
                continue;
            }

            $absolute = str_replace('\\', '/', $file->getPathname());
            $relPath  = str_starts_with($absolute, $base)
                ? substr($absolute, \strlen($base))
                : $absolute;

            foreach ($this->patternScanner->scan($content) as $hit) {
                $location = $relPath . ':' . $hit['line'];

                // Basename lookup (matches all files with this name).
                $matchedUuids = $basenameIndex[$hit['basename']] ?? [];

                // Partial-path lookup (more specific — only one file can match).
                $partialUuid = $partialIndex[strtolower($hit['matched'])] ?? null;
                if (null !== $partialUuid && !in_array($partialUuid, $matchedUuids, true)) {
                    // Partial path points to a uuid not already captured by basename.
                    $matchedUuids[] = $partialUuid;
                }

                foreach ($matchedUuids as $uuid) {
                    if (!isset($raw[$uuid])) {
                        $raw[$uuid] = [];
                    }

                    if (\count($raw[$uuid]) < self::MAX_REASONS_PER_FILE) {
                        $raw[$uuid][] = [
                            'location' => $location,
                            'snippet'  => $hit['snippet'],
                            'type'     => $hit['type'],
                        ];
                    }
                }
            }

            unset($content);
        }

        return $this->buildReasons($raw, $basenameIndex, $candidateUuidToPath);
    }

    // -------------------------------------------------------------------------
    // Index construction
    // -------------------------------------------------------------------------

    /**
     * @param array<string, string> $candidateUuidToPath
     * @return array{array<string, list<string>>, array<string, string>}
     *         [basenameIndex (basename => uuids), partialIndex (partial-path => uuid)]
     */
    private function buildIndices(array $candidateUuidToPath): array
    {
        $upload       = rtrim($this->uploadPath, '/') . '/';
        $basenameIndex = []; // lowercase basename => list<uuid>
        $partialIndex  = []; // lowercase upload-stripped path => uuid

        foreach ($candidateUuidToPath as $uuid => $path) {
            $basename = strtolower(basename($path));
            $basenameIndex[$basename][] = $uuid;

            // Build the path relative to the upload directory (e.g. "images/logo.svg").
            if (str_starts_with($path, $upload)) {
                $relative = strtolower(substr($path, \strlen($upload)));
                $partialIndex[$relative] = $uuid;
            }
        }

        return [$basenameIndex, $partialIndex];
    }

    // -------------------------------------------------------------------------
    // Reason assembly
    // -------------------------------------------------------------------------

    /**
     * Convert the raw hit accumulator into typed UncertaintyReason DTOs.
     *
     * @param array<string, list<array{location: string, snippet: string, type: string}>> $raw
     * @param array<string, list<string>> $basenameIndex
     * @param array<string, string> $candidateUuidToPath
     * @return array<string, list<UncertaintyReason>>
     */
    private function buildReasons(array $raw, array $basenameIndex, array $candidateUuidToPath): array
    {
        $result = [];

        foreach ($raw as $uuid => $hits) {
            if ([] === $hits) {
                continue;
            }

            $path          = $candidateUuidToPath[$uuid] ?? '';
            $basename      = strtolower(basename($path));
            $candidateCount = \count($basenameIndex[$basename] ?? []);
            $isAmbiguous   = $candidateCount > 1;
            $reasons       = [];

            foreach ($hits as $hit) {
                $finalType = $isAmbiguous ? 'ambiguous_match' : $hit['type'];

                $reasons[] = new UncertaintyReason(
                    $finalType,
                    $hit['location'],
                    $hit['snippet'],
                    $this->buildExplanation($finalType, basename($path), $candidateCount),
                    $candidateCount,
                );
            }

            $result[$uuid] = $reasons;
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function buildExplanation(string $reasonType, string $filename, int $candidateCount): string
    {
        return match ($reasonType) {
            'ambiguous_match' => sprintf(
                'The filename "%s" appears in source code, but %d files with this name exist under the upload '
                . 'directory. It is unclear which one is intended; all candidates are marked UNCERTAIN.',
                $filename,
                $candidateCount,
            ),
            'dynamic_construction' => sprintf(
                'The filename "%s" appears in source code adjacent to a string-concatenation or '
                . 'interpolation operator, suggesting the full path is assembled at runtime. '
                . 'Static analysis cannot confirm whether this file is actually used.',
                $filename,
            ),
            'partial_path' => sprintf(
                'A partial path ending in "%s" appears in source code without the upload-directory prefix. '
                . 'This may be a reference to this file; review the source location before deleting.',
                $filename,
            ),
            'bare_filename' => sprintf(
                'The filename "%s" appears as a standalone string literal in source code. '
                . 'It may be assigned to a variable and used to build a full path at runtime.',
                $filename,
            ),
            default => sprintf('The filename "%s" was found in source code in an uncertain context.', $filename),
        };
    }

    private function safeRead(string $path): ?string
    {
        $content = @file_get_contents($path);

        if (false === $content || '' === $content) {
            return null;
        }

        if (str_contains(substr($content, 0, 8192), "\0")) {
            return null;
        }

        return $content;
    }
}
