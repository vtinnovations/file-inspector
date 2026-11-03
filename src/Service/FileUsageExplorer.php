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

use Doctrine\DBAL\Connection;
use Symfony\Component\Routing\RouterInterface;
use Vtinnovations\FileInspector\Dto\DbUsageReference;
use Vtinnovations\FileInspector\Dto\FileUsageReport;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Dto\ScanReport;
use Vtinnovations\FileInspector\Dto\ScanResult;
use Vtinnovations\FileInspector\Dto\SourceUsageReference;
use Vtinnovations\FileInspector\Dto\TemplateUsageReference;
use Vtinnovations\FileInspector\Enum\FileStatus;
use Vtinnovations\FileInspector\Repository\ScanRepository;

/**
 * Builds the File Usage Explorer view entirely from already-stored scan results
 * and their evidence. It performs NO scanning, hashing, or filesystem walking —
 * the only filesystem touch is a single is_file()/filesize() check on the one
 * file being inspected, and only to tell the operator whether it still exists.
 *
 * Database titles, the content hierarchy, and Contao backend edit links are
 * resolved lazily and cached per request so opening a report stays cheap even
 * on large scans.
 */
final class FileUsageExplorer
{
    /**
     * Tables that can be edited from the Contao backend, mapped to the backend
     * module ("do") that hosts them. `child` tables are nested DataContainers
     * and require an explicit &table= parameter; root tables do not.
     *
     * @var array<string, array{do: string, child: bool}>
     */
    private const EDIT_ROUTES = [
        'tl_page'            => ['do' => 'page',     'child' => false],
        'tl_article'         => ['do' => 'article',  'child' => false],
        'tl_content'         => ['do' => 'article',  'child' => true],
        'tl_news'            => ['do' => 'news',      'child' => true],
        'tl_news_archive'    => ['do' => 'news',      'child' => false],
        'tl_calendar_events' => ['do' => 'calendar',  'child' => true],
        'tl_calendar'        => ['do' => 'calendar',  'child' => false],
        'tl_faq'             => ['do' => 'faq',        'child' => true],
        'tl_faq_category'    => ['do' => 'faq',        'child' => false],
        'tl_form_field'      => ['do' => 'form',       'child' => true],
        'tl_form'            => ['do' => 'form',       'child' => false],
        'tl_module'          => ['do' => 'themes',     'child' => true],
        'tl_layout'          => ['do' => 'themes',     'child' => true],
    ];

    /** Hierarchy node type labels (independent of the Evidence Viewer table map). */
    private const HIERARCHY_LABELS = [
        'tl_page'            => 'Page',
        'tl_article'         => 'Article',
        'tl_content'         => 'Content Element',
        'tl_news'            => 'News',
        'tl_news_archive'    => 'News Archive',
        'tl_calendar_events' => 'Event',
        'tl_calendar'        => 'Calendar',
        'tl_form'            => 'Form',
        'tl_form_field'      => 'Form Field',
        'tl_module'          => 'Module',
        'tl_faq'             => 'FAQ',
        'tl_faq_category'    => 'FAQ Category',
        'tl_layout'          => 'Page Layout',
        'tl_theme'           => 'Theme',
    ];

    /** Title-bearing columns tried (in order) when resolving a record's label. */
    private const TITLE_COLUMNS = ['title', 'headline', 'name', 'subject', 'question', 'label', 'pageTitle', 'alias'];

    /** Display order for source-language groups; unlisted groups follow, alpha-sorted. */
    private const SOURCE_GROUP_ORDER = ['Twig', 'HTML', 'CSS', 'SCSS', 'LESS', 'JavaScript', 'TypeScript', 'PHP', 'YAML', 'XML', 'JSON', 'Other'];

    /** @var array<string, array<string, bool>> table => {lowercased column => true} */
    private array $columnCache = [];

    public function __construct(
        private readonly ScanRepository $scanRepository,
        private readonly Connection $connection,
        private readonly RouterInterface $router,
        private readonly string $projectDir,
    ) {
    }

    /**
     * The most recent scan id, or null when no scans exist yet. Cheap DB-only
     * lookup, used by callers that only need a scan id (not its full report).
     */
    public function latestScanId(): ?int
    {
        try {
            return $this->scanRepository->latestId();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Resolve the scan report to explore: the explicitly requested scan id, or
     * the most recent scan when none is given.
     *
     * @return array{0: int, 1: ScanReport}|null [scanId, report] or null when no usable scan exists
     */
    public function resolveReport(?int $scanId): ?array
    {
        try {
            $id = $scanId ?? $this->scanRepository->latestId();

            if (null === $id) {
                return null;
            }

            $report = $this->scanRepository->loadReport($id);
        } catch (\Throwable) {
            return null;
        }

        return null !== $report ? [$id, $report] : null;
    }

    /**
     * Search the files in a stored report by name or path (case-insensitive
     * substring). An empty query lists every file. Results are ordered by usage
     * count (most-used first), then path.
     *
     * @return array{files: list<array{path: string, name: string, size: int, usageCount: int, referenced: bool, status: string}>, truncated: bool}
     */
    public function searchFiles(ScanReport $report, string $query, int $limit): array
    {
        $needle  = mb_strtolower(trim($query));
        $matches = [];

        foreach ($report->results as $result) {
            if ('' !== $needle && !str_contains(mb_strtolower($result->path), $needle)) {
                continue;
            }

            $matches[] = [
                'path'       => $result->path,
                'name'       => basename($result->path),
                'size'       => $result->size,
                'usageCount' => $result->totalEvidenceCount,
                'referenced' => FileStatus::Referenced === $result->status,
                'status'     => $result->status->value,
            ];
        }

        usort($matches, static function (array $a, array $b): int {
            return $b['usageCount'] <=> $a['usageCount'] ?: strcasecmp($a['path'], $b['path']);
        });

        $truncated = \count($matches) > $limit;

        return [
            'files'     => \array_slice($matches, 0, $limit),
            'truncated' => $truncated,
        ];
    }

    /**
     * Build the full usage report for one file directly from the scan repository,
     * without decoding the rest of that scan's results. This is the path used
     * when an operator opens a specific file's usage report — searching still
     * needs the full report, but a single-file lookup does not.
     */
    public function buildReportForFile(int $scanId, string $path): ?FileUsageReport
    {
        $result = $this->scanRepository->loadResultForFile($scanId, $path);

        return null !== $result ? $this->buildReportFromResult($result) : null;
    }

    private function buildReportFromResult(ScanResult $result): FileUsageReport
    {
        $dbRefs       = [];
        $templateRefs = [];
        $sourceGroups = [];
        $dbSeen       = [];
        $fileSeen     = [];

        foreach ($result->evidence as $evidence) {
            if (str_starts_with($evidence->table, 'tl_')) {
                $this->collectDbReference($evidence, $dbRefs, $dbSeen);
                continue;
            }

            $this->collectFileReference($evidence, $templateRefs, $sourceGroups, $fileSeen);
        }

        $sourceGroups = $this->orderSourceGroups($sourceGroups);

        $absolute = $this->projectDir . '/' . ltrim($result->path, '/');

        return new FileUsageReport(
            path: $result->path,
            name: basename($result->path),
            size: $result->size,
            modifiedAt: $result->modifiedAt,
            exists: is_file($absolute),
            usageCount: $result->totalEvidenceCount,
            capped: $result->totalEvidenceCount > \count($result->evidence),
            dbReferences: $dbRefs,
            templateReferences: $templateRefs,
            sourceGroups: $sourceGroups,
        );
    }

    // ── Reference collection ──────────────────────────────────────────────────

    /**
     * @param list<DbUsageReference> $dbRefs
     * @param array<string, bool>    $seen
     */
    private function collectDbReference(ReferenceEvidence $e, array &$dbRefs, array &$seen): void
    {
        $recordId = ctype_digit((string) $e->recordId) ? (int) $e->recordId : 0;
        $key      = $e->table . ':' . $recordId . ':' . $e->column;

        if (isset($seen[$key])) {
            return;
        }

        $seen[$key] = true;

        $dbRefs[] = new DbUsageReference(
            table: $e->table,
            friendlyTable: $this->friendlyTableName($e->table),
            recordId: $recordId,
            recordTitle: $recordId > 0 ? $this->resolveRecordTitle($e->table, $recordId) : null,
            friendlyKind: $this->friendlyMatchKind($e->matchType),
            column: $e->column,
            matchedValue: $e->matchedValue,
            editUrl: $recordId > 0 ? $this->buildEditUrl($e->table, $recordId) : null,
            hierarchy: $recordId > 0 ? $this->buildHierarchy($e->table, $recordId) : [],
        );
    }

    /**
     * @param list<TemplateUsageReference>              $templateRefs
     * @param array<string, list<SourceUsageReference>> $sourceGroups
     * @param array<string, bool>                       $seen
     */
    private function collectFileReference(ReferenceEvidence $e, array &$templateRefs, array &$sourceGroups, array &$seen): void
    {
        $path = $e->table;
        $line = ctype_digit((string) $e->recordId) ? (int) $e->recordId : null;
        $key  = $path . ':' . ($line ?? '?') . ':' . $e->matchType;

        if (isset($seen[$key])) {
            return;
        }

        $seen[$key] = true;

        if ($this->isTemplate($path)) {
            $templateRefs[] = new TemplateUsageReference(
                relativePath: $path,
                fullPath: $this->projectDir . '/' . ltrim($path, '/'),
                line: $line,
                matchedValue: $e->matchedValue,
                matchType: $e->matchType,
            );

            return;
        }

        $label = $this->languageLabel($path);

        $sourceGroups[$label] ??= [];
        $sourceGroups[$label][] = new SourceUsageReference(
            relativePath: $path,
            line: $line,
            matchedValue: $e->matchedValue,
            matchType: $e->matchType,
        );
    }

    /**
     * @param array<string, list<SourceUsageReference>> $groups
     * @return array<string, list<SourceUsageReference>>
     */
    private function orderSourceGroups(array $groups): array
    {
        uksort($groups, static function (string $a, string $b): int {
            $ia = array_search($a, self::SOURCE_GROUP_ORDER, true);
            $ib = array_search($b, self::SOURCE_GROUP_ORDER, true);
            $ia = false === $ia ? \PHP_INT_MAX : $ia;
            $ib = false === $ib ? \PHP_INT_MAX : $ib;

            return $ia <=> $ib ?: strcasecmp($a, $b);
        });

        return $groups;
    }

    // ── Classification helpers ─────────────────────────────────────────────────

    private function isTemplate(string $path): bool
    {
        $lower = strtolower($path);

        return str_contains($lower, '/templates/')
            || str_starts_with($lower, 'templates/')
            || str_ends_with($lower, '.html.twig')
            || str_ends_with($lower, '.html5');
    }

    private function languageLabel(string $path): string
    {
        $ext = strtolower(pathinfo($path, \PATHINFO_EXTENSION));

        return match ($ext) {
            'php'                => 'PHP',
            'js', 'mjs', 'cjs'   => 'JavaScript',
            'ts'                 => 'TypeScript',
            'css'                => 'CSS',
            'scss', 'sass'       => 'SCSS',
            'less'               => 'LESS',
            'twig'               => 'Twig',
            'html', 'htm'        => 'HTML',
            'json'               => 'JSON',
            'yml', 'yaml'        => 'YAML',
            'xml'                => 'XML',
            default              => 'Other',
        };
    }

    // ── Backend edit URLs ───────────────────────────────────────────────────────

    private function buildEditUrl(string $table, int $id): ?string
    {
        $route = self::EDIT_ROUTES[$table] ?? null;

        if (null === $route) {
            return null;
        }

        $params = ['do' => $route['do'], 'act' => 'edit', 'id' => $id];

        if ($route['child']) {
            $params['table'] = $table;
        }

        try {
            return $this->router->generate('contao_backend', $params);
        } catch (\Throwable) {
            return null;
        }
    }

    // ── Content hierarchy ─────────────────────────────────────────────────────

    /**
     * Walk up the pid/ptable chain from a record and return a top-down breadcrumb
     * (e.g. Page → Article → Content Element). The last node is the referencing
     * record itself (isTarget = true).
     *
     * @return list<array{typeLabel: string, title: ?string, table: string, id: int, editUrl: ?string, isTarget: bool}>
     */
    private function buildHierarchy(string $table, int $id): array
    {
        $nodes = [[
            'table'    => $table,
            'id'       => $id,
            'isTarget' => true,
        ]];

        $currentTable = $table;
        $currentId    = $id;
        $seen         = [$table . ':' . $id => true];

        for ($depth = 0; $depth < 6; ++$depth) {
            $parent = $this->fetchParent($currentTable, $currentId);

            if (null === $parent) {
                break;
            }

            [$parentTable, $parentId] = $parent;
            $key                      = $parentTable . ':' . $parentId;

            if (isset($seen[$key])) {
                break; // cycle guard (e.g. self-nested tl_page)
            }

            $seen[$key] = true;
            $nodes[]    = ['table' => $parentTable, 'id' => $parentId, 'isTarget' => false];

            $currentTable = $parentTable;
            $currentId    = $parentId;
        }

        // Built bottom-up (record first); reverse for a top-down breadcrumb.
        $nodes  = array_reverse($nodes);
        $result = [];

        foreach ($nodes as $node) {
            $result[] = [
                'typeLabel' => $this->hierarchyLabel($node['table']),
                'title'     => $this->resolveRecordTitle($node['table'], $node['id']),
                'table'     => $node['table'],
                'id'        => $node['id'],
                'editUrl'   => $this->buildEditUrl($node['table'], $node['id']),
                'isTarget'  => $node['isTarget'],
            ];
        }

        return $result;
    }

    /**
     * Resolve the parent (table, id) of a record from its pid/ptable, or a known
     * static relationship. Returns null when no parent can be determined.
     *
     * @return array{0: string, 1: int}|null
     */
    private function fetchParent(string $table, int $id): ?array
    {
        $cols = $this->tableColumns($table);

        if (!isset($cols['pid'])) {
            return null;
        }

        $select = ['pid'];

        if (isset($cols['ptable'])) {
            $select[] = 'ptable';
        }

        try {
            $row = $this->connection->fetchAssociative(
                sprintf('SELECT %s FROM %s WHERE id = ? LIMIT 1', implode(', ', $select), $this->connection->quoteIdentifier($table)),
                [$id],
            );
        } catch (\Throwable) {
            return null;
        }

        if (!\is_array($row) || (int) ($row['pid'] ?? 0) <= 0) {
            return null;
        }

        $parentId = (int) $row['pid'];
        $ptable   = isset($row['ptable']) ? (string) $row['ptable'] : '';
        $parent   = '' !== $ptable ? $ptable : $this->defaultParentTable($table);

        return null !== $parent ? [$parent, $parentId] : null;
    }

    private function defaultParentTable(string $table): ?string
    {
        return match ($table) {
            'tl_page'            => 'tl_page',
            'tl_article'         => 'tl_page',
            'tl_form_field'      => 'tl_form',
            'tl_news'            => 'tl_news_archive',
            'tl_calendar_events' => 'tl_calendar',
            'tl_faq'             => 'tl_faq_category',
            default              => null,
        };
    }

    // ── Record titles ───────────────────────────────────────────────────────────

    private function resolveRecordTitle(string $table, int $id): ?string
    {
        $cols      = $this->tableColumns($table);
        $available = array_values(array_filter(
            self::TITLE_COLUMNS,
            static fn (string $c): bool => isset($cols[strtolower($c)]),
        ));

        // tl_content has no plain title — fall back to its element type.
        if ('tl_content' === $table && isset($cols['type'])) {
            $available[] = 'type';
        }

        if ([] === $available) {
            return null;
        }

        try {
            $row = $this->connection->fetchAssociative(
                sprintf(
                    'SELECT %s FROM %s WHERE id = ? LIMIT 1',
                    implode(', ', array_map($this->connection->quoteIdentifier(...), $available)),
                    $this->connection->quoteIdentifier($table),
                ),
                [$id],
            );
        } catch (\Throwable) {
            return null;
        }

        if (!\is_array($row)) {
            return null;
        }

        foreach ($available as $col) {
            $value = $this->normaliseTitle($row[$col] ?? null);

            if (null !== $value) {
                return $value;
            }
        }

        return null;
    }

    /** Normalise a raw column value into a short, plain title, or null when empty. */
    private function normaliseTitle(mixed $value): ?string
    {
        if (!\is_string($value) || '' === trim($value)) {
            return null;
        }

        // Contao serialises some "headline" fields as a:2:{... "value" ...}.
        if (str_starts_with($value, 'a:')) {
            $data = @unserialize($value, ['allowed_classes' => false]);

            if (\is_array($data)) {
                $value = (string) ($data['value'] ?? '');
            }
        }

        $value = trim(strip_tags($value));

        if ('' === $value) {
            return null;
        }

        return mb_strlen($value) > 80 ? mb_substr($value, 0, 79) . '…' : $value;
    }

    // ── Friendly naming (shared with the Evidence Viewer language map) ───────────

    private function hierarchyLabel(string $table): string
    {
        return self::HIERARCHY_LABELS[$table] ?? $this->friendlyTableName($table);
    }

    private function friendlyTableName(string $table): string
    {
        $map = $GLOBALS['TL_LANG']['FI']['table_names'] ?? null;

        if (\is_array($map) && isset($map[$table]) && \is_string($map[$table]) && '' !== $map[$table]) {
            return $map[$table];
        }

        $name = preg_replace('/^tl_/', '', $table) ?? $table;

        return ucwords(str_replace('_', ' ', $name));
    }

    private function friendlyMatchKind(string $matchType): string
    {
        $inSource = str_starts_with($matchType, 'source_');
        $base     = $inSource ? substr($matchType, \strlen('source_')) : $matchType;

        $label = match ($base) {
            'dca_file_field'                         => $this->uffLang('ev_kind_dca_file_field', 'Chosen in a file-selection field'),
            'insert_tag_uuid', 'insert_tag_path'     => $this->uffLang('ev_kind_insert_tag', 'Inserted with a file insert-tag'),
            'html_attribute'                         => $this->uffLang('ev_kind_html_attribute', 'Linked or embedded in page content'),
            'css_url'                                => $this->uffLang('ev_kind_css_url', 'Referenced from a stylesheet'),
            'css_import', 'scss_use', 'scss_forward' => $this->uffLang('ev_kind_css_import', 'Imported by a stylesheet'),
            'bare_path'                              => $this->uffLang('ev_kind_bare_path', 'Mentioned by its file path'),
            'db_path'                                => $this->uffLang('ev_kind_db_path', 'Stored as a file path in a database field'),
            'db_uuid'                                => $this->uffLang('ev_kind_db_uuid', 'Stored by its UUID in a database field'),
            default                                  => $this->uffLang('ev_kind_default', 'Reference found'),
        };

        return $inSource
            ? sprintf($this->uffLang('ev_kind_in_source', '%s (in a template / source file)'), $label)
            : $label;
    }

    private function uffLang(string $key, string $fallback): string
    {
        $value = $GLOBALS['TL_LANG']['FI'][$key] ?? null;

        return (\is_string($value) && '' !== $value) ? $value : $fallback;
    }

    // ── Schema introspection ─────────────────────────────────────────────────────

    /**
     * Lowercased column-name set for a table, cached per request.
     *
     * @return array<string, bool>
     */
    private function tableColumns(string $table): array
    {
        if (isset($this->columnCache[$table])) {
            return $this->columnCache[$table];
        }

        $cols = [];

        if (1 === preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            try {
                foreach ($this->connection->createSchemaManager()->listTableColumns($table) as $col) {
                    $cols[strtolower($col->getName())] = true;
                }
            } catch (\Throwable) {
                $cols = [];
            }
        }

        return $this->columnCache[$table] = $cols;
    }
}
