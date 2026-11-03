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
| **Update Licence** | Re-checks the status of the installed licence (for example after a renewal or a tier change). The status is also re-checked automatically, without anybody pressing anything: the licence record carries its own re-check deadline (24 hours after the last check by default), and both the backend module and Contao's cron act on it. |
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

### Moving a licence to another domain

Releasing a domain at v-t.one, or moving a licence from one site to another, takes effect on
the site that lost it — it does not keep running until the licence expires:

1. The licensing service notifies the affected installation as soon as the change is made,
   and that installation deactivates its features immediately. The notification is signed;
   an installation can only ever be deactivated by something it has cryptographically
   verified as coming from v-t.one.
2. The deactivation is recorded permanently. Restoring an older licence file from a backup
   does not bring the features back — only a newer licence issued by v-t.one does.
3. If the installation cannot be reached at that moment (offline, changed DNS, a firewall),
   its own scheduled re-check picks the change up afterwards. For this to happen reliably,
   Contao's cron must be running on that installation.

The domains a licence covers after the change are shown in the settings section, so it is
visible where the licence went.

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
| Licence withdrawn from this installation | v-t.one has withdrawn the licence from this installation — typically because the domain was released or the licence was moved to another site. The domains it now covers are listed below the status. |
| Licence must be re-checked | The licence carries a re-check deadline and its grace period has passed without a successful check, so what it says can no longer be assumed to be current. Choose "Update Licence". |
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

The licensing service can also notify this installation of a change — a renewal, a
changed domain set, or a withdrawal — instead of waiting to be asked. Such a notification
is accepted only when its signature, its integrity envelope and the licence record inside
it all verify against the verification material shipped with this package, it is addressed
to a hostname this installation actually serves, and it is newer than what is installed.
Anything else is refused without further explanation, and a notification can never be
replayed twice.

The regular check of whether a feature is unlocked is performed locally against the
installed, signed licence data — it does not contact the licensing service on every
action. If the licensing service is temporarily unreachable during a refresh, the
currently installed licence remains unchanged; there is no grace period beyond the signed
expiry date and — where the licence carries one — its own signed re-check deadline,
because both of those are part of the licence data itself. If the licensing service
explicitly rejects a key during a request, the installed licence is removed.

Exchanged data is authenticated and protected against tampering; the licence data itself
is stored outside the public web root.

## Storage location

The activated licence and its accompanying management data are stored outside the
public web root under `var/file_inspector/`. In a multi-server deployment, this
directory must be located on shared storage so that every node sees the same licence
state.
