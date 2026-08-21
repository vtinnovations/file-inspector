# File Inspector

[🇩🇪 Deutsche Version (Standard)](README.md)

**File Inspector** is a Contao backend module that finds files in the upload directory
(`/files`) that are no longer referenced anywhere, shows for each file exactly *why* it
is considered used or unused, and enables safe cleanup — with a backup and a Recycle Bin
— directly from the backend. It also includes tools for minifying CSS/JS and converting
image formats.

## 1. Project Overview

File Inspector searches the Contao database (and optionally the project source code) for
references to files in the upload directory and classifies every file as
**Referenced**, **Uncertain**, or **No references found**. On that basis, unused files
can be reviewed, exported, and safely deleted — with a built-in Recycle Bin in case an
assessment turns out to be wrong.

## 2. Current Implementation Status

File Inspector is a complete, current, native implementation — not a prototype, not a
placeholder, and not a read-only shell. Every feature described in this document is
connected end-to-end to a server-side implementation and has been verified against the
actual source code.

## 3. Supported Framework and Runtime Versions

- Contao 5.3 or later
- PHP 8.2 or later
- Symfony 6.4 or 7.0
- Doctrine DBAL 3.6 or 4.0

## 4. System Requirements

- PHP extension `sodium` (verifying signed licence data)
- PHP extension `curl` (secure communication with the licensing service)
- PHP extension `pdo` (database access)
- PHP extension `zip` (only required for the Export & Delete feature)
- PHP extension `gd` (for image optimization; already required by Contao itself)
- PHP extension `imagick` (optional; only needed to use SVG files as a source for image
  optimization)

## 5. Installation

```bash
composer require vtinnovations/file-inspector
```

Then run the Contao database migration to create the required tables:

```bash
php bin/console contao:migrate
```

The bundle registers itself automatically via its Contao Manager plugin.

## 6. Composer / Framework Setup

The package is declared as a `contao-bundle` and is discovered and loaded automatically
by the Contao Manager — no manual bundle registration is required.

## 7. Required Executables and Configuration

Aside from the Contao database migration (step 5), no additional configuration is
required. Ignore Rules, retention policy, and the licence are all managed through the
backend interface, not through configuration files.

## 8. Filesystem Permissions

The PHP process needs write access to the following directories under `var/` (created
automatically as needed):

- `var/fi_scans/`, `var/fi_scan_jobs/`, `var/fi_exports/`, `var/fi_bin/`
- `var/fi_settings.json`, `var/fi_retention.json`, `var/fi_minified.json`
- `var/log/file_inspector/`
- `var/file_inspector/` (licence data, see [Licensing](Documentation/Licensing.en.md))

## 9. Backend and Administration Access

The module appears in the Contao backend at **System › File Inspector**. Access is
controlled through the regular Contao backend user-group management — the module must be
assigned to a user group like any other backend module. Licence management itself lives
under **Contao › Settings › File Inspector Licence management**.

## 10. Frontend Integration

Not applicable — File Inspector is a backend-only tool and provides no frontend modules
or content elements.

## 11. Navigation Modules in Actual Order

| Order | Backend label | Purpose |
|---|---|---|
| 1 | 🔍 File Inspector | Overview, start a scan, results |
| 2 | 🔎 Usage Explorer | File Usage Explorer |
| 3 | 🗜 Minify | Minify CSS/JS |
| 4 | 🖼 Optimize Images | Image format conversion |
| 5 | 🕐 History | Scan history |
| 6 | 🗑 Bin | Manage deleted files |
| 7 | ⚙ Ignore Rules | Exclude folders/extensions |
| 8 | 🔑 Licence | Links to Contao › Settings |

## 12. Verified Features of All Major Modules

### Normal Scan

A fast, database-only scan. It collects every referenced file UUID through:

- **DCA file-picker fields** — any `tl_*` column with `inputType: fileTree` or
  `eval.files` / `eval.filesOnly`.
- **HTML/text content** — insert tags (`{{file::…}}`, `{{image::…}}`, …), HTML
  attributes (`src`/`href`/`data-*`), CSS `url()` calls, and bare upload paths inside
  every `textarea`, `codeEditor`, or rich-text field.

Both sources are streamed row-by-row via Doctrine DBAL, so memory stays flat even on
large sites. Available on every licence tier, including free.

### Deep Scan

Everything in Normal Scan **plus** a scan of the project's own source files (PHP, Twig,
HTML, JS, TS, CSS, SCSS, Less, JSON, YAML, XML, SVG, …) under `src/`, `templates/`,
`config/`, `vendor/`, and `public/`. Deep Scan adds:

- **Source-file references** — file paths and UUIDs hard-coded in templates,
  controllers, and configuration.
- **CSS dependency resolution** — transitive `@import` / `@use` / `@forward` / `url()`
  chains, so a CSS/SCSS partial only pulled in by another stylesheet is still counted as
  used.
- **Uncertainty detection** — see below.

Deep Scan is slower and needs more memory. Available on the Pro tier only.

### Uncertain Detection

Some files can neither be proven used nor unused — for example a filename assembled at
runtime, or a name shared by several files. Instead of guessing, Deep Scan marks these
files as **Uncertain** and records why: the source location, a short code snippet, and a
plain-language explanation — a bare filename literal, a partial path missing the
upload-directory prefix, a filename adjacent to string concatenation/interpolation, or a
filename shared by several files (ambiguous match).

### File Usage Explorer

For any file, see exactly where it is used — built entirely from a previously stored
scan, with no re-scanning:

- **Database references**, with a friendly table name, the record's own title (when
  resolvable), a breadcrumb of parent records (e.g. Page → Article → Content Element),
  and an **Edit** button that opens the record in a new backend tab.
- **Template references** (Twig / `.html5`), shown by path.
- **Other source-file references**, grouped by language (PHP, JavaScript, CSS, …).

### Evidence Viewer

Every reference is backed by **evidence**. The Evidence Viewer presents each item as a
friendly Type/Location/Description triple (Database, Template, CSS, PHP, Twig, …)
instead of raw internal identifiers.

### Export & Delete

Cleans up unreferenced files safely, in three separate requests so a ZIP download and a
deletion are never coupled:

1. Select files and create a **ZIP export**; a confirmation screen shows the file count,
   total size, and highlights any **Uncertain** files selected.
2. Download the archive.
3. Explicitly confirm **Delete Files Now** — or cancel, which discards the pending
   export without deleting anything.

Deletion moves the file into the **Recycle Bin** and removes its entry from the Contao
file manager. Every deletion is written to an audit log at
`var/log/file_inspector/deletions.log`. All paths are re-validated immediately before
each move (containment, traversal, symlink checks); a single batch is capped at 500
files. Available on the Pro tier only.

### Recycle Bin

Deleted files are not destroyed — they are moved into a Recycle Bin and kept until
cleared manually (there is no automatic expiry). Restoring a file returns it to its
original location **and reinstates its file-manager record with the original UUID**, so
every content element, gallery, or download that referenced it keeps working — as if it
was never deleted. If a file already occupies the original path, restore offers a
**Replace** / **Skip** choice (with "apply to all"). Restoring is always available, even
without a Pro licence.

### Scan History

Every completed scan is saved automatically. Browse past scans with their mode, date,
duration, and result summary; reopen any scan to review its full results without
re-scanning. Old scans are pruned automatically: a hard cap keeps the last 50 scans, and
an operator-configurable age policy (from the History page, Pro tier) can prune sooner.
The most recently saved scan is never deleted by either policy.

### Ignore Rules

Exclude folders and file extensions from scanning — for example `files/archive` or
`*.php`. Exact names and glob patterns (`*`, `?`, `[…]`) are supported; regex is not.
Configurable under **Ignore Rules** (Pro tier). Defaults: folders `archive`, `backup`,
`import`, `old`, `legacy`; extensions `php`, `phar`, `phtml`.

### AJAX Scan Jobs

Scans run as **incremental background jobs** driven by AJAX, processing work in batches
(500 upload files / 25 source files per request) across multiple round-trips. This keeps
every request well within typical PHP time limits, shows live progress, and never blocks
the backend on one long-running request. A lock file prevents two scans from running at
once. Available on the Pro tier only — on the free tier, a Normal Scan still runs, but
synchronously in a single blocking request with no progress bar.

### Minify (CSS/JS)

Lists every CSS/JS file in the upload directory — regardless of usage status — and
minifies a selected subset in place at their original location (no new `.min.css`
file). Only whitespace and comment-level minification is performed, never
behaviour-changing transforms. Before each overwrite, a backup copy is created so a bad
minification can be rolled back. Already-minimal files are left untouched and marked as
skipped. Available on the Pro tier only.

### Image Optimization

Converts images (JPEG, PNG, GIF, WebP, BMP, or SVG as a source) to WebP, AVIF, or ICO
without modifying the original file — the converted file is created new at the same
location. WebP/AVIF are available when the corresponding encoding function exists in the
server's GD build; ICO is always available. SVG sources additionally require the
optional Imagick extension with SVG support. Combinations unsupported on a given server
are shown disabled in the interface with a reason. Available on the Pro tier only.

## 13. Permissions and Access Control

Access to the module is controlled through regular Contao backend user-group management
(module assignment like any other backend module). Every write action additionally
verifies a valid Contao request token. Within the module, the active licence further
determines which features are available (see section 14).

## 14. Licence and Entitlement Behaviour

File Inspector is a commercially licensed bundle. **Even the free tier requires an
activated licence.** The licence is managed exclusively under **Contao › Settings ›
File Inspector Licence management** — there is no licence page inside the module itself.

A licence is bound to exact hostnames taken from the root pages' domain setting.
`example.com` and `www.example.com` are treated as different domains. An installation
with no configured domain cannot activate a licence.

During normal operation, the bundle contacts the licensing service at v-t.one over a
trusted HTTPS connection for certain licence-related operations to verify entitlement.
Requests always originate from the server, never from the browser; the licence key and
other authentication material are excluded from browser output and ordinary logs.

Full details — activation, the actual licence states, and the feature-entitlement table
— are in the standalone [Licensing](Documentation/Licensing.en.md) documentation.

## 15. Feature-Status Table

| Feature | Status |
|---|---|
| Normal Scan | Free and Pro |
| Deep Scan | Pro only |
| Uncertain Detection (part of Deep Scan) | Pro only |
| File Usage Explorer / Evidence Viewer | Free and Pro |
| Export & Delete | Pro only |
| Recycle Bin / restore | Free and Pro |
| View scan history | Free and Pro |
| Delete scan history / retention policy | Pro only |
| Ignore Rules | Pro only |
| AJAX background scanning | Conditional — on the free tier, a Normal Scan runs synchronously instead, with no progress bar |
| Minify (CSS/JS) | Pro only |
| Image Optimization | Pro only |
| Frontend modules | Not applicable |

The complete breakdown by licence tier is in the
[Licensing](Documentation/Licensing.en.md) documentation.

## 16. Security Model

Every file path submitted through the interface is validated before any filesystem
change (containment within the upload directory, rejection of traversal and symbolic
links) — repeated immediately before each individual operation. Every protected feature
checks its own entitlement server-side, independently of the interface. Details are in
the standalone [Security Model](Documentation/Security.en.md).

## 17. Operational Safety

Deletions are non-destructive (Recycle Bin instead of immediate removal), ZIP export and
deletion are split into separate requests, and minify/image conversion either create a
backup before any change or produce only new files without touching the source. File
writes are atomic (temporary file plus rename).

## 18. Runtime Directories

All runtime data lives under `var/` (see section 8, and
[Architecture](Documentation/Architecture.en.md#19-runtime-directories) for the complete
overview).

## 19. External Communication

The only external server communication is with the licensing service at v-t.one, over
trusted HTTPS connections, and always originates from the server — never from the
operator's browser. Details are in [Licensing](Documentation/Licensing.en.md).

## 20. Logging and Secret Redaction

Operational logs (deletions at `var/log/file_inspector/deletions.log`, minify, and image
optimization) record the operation, its outcome, a timestamp, and the affected paths —
never licence keys or other confidential data.

## 21. Deployment

File Inspector is delivered like any other Contao bundle, via Composer. After a
deployment, run `contao:migrate` (see section 5). In a multi-server deployment,
`var/file_inspector/` must be located on shared storage so every node sees the same
licence state.

## 22. Cache Clearing

After updating the bundle, clear the Contao/Symfony cache as usual:

```bash
php bin/console cache:clear
```

## 23. Testing

```bash
vendor/bin/phpunit
```

The test suite (PHPUnit 10.5/11.0) covers, among other things, the scan pipeline, the
Recycle Bin, the export workflow, minify, image optimization, and the security-critical
parts of the licensing and entitlement subsystem.

## 24. Troubleshooting

- **Licence cannot be activated:** Check that at least one root page of this
  installation has a domain assigned (see [Licensing](Documentation/Licensing.en.md)).
- **Deep Scan / background scanning unavailable:** These features require a Pro
  licence.
- **Minify / image optimization failed:** Details are in
  `var/log/file_inspector/minify.log` or `var/log/file_inspector/image_optimization.log`.
- **Export & Delete:** A deletion is never final — deleted files sit in the Recycle Bin
  and can be restored from there.

## 25. Genuine Known Limitations

- **"No references found"** means no reference was detected in the sources that were
  scanned — not a guarantee that a file is unused everywhere. Paths built dynamically at
  runtime, external systems, or unscanned third-party extensions may go undetected. This
  is exactly what the **Uncertain** status exists to surface.
- **Normal Scan** does not read source files; references that exist only in code or
  templates require a **Deep Scan**.
- Deep Scan skips source files larger than a configurable size limit (default 5 MiB);
  the count and total size of skipped files appear in the scan report.
- Ignored folders and extensions are excluded from every scan entirely and never
  reported.
- Database text fields are not re-scanned for uncertainty analysis.

Always keep a backup copy. The built-in **Export & Delete** workflow makes this the
default path.

## 26. Licence and Copyright Information

Source code licence: **LGPL-3.0-or-later**. See [`LICENSE`](LICENSE).
Copyright: V&T Innovations Team ([www.v-t.one](https://www.v-t.one)).

Using this bundle's features requires an activated licence independently of the source
code licence (see section 14 and [Licensing](Documentation/Licensing.en.md)).

## 27. Further Documentation

- [🇩🇪 German README (default)](README.md)
- [Licensing](Documentation/Licensing.en.md) — licence model, states, and feature
  entitlement
- [Security Model](Documentation/Security.en.md) — overview of protections
- [Architecture](Documentation/Architecture.en.md) — technical documentation for
  developers extending the bundle
