# Licensing

[Deutsche Version](Lizenzierung.md) · [Back to README](../README.en.md)

File Inspector is a commercially licensed bundle. The source code is published under
LGPL-3.0-or-later ([`LICENSE`](../LICENSE)), but using the bundle's features requires an
activated licence — including the free tier, which also requires an activated licence
key.

## Management interface

There is exactly one administrative surface for the licence: **Contao → Settings → File
Inspector Licence management**. There is no licence page inside the backend module
itself; its navigation only links to this settings section.

Three actions are available:

| Action | Description |
|---|---|
| **Verify and Activate Licence** | Verifies a newly entered licence key against the licensing service and activates it on success. |
| **Update Licence** | Re-checks the status of the installed licence (for example after a renewal or a tier change). The status is also checked automatically in the background once more than 24 hours have passed since the last check. |
| **Remove Licence** | Removes the installed licence from this installation. |

While a licence is active, the settings section displays the status, the stored key
(masked), the package, the validity dates ("from" and "until", or "unlimited" for a
lifetime licence), and the time of the last verification. If this installation has no
configured domain, the section additionally states this explicitly, since no licence can
be activated in that case.

## Domain binding

A licence is bound to exact hostnames taken from this installation's root pages' domain
setting. `example.com` and `www.example.com` are treated as different domains — a
licence bound to one does not automatically cover the other. An installation that
declares no domain on any root page cannot activate a licence; the settings section
states this explicitly.

## Actual licence states

The following states are used in the interface and reflect the implementation's actual
behaviour:

| State | Meaning |
|---|---|
| No active licence | No valid licence record is installed. |
| Free licence active | A valid free-tier licence is active. |
| Pro licence active | A valid paid-tier licence is active; all features are unlocked. |
| Licence expired | The installed licence has passed its expiry date. |
| Update required | The licence is authentic but was issued under an older licence-format revision and must be renewed via "Update Licence". |
| Domain not matched | The licence is not bound to any domain configured on this installation. |
| No domain configured | This installation declares no domain on any root page. |
| Verification unavailable | This build ships no usable verification material (for example, on a corrupted installation). |
| Pro licence expired — Free features active | A paid licence has passed its expiry date, but that specific licence explicitly permits falling back to the free tier. |
| Licence invalid | The installed licence record is corrupted, was not issued for this product, or is not yet valid. |

An expiring paid licence is downgraded to the free tier — locally, from the same signed
licence record already installed — only when that specific licence explicitly permits
this behaviour. Otherwise it remains in the "Licence expired" state described above. The
system never invents a state, a feature set or a licence beyond what the licensing
service actually signed into that record.

## What a licence unlocks

| Feature | Free tier | Pro tier |
|---|---|---|
| Normal Scan | Available | Available |
| Recycle Bin / restore | Available | Available |
| Deep Scan | Not available | Available |
| Asynchronous background scanning | Not available (Normal Scan runs synchronously, without a progress bar) | Available |
| Export & Delete | Not available | Available |
| Ignore Rules management | Not available | Available |
| Scan history viewing | Available | Available |
| Scan history deletion / retention policy | Not available | Available |
| Minify (CSS/JS) | Not available | Available |
| Image Optimization | Not available | Available |

Every protected operation checks its own entitlement at its own point in the code, so
the check still applies even if an operation is invoked directly, bypassing the regular
backend interface. Recycle Bin restore is deliberately not gated behind a licence: an
administrator must always be able to recover their own already-deleted files, regardless
of licence status.

## External communication

During normal operation, the bundle contacts the licensing service at v-t.one over a
trusted HTTPS connection for certain licence-related operations (activation, manual and
automatic refresh). Requests always originate from the server — never from the editor's
browser. The licence key and other authentication material are excluded from browser
output and from ordinary log files.

The regular check of whether a feature is unlocked is performed locally against the
installed, signed licence data — it does not contact the licensing service on every
action. If the licensing service is temporarily unreachable during a refresh, the
currently installed licence remains unchanged; there is no grace period beyond the
signed expiry date, because the licence already carries its own expiry. If the licensing
service explicitly rejects a key during a request, the installed licence is removed.

Exchanged data is authenticated and protected against tampering; the licence data itself
is stored outside the public web root.

## Storage location

The activated licence and its accompanying management data are stored outside the
public web root under `var/file_inspector/`. In a multi-server deployment, this
directory must be located on shared storage so that every node sees the same licence
state.
