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

use Doctrine\DBAL\Connection;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Dto\ScanMetadata;
use Vtinnovations\FileInspector\Dto\ScanRecord;
use Vtinnovations\FileInspector\Dto\ScanReport;
use Vtinnovations\FileInspector\Dto\ScanResult;
use Vtinnovations\FileInspector\Dto\UncertaintyReason;
use Vtinnovations\FileInspector\Enum\FileStatus;
use Vtinnovations\FileInspector\Enum\ScanMode;

/**
 * Persists and retrieves scan history.
 *
 * Storage strategy:
 *   • tl_fi_scan — lightweight summary row (counts, mode, operator, timestamp,
 *                   skip stats, and a metadata_json snapshot of the scan config)
 *   • var/fi_scans/{id}.json — full ScanReport including all ScanResult objects
 *
 * The split avoids a large per-file result table while still allowing efficient
 * history listing (DB query) and full-report retrieval (file read).
 *
 * ScanMetadata is stored in the metadata_json DB column so the detail page can
 * display the scan configuration without loading the potentially-large results
 * JSON file.
 */
final class ScanRepository
{
    private const RESULTS_DIR = 'var/fi_scans';

    public function __construct(
        private readonly Connection $connection,
        private readonly string $projectDir,
    ) {
    }

    /**
     * Persist a completed scan report. Returns the new scan ID.
     *
     * @param ?ScanMetadata $metadata Snapshot of the scan configuration; stored in metadata_json.
     */
    public function save(ScanReport $report, string $operator = 'system', ?ScanMetadata $metadata = null): int
    {
        $metadataJson = null !== $metadata
            ? json_encode($metadata->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES)
            : null;

        $this->connection->insert('tl_fi_scan', [
            'tstamp'               => time(),
            'mode'                 => $report->scanMode->value,
            'status'               => 'complete',
            'operator'             => $operator,
            'duration_ms'          => (int) round($report->durationSeconds * 1000),
            'total_files'          => $report->totalFiles,
            'referenced_count'     => $report->referencedCount,
            'uncertain_count'      => $report->uncertainCount,
            'unreferenced_count'   => $report->unreferencedCount,
            'unreferenced_bytes'   => $report->unreferencedBytes,
            'skipped_source_files' => $report->skippedSourceFiles,
            'skipped_source_bytes' => $report->skippedSourceBytes,
            'metadata_json'        => $metadataJson,
        ]);

        $id = (int) $this->connection->lastInsertId();
        $this->writeResultsFile($id, $report);

        return $id;
    }

    /**
     * Load a single scan summary row. Returns null when the ID does not exist.
     */
    public function loadRecord(int $id): ?ScanRecord
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM tl_fi_scan WHERE id = ?',
            [$id],
            [\Doctrine\DBAL\ParameterType::INTEGER],
        );

        return false !== $row ? $this->rowToRecord($row) : null;
    }

    /**
     * Load the stored scan configuration snapshot for a historic scan.
     * Returns null when the record does not exist or has no metadata_json.
     */
    public function loadMetadata(int $id): ?ScanMetadata
    {
        $json = $this->connection->fetchOne(
            'SELECT metadata_json FROM tl_fi_scan WHERE id = ?',
            [$id],
            [\Doctrine\DBAL\ParameterType::INTEGER],
        );

        if (false === $json || null === $json || '' === (string) $json) {
            return null;
        }

        try {
            $data = json_decode((string) $json, true, 512, \JSON_THROW_ON_ERROR);

            return \is_array($data) ? ScanMetadata::fromArray($data) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Delete a single scan: its summary row and its JSON results file.
     * Safe to call for a non-existent id (no-op).
     */
    public function delete(int $id): void
    {
        $this->connection->delete('tl_fi_scan', ['id' => $id], [\Doctrine\DBAL\ParameterType::INTEGER]);

        $path = $this->resultsPath($id);

        if (file_exists($path)) {
            @unlink($path);
        }
    }

    /**
     * Return the total number of stored scans.
     */
    public function countAll(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_fi_scan');
    }

    /**
     * Return the ID of the most recent scan, or null when no scans exist.
     */
    public function latestId(): ?int
    {
        $id = $this->connection->fetchOne('SELECT id FROM tl_fi_scan ORDER BY id DESC LIMIT 1');

        return (false === $id || null === $id) ? null : (int) $id;
    }

    /**
     * List the most recent scans (summary rows only, no full results).
     *
     * @return list<ScanRecord>
     */
    public function listRecent(int $limit = 20): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, mode, tstamp, duration_ms, total_files, referenced_count, uncertain_count,
                    unreferenced_count, unreferenced_bytes, operator, status,
                    skipped_source_files, skipped_source_bytes
             FROM tl_fi_scan ORDER BY id DESC LIMIT ?',
            [$limit],
            [\Doctrine\DBAL\ParameterType::INTEGER],
        );

        return array_map($this->rowToRecord(...), $rows);
    }

    /**
     * Load the full ScanReport for a historic scan.
     * Returns null if the JSON results file is missing or unreadable.
     */
    public function loadReport(int $id): ?ScanReport
    {
        $path = $this->resultsPath($id);

        if (!file_exists($path)) {
            return null;
        }

        $raw = @file_get_contents($path);

        if (false === $raw) {
            return null;
        }

        try {
            $data = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return $this->decodeReport($data);
    }

    /**
     * Load a single file's ScanResult from a historic scan without decoding
     * every other file's evidence into DTOs. Used by the Evidence Viewer and
     * File Usage Explorer's single-file view, which only ever need one file's
     * data, so there's no reason to materialise the whole report to serve them.
     *
     * Returns null when the scan, its results file, or the file itself cannot
     * be found.
     */
    public function loadResultForFile(int $id, string $filePath): ?ScanResult
    {
        $path = $this->resultsPath($id);

        if (!file_exists($path)) {
            return null;
        }

        $raw = @file_get_contents($path);

        if (false === $raw) {
            return null;
        }

        try {
            $data = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        foreach ($data['results'] ?? [] as $resultData) {
            if (\is_array($resultData) && ($resultData['path'] ?? null) === $filePath) {
                return $this->decodeResult($resultData);
            }
        }

        return null;
    }

    // ── Serialisation ─────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function encodeReport(ScanReport $report): array
    {
        return [
            'scanMode'           => $report->scanMode->value,
            'totalFiles'         => $report->totalFiles,
            'referencedCount'    => $report->referencedCount,
            'uncertainCount'     => $report->uncertainCount,
            'unreferencedCount'  => $report->unreferencedCount,
            'unreferencedBytes'  => $report->unreferencedBytes,
            'skippedSourceFiles' => $report->skippedSourceFiles,
            'skippedSourceBytes' => $report->skippedSourceBytes,
            'scannedAt'          => $report->scannedAt->format(\DateTimeInterface::ATOM),
            'durationSeconds'    => $report->durationSeconds,
            'results'            => array_map($this->encodeResult(...), $report->results),
        ];
    }

    /** @return array<string, mixed> */
    private function encodeResult(ScanResult $r): array
    {
        return [
            'path'               => $r->path,
            'size'               => $r->size,
            'modifiedAt'         => $r->modifiedAt->format(\DateTimeInterface::ATOM),
            'status'             => $r->status->value,
            'uuid'               => $r->uuid,
            'totalEvidenceCount' => $r->totalEvidenceCount,
            'evidence'           => array_map(
                static fn (ReferenceEvidence $e): array => [
                    'table'        => $e->table,
                    'column'       => $e->column,
                    'recordId'     => $e->recordId,
                    'matchedValue' => $e->matchedValue,
                    'matchType'    => $e->matchType,
                ],
                $r->evidence,
            ),
            'uncertaintyReasons' => array_map(
                static fn (UncertaintyReason $u): array => [
                    'reasonType'     => $u->reasonType,
                    'location'       => $u->location,
                    'snippet'        => $u->snippet,
                    'explanation'    => $u->explanation,
                    'candidateCount' => $u->candidateCount,
                ],
                $r->uncertaintyReasons,
            ),
        ];
    }

    /** @param array<string, mixed> $data */
    private function decodeReport(array $data): ScanReport
    {
        $results = array_map($this->decodeResult(...), $data['results'] ?? []);

        return new ScanReport(
            $results,
            (int) ($data['totalFiles'] ?? 0),
            (int) ($data['referencedCount'] ?? 0),
            (int) ($data['uncertainCount'] ?? 0),
            (int) ($data['unreferencedCount'] ?? 0),
            new \DateTimeImmutable($data['scannedAt'] ?? 'now'),
            (float) ($data['durationSeconds'] ?? 0.0),
            ScanMode::tryFrom((string) ($data['scanMode'] ?? '')) ?? ScanMode::Normal,
            (int) ($data['unreferencedBytes'] ?? 0),
            (int) ($data['skippedSourceFiles'] ?? 0),
            (int) ($data['skippedSourceBytes'] ?? 0),
        );
    }

    /** @param array<string, mixed> $data */
    private function decodeResult(array $data): ScanResult
    {
        $evidence = array_map(
            static fn (array $e): ReferenceEvidence => new ReferenceEvidence(
                (string) ($e['table'] ?? ''),
                (string) ($e['column'] ?? ''),
                $e['recordId'] ?? '?',
                (string) ($e['matchedValue'] ?? ''),
                (string) ($e['matchType'] ?? ''),
            ),
            $data['evidence'] ?? [],
        );

        $reasons = array_map(
            static fn (array $u): UncertaintyReason => new UncertaintyReason(
                (string) ($u['reasonType'] ?? ''),
                (string) ($u['location'] ?? ''),
                (string) ($u['snippet'] ?? ''),
                (string) ($u['explanation'] ?? ''),
                (int) ($u['candidateCount'] ?? 1),
            ),
            $data['uncertaintyReasons'] ?? [],
        );

        return new ScanResult(
            (string) ($data['path'] ?? ''),
            (int) ($data['size'] ?? 0),
            new \DateTimeImmutable($data['modifiedAt'] ?? 'now'),
            FileStatus::tryFrom((string) ($data['status'] ?? '')) ?? FileStatus::NoReferencesFound,
            isset($data['uuid']) && \is_string($data['uuid']) ? $data['uuid'] : null,
            $evidence,
            $reasons,
            (int) ($data['totalEvidenceCount'] ?? \count($evidence)),
        );
    }

    // ── Row mapping ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $row */
    private function rowToRecord(array $row): ScanRecord
    {
        return new ScanRecord(
            (int) $row['id'],
            ScanMode::tryFrom((string) ($row['mode'] ?? '')) ?? ScanMode::Normal,
            (new \DateTimeImmutable())->setTimestamp((int) ($row['tstamp'] ?? 0)),
            (int) ($row['duration_ms'] ?? 0),
            (int) ($row['total_files'] ?? 0),
            (int) ($row['referenced_count'] ?? 0),
            (int) ($row['uncertain_count'] ?? 0),
            (int) ($row['unreferenced_count'] ?? 0),
            (int) ($row['unreferenced_bytes'] ?? 0),
            (string) ($row['operator'] ?? ''),
            (string) ($row['status'] ?? 'complete'),
            (int) ($row['skipped_source_files'] ?? 0),
            (int) ($row['skipped_source_bytes'] ?? 0),
        );
    }

    // ── File I/O ──────────────────────────────────────────────────────────────

    private function writeResultsFile(int $id, ScanReport $report): void
    {
        $dir = $this->projectDir . '/' . self::RESULTS_DIR;

        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $json = json_encode($this->encodeReport($report), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
        @file_put_contents($this->resultsPath($id), $json);
    }

    private function resultsPath(int $id): string
    {
        return $this->projectDir . '/' . self::RESULTS_DIR . '/' . $id . '.json';
    }
}
