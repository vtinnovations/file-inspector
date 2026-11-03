# File Inspector — Architecture

[Deutsche Version](Architektur.md) · [Back to README](../README.en.md)

This document is aimed at developers who want to extend File Inspector or understand its
inner workings in detail. It describes the scan mechanism, the data models, and the
bundle's extension points.

Licensing and entitlement internals are deliberately not described here — see
[Licensing](Licensing.en.md) for the administrator-level view and
[Security Model](Security.en.md) for the general protection concept.

**Package:** `vtinnovations/file-inspector`
**Namespace:** `Vtinnovations\FileInspector\`
**Source licence:** LGPL-3.0-or-later (commercial bundle with entitlement enforcement)
**Requires:** PHP 8.2+, Contao 5.3+, Doctrine DBAL 3.6/4.0, Symfony 6.4/7.0

---

## Contents

1. [Purpose](#1-purpose)
2. [Requirements and Installation](#2-requirements-and-installation)
3. [Architecture Overview](#3-architecture-overview)
4. [Scan Modes](#4-scan-modes)
5. [Scan Pipeline — Normal Scan](#5-scan-pipeline--normal-scan)
6. [Scan Pipeline — Deep Scan](#6-scan-pipeline--deep-scan)
7. [Asynchronous Execution (AJAX Jobs)](#7-asynchronous-execution-ajax-jobs)
8. [File Status Classification](#8-file-status-classification)
9. [Uncertainty Analysis](#9-uncertainty-analysis)
10. [CSS Dependency Resolution](#10-css-dependency-resolution)
11. [Ignore Rules](#11-ignore-rules)
12. [Cleanup & Export-Delete Workflow](#12-cleanup--export-delete-workflow)
13. [File Usage Explorer & Evidence Viewer](#13-file-usage-explorer--evidence-viewer)
14. [Scan History & Retention](#14-scan-history--retention)
15. [Minify (CSS/JS)](#15-minify-cssjs)
16. [Image Optimization](#16-image-optimization)
17. [Extending the Bundle](#17-extending-the-bundle)
18. [Database Schema](#18-database-schema)
19. [Runtime Directories](#19-runtime-directories)
20. [Data Transfer Objects (DTOs)](#20-data-transfer-objects-dtos)
21. [Testing](#21-testing)

---

## 1. Purpose

File Inspector scans the Contao upload directory (`/files`) and classifies every file
into one of three states:

| Status | Meaning |
|---|---|
| `REFERENCED` | At least one confirmed reference found in the database or source code |
| `UNCERTAIN` | No confirmed reference, but the filename appears in a dynamic or ambiguous context in source code |
| `NO_REFERENCES_FOUND` | No reference found at all — primary deletion candidate |

Results are presented in the Contao backend at **System › File Inspector**. The scan
pipeline uses PHP generators and column-wise Doctrine DBAL streaming wherever possible,
so memory usage stays flat even on large installations; Deep Scan is the one mode that
must buffer the full upload listing in memory for its two-pass classification (see §6).

---

## 2. Requirements and Installation

### System requirements

- PHP 8.2+
- Contao 5.3+
- Doctrine DBAL 3.6+ or 4.0+
- Symfony 6.4+ or 7.0+
- PHP extension `sodium` (for verifying signed licence data)
- PHP extension `curl` (for secure communication with the licensing service)
- PHP extension `zip` (only required for the Export & Delete workflow)

### Composer installation

```bash
composer require vtinnovations/file-inspector
```

`Vtinnovations\FileInspector\ContaoManager\Plugin` registers the bundle
(`BundlePluginInterface`, loaded after `ContaoCoreBundle`) and its one owned HTTP route
(`RoutingPluginInterface`, loading `config/routes.yaml`) with the Contao Manager
automatically.

### Post-install migrations

Run the Contao database updater (or `contao:migrate`) after installation:

```bash
php bin/console contao:migrate
```

Included migration classes:

| Class | Effect |
|---|---|
| `Migration\CreateScanTablesMigration` | Creates the `tl_fi_scan` summary table |
| `Migration\AddScanMetadataColumnsMigration` | Adds `skipped_source_files`, `skipped_source_bytes`, `metadata_json` to `tl_fi_scan` |
| `Migration\CreateBinTableMigration` | Creates the `tl_fi_bin` Recycle Bin table |
| Licence state migration | Migrates historical licence-storage files into the current storage layout (see [Licensing](Licensing.en.md)) |

All migrations are idempotent (`shouldRun()` checks current state) and safe to re-run.

---

## 3. Architecture Overview

```
┌─────────────────────────────────────────────────────────────────────────┐
│  Contao Backend (BE_MOD / system group)                                  │
│  FileInspectorModule  ◄──── all HTTP actions (AJAX + full page)          │
└──────────────────────────────────┬──────────────────────────────────────┘
                                   │
           ┌───────────────────────┼───────────────────────┐
           │                       │                       │
    ┌──────▼──────┐       ┌────────▼────────┐    ┌────────▼────────┐
    │ScanJobRunner│       │UnusedFileScanner│    │ Other services  │
    │(async)      │       │  (synchronous)  │    │ Cleanup, Export,│
    └──────┬──────┘       └────────┬────────┘    │ History, Usage  │
           │                       │              └─────────────────┘
           └──────────┬────────────┘
                      │ dispatches to
           ┌──────────▼────────────┐
           │   NormalScanRunner    │   ScanMode::Normal
           │   DeepScanRunner      │   ScanMode::Deep
           └──────────┬────────────┘
                      │
     ┌────────────────┼────────────────────┐
     │                │                    │
┌────▼─────┐   ┌──────▼──────┐   ┌────────▼────────────────┐
│FileSystem│   │FileRegistry  │   │ Collectors (tagged)      │
│Scanner   │   │(tl_files map)│   │  DcaFileReference…       │
│walks     │   │              │   │  ContentFileReference…   │
│/files    │   │              │   │  SourceFileReference…    │
└──────────┘   └─────────────┘   └───────────────────────────┘
```

The synchronous path (`UnusedFileScanner` → `NormalScanRunner` / `DeepScanRunner`) and
the asynchronous path (`ScanJobRunner`) implement the same algorithm twice: the
synchronous runners execute it in one pass per request; the job runner executes the
identical steps split into resumable batches so each AJAX round-trip stays well within a
PHP request timeout (see §7).

### Package layers

| Layer | Role |
|---|---|
| `BackendModule` | HTTP entry point (`FileInspectorModule`); renders every backend view via `.html5` templates and dispatches all GET/POST/AJAX actions |
| `Controller` | The one Symfony-routed controller — the anonymously reachable endpoint the licensing service delivers licence updates to |
| `ContaoManager` | `Plugin` — registers the bundle and its routes with the Contao Manager |
| `DependencyInjection` | `FileInspectorExtension` — loads `services.yaml` |
| `EventListener` | Renders the licence section under Contao → Settings and handles its actions |
| `Cron` | `EditionUpkeepCron` — the hourly Contao cron job that re-checks the licence when its own signed deadline says it is due |
| `Runner` | Orchestrates one full *synchronous* scan (Normal or Deep); returns a `ScanReport` |
| `Job` | The *asynchronous* equivalent — `ScanJob` (state), `ScanJobStore` (file persistence + lock), `ScanJobRunner` (one batch per tick) |
| `Collector` | Yields `FileReference` objects (UUID + evidence) from one reference source |
| `Scanner` | Low-level regex/filesystem utilities: `FileSystemScanner`, `ContentScanner`, `UncertaintyPatternScanner` |
| `DeepScan` | Source-file iteration (`SourceFileIterator`), the reference index (`ReferenceIndex`), and the CSS dependency graph (`CssDependencyExtractor`, `DependencyGraph`, `CssAssetReference`) |
| `Service` | Shared stateful services: registry, cleanup, history, ignore rules, minify, image optimization, and licence/entitlement handling (see [Licensing](Licensing.en.md)) |
| `Repository` | Persists and retrieves scan history (`ScanRepository`) and licence-related storage |
| `Dto` | Immutable value objects passed between layers |
| `Enum` | `FileStatus` and `ScanMode` |
| `Migration` | Doctrine DBAL / filesystem-state migrations |

---

## 4. Scan Modes

Two scan modes are available, selectable by the operator before each scan
(`Enum\ScanMode`).

### `ScanMode::Normal` (`normal`)

Collects references from the database and from the project's templates:

1. **DCA file-picker fields** — every `tl_*` table column with `inputType: fileTree` or
   `eval.files` / `eval.filesOnly` (UUID values).
2. **HTML/text content columns** — patterns for Contao insert tags, HTML attributes
   (`src`/`href`/`data-*`), CSS `url()` calls, and bare upload paths. Extracted paths are
   decoded (HTML entities, percent-escapes such as `%20` or `%C3%BC`) before they are
   matched, and quoted values may contain literal spaces.
3. **Paths in any other database column** — plain text fields, serialized and JSON
   values, file-picker columns holding a path instead of a UUID, and columns without a
   DCA. Log, history and session tables are skipped.
4. **Templates and project code** — hardcoded upload paths in `templates/`, `contao/`,
   `src/` and `config/` (`vendor/` is Deep-only).

References to folders are expanded to the files inside them, and CSS files that are
referenced pull in their `@import`/`url()` dependencies (§10).

No traversal of other source files. Single-pass, memory proportional to the evidence map and the
DBAFS row count. Available on every licence tier, including free.

### `ScanMode::Deep` (`deep`)

Everything in Normal mode **plus**:

3. **Source-file references** — PHP, Twig, HTML, JS, TS, CSS, SCSS, Less, JSON, YAML,
   XML, SVG via `DeepScan\ReferenceIndex` and `Collector\SourceFileReferenceCollector`.
4. **Transitive CSS dependencies** — resolves `@import` / `@use` / `@forward` / `url()`
   chains so files only referenced through a CSS cascade are correctly classified as
   `REFERENCED`.
5. **Uncertainty analysis** — files with no confirmed reference whose basename or
   partial path appears in source code are upgraded to `UNCERTAIN`.

Deep Scan must buffer the full filesystem list in memory for the two-pass
classification. Available only on the Pro tier, checked both at the backend module's
dispatch boundary and again inside the runner itself.

---

## 5. Scan Pipeline — Normal Scan

`NormalScanRunner::run()` performs a **single pass**:

```
1. Drain all Normal collectors → evidence map (uuid → evidence[]) + evidence totals (uuid → count)
2. Load FileRegistry → path-to-UUID map
3. Walk FileSystemScanner (generator)
   For each filesystem item:
     • Look up UUID from the path map
     • Look up evidence from the evidence map
     • Assign REFERENCED or NO_REFERENCES_FOUND
     • Append a ScanResult
4. Sort results (NO_REFERENCES_FOUND first, then UNCERTAIN, then REFERENCED; alphabetical within each group)
5. Return the ScanReport
```

Unlike Deep Scan, the filesystem generator is consumed once and never fully materialised
into an array — each item is classified and discarded within the same loop iteration.

### Normal collectors

| Class | Tag | What it scans |
|---|---|---|
| `DcaFileReferenceCollector` | `fi.collector.normal` | DCA `fileTree` / file-picker columns in every `tl_*` table |
| `ContentFileReferenceCollector` | `fi.collector.normal` | HTML/text database columns (insert tags, HTML attributes, CSS `url()`, bare paths) |
| `DatabasePathReferenceCollector` | `fi.collector.normal` | Upload paths in every other string column of every table (whole-value paths, serialized/JSON values unpacked); evidence type `db_path` |
| `TemplateFileReferenceCollector` | `fi.collector.normal` | Hardcoded upload paths in `templates/`, `contao/`, `src/` and `config/` |

All collectors — like every other collector in the bundle — de-duplicate evidence by
its signature (table, column, record ID, match type), so the same location is never
counted twice even if two pattern families happen to match it.

---

## 6. Scan Pipeline — Deep Scan

`DeepScanRunner::run()` runs **five sequential phases**:

1. **Collect references** — drain all Normal and Deep collectors into the evidence map.
   An evidence cap per file prevents memory blow-up for heavily referenced files (e.g. a
   site logo used in thousands of records); a parallel counter records the true hit
   count.
2. **Resolve transitive CSS dependencies** — a breadth-first search over the dependency
   graph. If file A is referenced and imports file B via
   `@import`/`@use`/`@forward`/`url()`, B is also added to the evidence map with a
   synthetic evidence entry.
3. **Buffer the filesystem** — the upload directory listing is fully materialised
   (required because classification is two-pass: first direct references, then the
   uncertainty data). This is the dominant memory cost on very large installations
   (>50,000 upload files).
4. **Uncertainty analysis** — every upload item with no evidence after phases 1+2 is
   passed to the uncertainty analysis as a candidate (see §9).
5. **Classify, sort, and return** — combines evidence and uncertainty data into
   `ScanResult` objects, sorts them, and builds the `ScanReport`, including the count and
   total size of skipped source files.

### Deep-only collectors

| Class | Tag | What it scans |
|---|---|---|
| `SourceFileReferenceCollector` | `fi.collector.deep_only` | PHP, Twig, JS, CSS and other source files via `DeepScan\ReferenceIndex` |

---

## 7. Asynchronous Execution (AJAX Jobs)

Interactive scans in the backend do **not** run synchronously inside a single HTTP
request on a Pro licence. Instead, a multi-tick AJAX architecture is used, managed by
`ScanJobRunner` and `ScanJobStore`. Free-tier installations fall back to the synchronous
path for Normal Scan.

### Job lifecycle

```
Browser                         Backend
  │                                │
  │── POST ?fi_ajax=start ───────►│  create job + acquire lock → job file
  │◄─ {status, jobId, mode} ───────│
  │                                │
  │── GET ?fi_ajax=tick&job=ID ──►│  advance one phase / batch
  │◄─ {phase, progress, complete} ─│  save progress
  │                                │
  │  (repeat until complete=true)  │
  │── GET ?fi_ajax=tick ─────────►│  finalising → save to scan history
  │◄─ {complete: true, scanId} ────│  apply retention policy
```

`GET ?fi_ajax=status` lets the page resume polling a running job after a reload; `POST
?fi_ajax=cancel&job=ID` aborts a running job and releases the lock. `start` and `cancel`
require a valid Contao CSRF token.

### Job phases

| Phase | What happens |
|---|---|
| `collecting_refs` | Drain all collectors, enumerate `/files` |
| `building_css` | Breadth-first CSS dependency resolution (Deep only) |
| `scanning_files` | Classify upload items in batches |
| `analysing_uncertainty` | Build indices, scan source files in batches (Deep only) |
| `finalising` | Sort, build the `ScanReport`, save to history, apply retention |
| `complete` / `failed` | Terminal states |

### Concurrency guard

A lock file prevents two scans from running at once; a second `start` request is
rejected while the lock exists and is not stale. Every completed tick refreshes the lock,
so a long scan keeps it; a lock untouched for 30 minutes (an abandoned scan, e.g. a
closed tab) is considered stale and released automatically. Delete and restore jobs use
their own locks with the same rule. Job files are cleaned up automatically after 2
hours.

### Job serialisation

Job state crosses HTTP request boundaries as a JSON file under
`var/fi_scan_jobs/{jobId}.json`, written under an exclusive file lock.

---

## 8. File Status Classification

Defined in `Enum\FileStatus`:

| Case | Value | Meaning |
|---|---|---|
| `Referenced` | `REFERENCED` | Confirmed reference exists |
| `Uncertain` | `UNCERTAIN` | Dynamic/ambiguous reference in source code |
| `NoReferencesFound` | `NO_REFERENCES_FOUND` | No reference detected |

**Important:** `NO_REFERENCES_FOUND` means no UUID reference was found in the scanned
sources — not that a file is guaranteed unused. Always review before deleting.

---

## 9. Uncertainty Analysis

**Input:** the UUIDs of every upload file with no confirmed evidence after the earlier
collection phases.

**Step 1 — build indices:** a basename → candidate-UUIDs index, and a partial-path →
UUID index.

**Step 2 — walk source files:** for each source file, string-literal-like hits are
detected and classified into four types:

| Type | Explanation |
|---|---|
| `bare_filename` | The filename appears as a standalone string literal in source code |
| `partial_path` | A partial path ending in the filename appears without the upload-directory prefix |
| `dynamic_construction` | The filename appears adjacent to a string-concatenation or interpolation operator |
| `ambiguous_match` | Multiple files share the same basename; it cannot be determined which one is referenced |

Source files are scanned exactly once regardless of the number of candidates. Database
text fields are not re-scanned for uncertainty — a known, deliberate limitation.

Source files larger than a configurable limit (default 5 MiB) are skipped; the count and
total size of skipped files appear in the scan report.

---

## 10. CSS Dependency Resolution

A CSS file may import other CSS/SCSS files in the upload directory via `@import`. If the
importing file is referenced but the imported partial is not directly referenced
anywhere else, it would otherwise be misclassified as `NO_REFERENCES_FOUND`.

Four reference types are recognised in priority order: `@import`, SCSS `@use`, SCSS
`@forward`, and `url()`. External URLs, data URIs, fragment-only references, and SCSS
built-in modules are skipped. Relative paths resolve against the CSS file's own
directory; absolute paths resolve against the installation root.

A dependency graph is built once over every CSS/SCSS/Less file in the upload directory
(already-minified `*.min.css` files and files over 512 KiB are skipped, since compiled
bundles have already inlined their imports). A breadth-first search starting from every
already-referenced CSS/SCSS/Less file marks every transitively reachable dependency as
referenced.

A stylesheet that nothing references but that loads upload-directory assets could still
be loaded in a way no collector sees (for example from a bundle). It is therefore neither
treated as used nor as unused: it and every asset reachable *only* through it are
classified `UNCERTAIN` (reason types `unreferenced_stylesheet` and
`via_unreferenced_stylesheet`) in both scan modes, so they are reviewed before deletion.

---

## 11. Ignore Rules

Configurable from the backend **Ignore Rules** page (Pro tier).

**Ignored folders** — case-insensitive folder rules. A plain name (`archive`, `old stuff`)
skips every folder with that name at any depth: `files/archive/old.jpg` and
`files/2024/Archive/a.jpg` are both skipped when `archive` is listed. A path
(`Bilder/Archiv`) skips exactly that folder below the upload root. Default: `archive`,
`backup`, `import`, `old`, `legacy`.

**Ignored extensions** — extensions without a leading dot, case-insensitive. A dotted rule
(`tar.gz`) is compared with that many trailing name parts. Default: `php`, `phar`, `phtml`.

Glob patterns (`*`, `?`, `[…]`) work per folder name and per extension; regular expressions
are not supported. Input is normalised before saving (a typed `files/` prefix, leading or
trailing slashes and leading dots are removed) and validated (`..` segments and control
characters are rejected; folder rules may contain spaces and non-ASCII letters).

Ignored files are excluded from every scan mode and every result set entirely — they are
never even recorded as a result.

---

## 12. Cleanup & Export-Delete Workflow

### Security guarantees

Every path submitted through the interface is validated before any filesystem change
(containment within the upload directory, rejection of traversal and symbolic links,
type checking, a fixed maximum number of files per operation). These checks are repeated
immediately before each individual delete operation.

The status the browser sends is never trusted on its own: just before deleting, every
delete path (direct delete, Export & Delete confirmation and the asynchronous delete job)
re-collects the current references with the Normal-scan collectors. A selected file that
is referenced *now* — because the results page is stale, or the file was put into use
after the scan — is kept, and the operator is told where it is used.

### Direct delete

Delete is a single-step, non-destructive action: files move to the Recycle Bin and can
be restored, so there is no additional confirmation page. A file already missing from
disk is treated as already deleted (no error, not binned, since there are no bytes to
preserve).

### Export & Delete

The ZIP download and the deletion are **never** coupled to the same request:

1. Validate the selection, build a ZIP archive (preserving directory structure), store it
   temporarily with a manifest (selection, counts, scan mode). The confirmation screen
   shows a download link.
2. A **separate** request downloads the archive without deleting anything.
3. Either explicitly confirming **Delete Files Now** — including re-validating the
   selection against the current filesystem — or cancelling, which discards the pending
   export session without deleting anything.

Orphaned export sessions (e.g. from closed browser tabs) are cleaned up automatically
after a fixed period.

### Recycle Bin

Deleted files are recoverable until manually cleared — there is **no** automatic expiry.
Before removal, the file's complete Contao file-manager row is captured and the file
itself is moved into the Recycle Bin; only then is the database row removed.

**Why the snapshot matters.** Contao references files by their internal UUID, not by
path. A faithful restore reinstates the exact same UUID and metadata, so every content
element, gallery, or download that referenced the file keeps working.

**Restore and conflicts.** If a file already occupies the original path, restore offers
a **Replace** / **Skip** choice per file (with an "apply to all" option). **Replace** never
destroys the file it overwrites: that file, with its file-manager row, is moved into the
Recycle Bin first (marked "replaced by a restore"), and is put back in place if the restore
then fails. Restore is
deliberately **not** gated behind the Pro licence — users must always be able to recover
their own files.

---

## 13. File Usage Explorer & Evidence Viewer

Performs **no scanning of its own**: it reads a previously stored scan report and
reshapes the evidence already collected. The only filesystem access is a single
existence check on the one file being inspected.

- **Search** — free-text search across a report's results, ordered by usage count and
  path.
- **Per-file detail report** — loads exactly one file's result and reshapes its evidence
  into database references, template references, and other source references grouped by
  language.

For database references, a friendly table name, the referencing record's own title
(when resolvable), a breadcrumb of parent records (e.g. Page → Article → Content
Element), and an edit link to the backend record are additionally resolved.

---

## 14. Scan History & Retention

### Storage strategy

Each completed scan produces two artefacts: a summary row in the database (counts,
mode, operator, timestamp, config snapshot) and the full results as a JSON file under
`var/fi_scans/{id}.json`. This split allows an efficient history listing without loading
potentially large JSON files.

### Retention policy

Two independent limits apply simultaneously:

1. **Hard cap** — a maximum of 50 stored scans; the oldest are pruned first.
2. **Age policy** — an operator-configurable maximum age in days (Pro tier, configurable
   from the History page); enabled with 30 days on a fresh install, and can be switched off
   there.

The most recently saved scan is never removed by either policy, so history can never go
completely empty after a long gap between scans.

---

## 15. Minify (CSS/JS)

Lists every CSS/JS file in the upload directory — regardless of usage status — and
minifies a selected subset in place at their original path. No new `.min.css` sibling
file is created; the original file is overwritten.

Only whitespace and comment-level minification is performed (via
`matthiasmullie/minify`), never variable renaming or other transforms that could change
behaviour. Before each overwrite, a backup copy of the original file is created, so a bad
minification can be manually rolled back. A file the minifier cannot shrink is left
untouched and counted as skipped. Since the minifier does not parse its input, a
conservative structural check runs first (balanced brackets; strings, comments, template
literals and regex literals skipped). A file that looks broken is not minified, and the
operator is told which file and on which line.

Writing happens via a temporary file followed by an atomic rename, so an interruption
mid-write never leaves a half-written file behind. After each successful minification,
Contao is notified that the file's content changed on disk so its stored checksum is
recalculated (informational only — has no effect on the minified file itself). A
registry remembers which files have already been minified so the listing can show an
accurate badge even though the filename itself does not change. An operation is capped
at a fixed maximum number of files. Pro tier.

---

## 16. Image Optimization

Converts image files in the upload directory to a target format (WebP, AVIF, or ICO)
without modifying the source file — the converted file is created as a new file at the
same location.

Supported source formats are JPEG, PNG, GIF, WebP, BMP, and SVG; SVG is source-only, not
a valid target, since automatically converting a raster image into a true vector graphic
is not meaningfully possible.

Conversion uses only PHP's GD extension, which Contao itself already requires, plus
optionally the Imagick extension when installed and compiled with SVG support — used
exclusively to rasterize an SVG source before the actual conversion. WebP and AVIF
support depend on whether the corresponding encoding function is available in the
server's GD build; ICO output is always available, since it is assembled entirely from
GD-rendered image data. A combination unsupported on a given server is shown disabled in
the interface with a reason, rather than failing silently. No external process is ever
invoked. An operation is capped at a fixed maximum number of files. Pro tier.

---

## 17. Extending the Bundle

### Adding a new reference collector

Reference sources are collected via tagged Symfony services. To cover a new source (e.g.
a custom image-picker field, or a reference from an external application):

```php
use Vtinnovations\FileInspector\Collector\NormalCollectorInterface;
use Vtinnovations\FileInspector\Dto\FileReference;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;

final class MyCustomCollector implements NormalCollectorInterface
{
    public function collect(): iterable
    {
        yield new FileReference(
            'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx', // lowercase string UUID
            new ReferenceEvidence(
                'tl_my_table',   // table name (or source file path)
                'my_column',     // column name (or 'source')
                42,              // record ID (or line number)
                'matched value', // the raw matched value (truncate long strings)
                'my_match_type', // descriptive match type
            ),
        );
    }
}
```

Implement `NormalCollectorInterface` to run in both scan modes, or
`DeepScanCollectorInterface` to run only in Deep Scan. Auto-discovery handles
registration — no other change is required.

### Adjustable limits

The maximum number of stored evidence entries per file, the source-file size limit for
Deep Scan, and the hard cap on scan history can all be overridden through the
application's own service configuration.

---

## 18. Database Schema

### `tl_fi_scan`

No dedicated backend DataContainer definition — the table exists solely so Contao's
schema updater does not treat it as orphaned.

| Column | Type | Description |
|---|---|---|
| `id` | INT UNSIGNED AUTO_INCREMENT | Primary key |
| `tstamp` | INT UNSIGNED | Unix timestamp of scan completion |
| `mode` | VARCHAR(10) | `normal` or `deep` |
| `status` | VARCHAR(10) | Always `complete` for saved records |
| `operator` | VARCHAR(255) | Backend user who ran the scan |
| `duration_ms` | INT UNSIGNED | Scan duration in milliseconds |
| `total_files` | INT UNSIGNED | Total upload files scanned |
| `referenced_count` | INT UNSIGNED | Files classified as `REFERENCED` |
| `uncertain_count` | INT UNSIGNED | Files classified as `UNCERTAIN` |
| `unreferenced_count` | INT UNSIGNED | Files classified as `NO_REFERENCES_FOUND` |
| `unreferenced_bytes` | BIGINT UNSIGNED | Total bytes of unreferenced files |
| `skipped_source_files` | INT UNSIGNED | Source files skipped (Deep Scan only) |
| `skipped_source_bytes` | BIGINT UNSIGNED | Bytes of skipped source files |
| `metadata_json` | MEDIUMTEXT | JSON snapshot of the scan configuration |

Full results are stored separately under `var/fi_scans/{id}.json`.

### `tl_fi_bin`

One row per file in the Recycle Bin: deletion timestamp, operator, deletion batch ID,
originating scan, original path, file metadata, the full captured Contao file-manager
row as JSON, and status (`pending`, `restored`, `purged`).

### `tl_settings`

Not owned by this bundle — it only adds one virtual field to Contao's existing settings
palette for the licence section. The authoritative licence information does not live in
this table but in the signed storage under `var/` (see [Licensing](Licensing.en.md)).

---

## 19. Runtime Directories

All runtime data is stored beneath the Symfony project root:

```
var/
├── fi_scans/                  # Full scan results (one JSON file per scan)
├── fi_scan_jobs/               # In-progress async job files
├── fi_exports/                 # Pending Export & Delete sessions
├── fi_bin/                     # Recycle Bin: contents of deleted files
├── fi_minified.json             # Registry of minified files
├── fi_settings.json             # Ignore Rules configuration
├── fi_retention.json            # History retention policy
├── log/file_inspector/
│   ├── deletions.log               # Deletion audit log
│   ├── minify.log                  # Minify log
│   └── image_optimization.log      # Image optimization log
└── file_inspector/
    └── state/                      # Licence data — see Licensing
```

---

## 20. Data Transfer Objects (DTOs)

All DTOs are immutable value objects in `src/Dto/`. They carry no logic beyond simple
accessors, classification helpers, and serialisation. The key ones:

| DTO | Description |
|---|---|
| `ScanReport` | Full result of one scan: counts, mode, results, skipped-file stats |
| `ScanResult` | One file: path, size, modified time, status, UUID, evidence, uncertainty reasons |
| `ReferenceEvidence` | One confirmed reference: table, column, record ID, matched value, match type |
| `UncertaintyReason` | One uncertainty indicator: reason type, location, snippet, explanation |
| `FileSystemItem` | One upload file: relative/absolute path, size, modified time |
| `ScanRecord` | Summary history row |
| `SelectionSummary` / `MinifySelectionSummary` / `ImageConversionSelectionSummary` | Validated file selection for cleanup, minify, or image conversion respectively |
| `CleanupResult` / `MinifyResult` / `ImageConversionResult` | Outcome of the respective operation |
| `ExportManifest` | An export session's manifest |
| `BinEntry` | One Recycle Bin entry |
| `RestoreResult` | Outcome of a restore operation |
| `FileUsageReport` | Usage detail for one file |

---

## 21. Testing

Tests live under `tests/Unit/`, run with PHPUnit 10.5/11.0:

```bash
vendor/bin/phpunit
```

Coverage includes the scan pipeline, the Recycle Bin, the export workflow, and
specifically the security-critical parts of the licensing and entitlement subsystem —
including that no confidential licence data ever reaches operational logs (see
[Security Model](Security.en.md)).
