# Security Model

[Deutsche Version](Sicherheit.md) · [Back to README](../README.en.md)

This document describes File Inspector's security model at a level appropriate for
administrators. It explains what protections exist and under which conditions — not how
they are implemented in code.

## Access and permissions

File Inspector is reachable only through the Contao backend at **System › File
Inspector**, and is therefore subject to regular backend authentication and the acting
backend user's permissions. Every write action (delete, export, minify, image
conversion, saving settings) verifies a valid request token before it executes.

## Licence and feature gating

Every protected feature checks its own entitlement server-side, independently of the
user interface — the interface hides features that are not unlocked, but that is
convenience only; actual enforcement happens at each corresponding point in the code,
including for direct calls. See [Licensing](Licensing.en.md) for details on the licence
model.

## Path and filesystem protection

Every file path submitted through the interface is validated before any filesystem
change: it must be verifiably located inside the configured upload directory, must not
contain directory traversal (`..`), must not be a symbolic link, and must be a regular
file. This check is repeated immediately before each individual file operation — not
only once at the start of an operation — as additional protection in case the file's
state changed between the request and its execution. A single operation is also capped
at a fixed maximum number of files.

## Safe deletion behaviour

Files are not permanently removed on deletion; they are moved into the Recycle Bin
first, and the corresponding Contao file-manager database entry is only removed
afterwards. Every deletion is recorded in a dedicated log file for traceability (see
"Logging" below). Restoring a file from the Recycle Bin reinstates the original file
under its original internal identifier, so existing content elements continue to
reference it correctly.

The ZIP export and the subsequent deletion are deliberately split into separate
requests, so a downloaded archive is never unintentionally coupled to a deletion that
has already taken place.

## External communication

External server communication takes place exclusively over trusted, certificate-checked
HTTPS connections with the licensing service at v-t.one, and always originates from the
server, never from the browser. See [Licensing](Licensing.en.md) for details.

## Logging and secret redaction

Operational logs (for example the deletion log at
`var/log/file_inspector/deletions.log`, the minify log, and the image-optimization log)
record the operation, its outcome, a timestamp, and the affected paths — never licence
keys, authentication material, or other confidential content. The separation between
operational logs and confidential data is covered by the project's automated test suite.

## Known limitations

A scan is a strong signal, not proof. "No reference found" means no reference was
detected in the sources that were scanned — not a guarantee that a file is unused
everywhere. References that are built dynamically from strings only at runtime, that
live in external systems, or that come from third-party extensions the scan does not
cover, may go undetected. This is exactly what the **Uncertain** status exists to
surface. Results should always be reviewed before permanent deletion; the built-in
export workflow supports this as the default path.

This document does not claim the licensing or security model to be unbreakable — it
describes the protections that are actually present and verified.
