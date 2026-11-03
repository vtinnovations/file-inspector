# File Inspector — Architektur

[English version](Architecture.en.md) · [Zurück zum README](../README.md)

Dieses Dokument richtet sich an Entwicklerinnen und Entwickler, die File Inspector
erweitern oder seine Funktionsweise im Detail nachvollziehen möchten. Es beschreibt den
Scan-Mechanismus, die Datenmodelle und die Erweiterungspunkte des Bundles.

Lizenz- und Berechtigungsinterna sind hier bewusst nicht beschrieben — siehe
[Lizenzierung](Lizenzierung.md) für die administratorseitige Sicht und
[Sicherheitsmodell](Sicherheit.md) für das allgemeine Schutzkonzept.

**Paket:** `vtinnovations/file-inspector`
**Namespace:** `Vtinnovations\FileInspector\`
**Quellcode-Lizenz:** LGPL-3.0-or-later (kommerzielles Bundle mit Berechtigungsprüfung)
**Voraussetzungen:** PHP 8.2+, Contao 5.3+, Doctrine DBAL 3.6/4.0, Symfony 6.4/7.0

---

## Inhalt

1. [Zweck](#1-zweck)
2. [Voraussetzungen und Installation](#2-voraussetzungen-und-installation)
3. [Architekturüberblick](#3-architekturüberblick)
4. [Scan-Modi](#4-scan-modi)
5. [Scan-Pipeline — Normal Scan](#5-scan-pipeline--normal-scan)
6. [Scan-Pipeline — Deep Scan](#6-scan-pipeline--deep-scan)
7. [Asynchrone Ausführung (AJAX-Jobs)](#7-asynchrone-ausführung-ajax-jobs)
8. [Dateistatus-Klassifikation](#8-dateistatus-klassifikation)
9. [Unsicherheitsanalyse](#9-unsicherheitsanalyse)
10. [CSS-Abhängigkeitsauflösung](#10-css-abhängigkeitsauflösung)
11. [Ignorierregeln](#11-ignorierregeln)
12. [Bereinigung & Export-Löschen-Workflow](#12-bereinigung--export-löschen-workflow)
13. [File Usage Explorer & Evidence Viewer](#13-file-usage-explorer--evidence-viewer)
14. [Scan-Verlauf & Aufbewahrung](#14-scan-verlauf--aufbewahrung)
15. [Minifizieren (CSS/JS)](#15-minifizieren-cssjs)
16. [Bildoptimierung](#16-bildoptimierung)
17. [Erweiterung des Bundles](#17-erweiterung-des-bundles)
18. [Datenbankschema](#18-datenbankschema)
19. [Laufzeitverzeichnisse](#19-laufzeitverzeichnisse)
20. [Datentransferobjekte (DTOs)](#20-datentransferobjekte-dtos)
21. [Tests](#21-tests)

---

## 1. Zweck

File Inspector durchsucht das Contao-Upload-Verzeichnis (`/files`) und klassifiziert
jede Datei in einen von drei Zuständen:

| Status | Bedeutung |
|---|---|
| `REFERENCED` | Mindestens eine bestätigte Referenz in Datenbank oder Quellcode gefunden |
| `UNCERTAIN` | Keine bestätigte Referenz, aber der Dateiname taucht in einem dynamischen oder mehrdeutigen Kontext im Quellcode auf |
| `NO_REFERENCES_FOUND` | Keinerlei Referenz gefunden — primärer Kandidat zum Löschen |

Die Ergebnisse werden im Contao-Backend unter **System › File Inspector** dargestellt.
Die Scan-Pipeline arbeitet, wo immer möglich, mit PHP-Generatoren und
spaltenweisem Doctrine-DBAL-Streaming, sodass der Speicherverbrauch auch bei großen
Installationen konstant bleibt; Deep Scan ist der einzige Modus, der die vollständige
Upload-Liste für seine zweistufige Klassifikation im Speicher puffern muss (siehe §6).

---

## 2. Voraussetzungen und Installation

### Systemvoraussetzungen

- PHP 8.2+
- Contao 5.3+
- Doctrine DBAL 3.6+ oder 4.0+
- Symfony 6.4+ oder 7.0+
- PHP-Erweiterung `sodium` (für die Prüfung signierter Lizenzdaten)
- PHP-Erweiterung `curl` (für die gesicherte Kommunikation mit dem Lizenzdienst)
- PHP-Erweiterung `zip` (nur für den Export & Löschen-Workflow erforderlich)

### Composer-Installation

```bash
composer require vtinnovations/file-inspector
```

`Vtinnovations\FileInspector\ContaoManager\Plugin` registriert das Bundle
(`BundlePluginInterface`, geladen nach `ContaoCoreBundle`) sowie seine einzige eigene
HTTP-Route (`RoutingPluginInterface`, lädt `config/routes.yaml`) automatisch beim
Contao Manager.

### Migrationen nach der Installation

Nach der Installation die Contao-Datenbankaktualisierung ausführen (bzw. `contao:migrate`):

```bash
php bin/console contao:migrate
```

Enthaltene Migrationsklassen:

| Klasse | Wirkung |
|---|---|
| `Migration\CreateScanTablesMigration` | Erstellt die Übersichtstabelle `tl_fi_scan` |
| `Migration\AddScanMetadataColumnsMigration` | Ergänzt `skipped_source_files`, `skipped_source_bytes`, `metadata_json` in `tl_fi_scan` |
| `Migration\CreateBinTableMigration` | Erstellt die Papierkorb-Tabelle `tl_fi_bin` |
| Lizenz-Zustandsmigration | Überführt historische Lizenz-Ablagedateien in das aktuelle Speicherformat (siehe [Lizenzierung](Lizenzierung.md)) |

Alle Migrationen sind idempotent (`shouldRun()` prüft den aktuellen Zustand) und
können gefahrlos erneut ausgeführt werden.

---

## 3. Architekturüberblick

```
┌─────────────────────────────────────────────────────────────────────────┐
│  Contao-Backend (BE_MOD / Systemgruppe)                                  │
│  FileInspectorModule  ◄──── alle HTTP-Aktionen (AJAX + volle Seite)      │
└──────────────────────────────────┬──────────────────────────────────────┘
                                   │
           ┌───────────────────────┼───────────────────────┐
           │                       │                       │
    ┌──────▼──────┐       ┌────────▼────────┐    ┌────────▼────────┐
    │ScanJobRunner│       │UnusedFileScanner│    │ Weitere Dienste  │
    │(asynchron)  │       │  (synchron)     │    │ Bereinigung,     │
    └──────┬──────┘       └────────┬────────┘    │ Export, Verlauf, │
           │                       │              │ Verwendung       │
           └──────────┬────────────┘              └──────────────────┘
                      │ delegiert an
           ┌──────────▼────────────┐
           │   NormalScanRunner    │   ScanMode::Normal
           │   DeepScanRunner      │   ScanMode::Deep
           └──────────┬────────────┘
                      │
     ┌────────────────┼────────────────────┐
     │                │                    │
┌────▼─────┐   ┌──────▼──────┐   ┌────────▼────────────────┐
│FileSystem│   │FileRegistry  │   │ Collectoren (getaggt)    │
│Scanner   │   │(tl_files-    │   │  DcaFileReference…       │
│durchläuft│   │ Abbildung)   │   │  ContentFileReference…   │
│/files    │   │              │   │  SourceFileReference…    │
└──────────┘   └─────────────┘   └───────────────────────────┘
```

Der synchrone Pfad (`UnusedFileScanner` → `NormalScanRunner` / `DeepScanRunner`) und der
asynchrone Pfad (`ScanJobRunner`) implementieren denselben Algorithmus zweimal: Die
synchronen Runner führen ihn in einem Durchlauf pro Anfrage aus; der Job-Runner führt die
identischen Schritte in fortsetzbaren Stapeln aus, sodass jede AJAX-Anfrage deutlich
innerhalb eines PHP-Zeitlimits bleibt (siehe §7).

### Paketstruktur

| Schicht | Rolle |
|---|---|
| `BackendModule` | HTTP-Einstiegspunkt (`FileInspectorModule`); rendert jede Backend-Ansicht über `.html5`-Templates und verteilt alle GET/POST/AJAX-Aktionen |
| `Controller` | Der eine über Symfony geroutete Controller — der anonym erreichbare Endpunkt für Lizenzaktualisierungen vom Lizenzdienst |
| `ContaoManager` | `Plugin` — registriert das Bundle und seine Routen beim Contao Manager |
| `DependencyInjection` | `FileInspectorExtension` — lädt `services.yaml` |
| `EventListener` | Rendert den Lizenzbereich unter Contao → Einstellungen und verarbeitet dessen Aktionen |
| `Cron` | `EditionUpkeepCron` — der stündliche Contao-Cron-Job, der die Lizenz erneut prüft, sobald ihre eigene signierte Frist dies vorsieht |
| `Runner` | Orchestriert einen vollständigen *synchronen* Scan (Normal oder Deep); liefert einen `ScanReport` |
| `Job` | Das *asynchrone* Gegenstück — `ScanJob` (Zustand), `ScanJobStore` (Dateipersistenz + Sperre), `ScanJobRunner` (ein Stapel pro Tick) |
| `Collector` | Liefert `FileReference`-Objekte (UUID + Beleg) aus einer Referenzquelle |
| `Scanner` | Low-Level-Regex-/Dateisystem-Werkzeuge: `FileSystemScanner`, `ContentScanner`, `UncertaintyPatternScanner` |
| `DeepScan` | Quelldatei-Iteration (`SourceFileIterator`), der Referenzindex (`ReferenceIndex`) und der CSS-Abhängigkeitsgraph (`CssDependencyExtractor`, `DependencyGraph`, `CssAssetReference`) |
| `Service` | Zustandsbehaftete Dienste: Registry, Bereinigung, Verlauf, Ignorierregeln, Minifizieren, Bildoptimierung sowie die Lizenz-/Berechtigungsverwaltung (siehe [Lizenzierung](Lizenzierung.md)) |
| `Repository` | Persistiert und liest den Scan-Verlauf (`ScanRepository`) sowie lizenzbezogene Ablagedaten |
| `Dto` | Unveränderliche Werteobjekte zwischen den Schichten |
| `Enum` | `FileStatus` und `ScanMode` |
| `Migration` | Doctrine-DBAL- und Dateisystem-Zustandsmigrationen |

---

## 4. Scan-Modi

Zwei Scan-Modi stehen zur Auswahl, vor jedem Scan von der Bedienperson wählbar
(`Enum\ScanMode`).

### `ScanMode::Normal` (`normal`)

Sammelt Referenzen aus der Datenbank und aus den Templates des Projekts:

1. **DCA-Dateifelder** — jede `tl_*`-Tabellenspalte mit `inputType: fileTree` oder
   `eval.files` / `eval.filesOnly` (UUID-Werte).
2. **HTML-/Textinhaltsspalten** — Muster für Contao-Einfügemarken, HTML-Attribute
   (`src`/`href`/`data-*`), CSS-`url()`-Aufrufe und bare Upload-Pfade. Gefundene Pfade
   werden vor dem Abgleich dekodiert (HTML-Entities, Prozent-Kodierung wie `%20` oder
   `%C3%BC`); Werte in Anführungszeichen dürfen Leerzeichen enthalten.
3. **Pfade in allen übrigen Datenbankspalten** — einfache Textfelder, serialisierte und
   JSON-Werte, Dateifelder, die einen Pfad statt einer UUID enthalten, sowie Spalten ohne
   DCA. Log-, Versions- und Sitzungstabellen werden übersprungen.
4. **Templates und Projektcode** — fest eingetragene Upload-Pfade in `templates/`, `contao/`,
   `src/` und `config/` (`vendor/` nur im Deep Scan).

Referenzen auf Ordner werden auf die enthaltenen Dateien übertragen, und referenzierte
CSS-Dateien ziehen ihre `@import`-/`url()`-Abhängigkeiten nach (§10).

Kein Durchsuchen sonstiger Quelldateien. Einzeldurchlauf, Speicherverbrauch proportional zur
Belegkarte und zur Anzahl der Dateiverwaltungs-Zeilen. Auf jeder Lizenzstufe verfügbar,
einschließlich der kostenlosen.

### `ScanMode::Deep` (`deep`)

Alles aus dem Normal-Modus **plus**:

3. **Quelldatei-Referenzen** — PHP, Twig, HTML, JS, TS, CSS, SCSS, Less, JSON, YAML, XML,
   SVG über `DeepScan\ReferenceIndex` und `Collector\SourceFileReferenceCollector`.
4. **Transitive CSS-Abhängigkeiten** — löst `@import` / `@use` / `@forward` / `url()`-Ketten
   auf, sodass Dateien, die nur über eine CSS-Kaskade referenziert werden, korrekt als
   `REFERENCED` klassifiziert werden.
5. **Unsicherheitsanalyse** — Dateien ohne bestätigte Referenz, deren Basisname oder
   Teilpfad im Quellcode auftaucht, werden auf `UNCERTAIN` hochgestuft.

Deep Scan muss die vollständige Dateisystemliste für die zweistufige Klassifikation im
Speicher puffern. Steht nur auf der Pro-Stufe zur Verfügung, geprüft sowohl an der
Verteilungsgrenze des Backend-Moduls als auch erneut im Runner selbst.

---

## 5. Scan-Pipeline — Normal Scan

`NormalScanRunner::run()` führt einen **einzelnen Durchlauf** aus:

```
1. Alle Normal-Collectoren abschöpfen → Belegkarte (uuid → Belege[]) + Belegzähler (uuid → Anzahl)
2. FileRegistry laden → Pfad-zu-UUID-Abbildung
3. FileSystemScanner durchlaufen (Generator)
   Für jedes Dateisystemelement:
     • UUID aus der Pfadabbildung nachschlagen
     • Beleg aus der Belegkarte nachschlagen
     • REFERENCED oder NO_REFERENCES_FOUND zuweisen
     • ScanResult anhängen
4. Ergebnisse sortieren (zuerst NO_REFERENCES_FOUND, dann UNCERTAIN, dann REFERENCED; alphabetisch innerhalb jeder Gruppe)
5. ScanReport zurückgeben
```

Anders als bei Deep Scan wird der Dateisystem-Generator nur einmal konsumiert und niemals
vollständig in ein Array überführt — jedes Element wird innerhalb derselben
Schleifeniteration klassifiziert und verworfen.

### Normal-Collectoren

| Klasse | Tag | Was durchsucht wird |
|---|---|---|
| `DcaFileReferenceCollector` | `fi.collector.normal` | DCA-`fileTree`- / Dateifeldspalten in jeder `tl_*`-Tabelle |
| `ContentFileReferenceCollector` | `fi.collector.normal` | HTML-/Textspalten in der Datenbank (Einfügemarken, HTML-Attribute, CSS-`url()`, bare Pfade) |
| `DatabasePathReferenceCollector` | `fi.collector.normal` | Upload-Pfade in allen übrigen Textspalten aller Tabellen (Pfad als ganzer Wert, serialisierte/JSON-Werte werden entpackt); Belegtyp `db_path` |
| `TemplateFileReferenceCollector` | `fi.collector.normal` | Fest eingetragene Upload-Pfade in `templates/`, `contao/`, `src/` und `config/` |

Alle Collectoren — wie jeder andere Collector im Bundle — deduplizieren Belege anhand
ihrer Signatur (Tabelle, Spalte, Datensatz-ID, Treffertyp), sodass dieselbe Stelle nie
doppelt gezählt wird, selbst wenn zwei Regex-Familien zufällig übereinstimmen.

---

## 6. Scan-Pipeline — Deep Scan

`DeepScanRunner::run()` durchläuft **fünf aufeinanderfolgende Phasen**:

1. **Referenzen sammeln** — alle Normal- und Deep-Collectoren in die Belegkarte
   abschöpfen. Eine Obergrenze pro Datei verhindert einen Speicheranstieg bei stark
   referenzierten Dateien (z. B. einem Seitenlogo, das in tausenden Datensätzen
   verwendet wird); ein paralleler Zähler hält die tatsächliche Trefferzahl fest.
2. **Transitive CSS-Abhängigkeiten auflösen** — eine Breitensuche über den
   Abhängigkeitsgraphen. Ist Datei A referenziert und importiert sie Datei B über
   `@import`/`@use`/`@forward`/`url()`, wird B ebenfalls mit einem synthetischen Beleg in
   die Belegkarte aufgenommen.
3. **Dateisystem puffern** — die Upload-Verzeichnis-Liste wird vollständig materialisiert
   (erforderlich, weil die Klassifikation zweistufig erfolgt: zunächst direkte
   Referenzen, danach die Unsicherheitsdaten). Dies ist der dominante Speicherbedarf bei
   sehr großen Installationen (> 50.000 Upload-Dateien).
4. **Unsicherheitsanalyse** — jedes Upload-Element ohne Beleg nach Phase 1+2 wird der
   Unsicherheitsanalyse als Kandidat übergeben (siehe §9).
5. **Klassifizieren, sortieren, zurückgeben** — kombiniert Beleg- und Unsicherheitsdaten
   zu `ScanResult`-Objekten, sortiert sie und erstellt den `ScanReport`, inklusive der
   Anzahl und Gesamtgröße übersprungener Quelldateien.

### Nur in Deep Scan aktive Collectoren

| Klasse | Tag | Was durchsucht wird |
|---|---|---|
| `SourceFileReferenceCollector` | `fi.collector.deep_only` | PHP-, Twig-, JS-, CSS- und weitere Quelldateien über `DeepScan\ReferenceIndex` |

---

## 7. Asynchrone Ausführung (AJAX-Jobs)

Interaktive Scans im Backend laufen bei einer Pro-Lizenz **nicht** synchron innerhalb
einer einzelnen HTTP-Anfrage. Stattdessen kommt eine mehrstufige AJAX-Architektur zum
Einsatz, verwaltet von `ScanJobRunner` und `ScanJobStore`. Installationen mit
kostenloser Lizenz nutzen für den Normal Scan stattdessen den synchronen Pfad.

### Job-Lebenszyklus

```
Browser                         Backend
  │                                │
  │── POST ?fi_ajax=start ───────►│  Job anlegen + Sperre setzen → Job-Datei
  │◄─ {status, jobId, mode} ───────│
  │                                │
  │── GET ?fi_ajax=tick&job=ID ──►│  eine Phase / einen Stapel weiterverarbeiten
  │◄─ {phase, progress, complete} ─│  Zwischenstand speichern
  │                                │
  │  (wiederholen bis complete=true) │
  │── GET ?fi_ajax=tick ─────────►│  Abschlussphase → im Scan-Verlauf speichern
  │◄─ {complete: true, scanId} ────│  Aufbewahrungsrichtlinie anwenden
```

`GET ?fi_ajax=status` erlaubt es der Seite, das Abfragen eines laufenden Jobs nach einem
Neuladen fortzusetzen; `POST ?fi_ajax=cancel&job=ID` bricht einen laufenden Job ab und
gibt die Sperre frei. `start` und `cancel` erfordern ein gültiges Contao-CSRF-Token.

### Job-Phasen

| Phase | Was passiert |
|---|---|
| `collecting_refs` | Alle Collectoren abschöpfen, `/files` auflisten |
| `building_css` | CSS-Abhängigkeitsauflösung per Breitensuche (nur Deep Scan) |
| `scanning_files` | Upload-Elemente stapelweise klassifizieren |
| `analysing_uncertainty` | Indizes aufbauen, Quelldateien stapelweise durchsuchen (nur Deep Scan) |
| `finalising` | Sortieren, `ScanReport` erstellen, im Verlauf speichern, Aufbewahrung anwenden |
| `complete` / `failed` | Endzustände |

### Nebenläufigkeitsschutz

Eine Sperrdatei verhindert, dass zwei Scans gleichzeitig laufen; eine erneute
`start`-Anfrage wird abgelehnt, solange die Sperre besteht und nicht veraltet ist. Eine
Sperre wird nach jedem abgeschlossenen Tick erneuert, sodass ein langer Scan sie behält;
eine 30 Minuten lang unberührte Sperre (ein abgebrochener Scan, z. B. ein geschlossener
Tab) gilt als veraltet und wird automatisch freigegeben. Lösch- und
Wiederherstellungsaufträge verwenden eigene Sperren nach derselben Regel. Job-Dateien
werden nach 2 Stunden automatisch bereinigt.

### Job-Serialisierung

Der Job-Zustand überdauert HTTP-Anfragegrenzen als JSON-Datei unter
`var/fi_scan_jobs/{jobId}.json`, unter exklusiver Dateisperre geschrieben.

---

## 8. Dateistatus-Klassifikation

Definiert in `Enum\FileStatus`:

| Fall | Wert | Bedeutung |
|---|---|---|
| `Referenced` | `REFERENCED` | Bestätigte Referenz vorhanden |
| `Uncertain` | `UNCERTAIN` | Dynamische/mehrdeutige Referenz im Quellcode |
| `NoReferencesFound` | `NO_REFERENCES_FOUND` | Keine Referenz erkannt |

**Wichtig:** `NO_REFERENCES_FOUND` bedeutet, dass in den durchsuchten Quellen keine
UUID-Referenz gefunden wurde — nicht, dass eine Datei garantiert unbenutzt ist. Vor dem
Löschen immer prüfen.

---

## 9. Unsicherheitsanalyse

**Eingabe:** die UUIDs aller Upload-Dateien ohne bestätigten Beleg nach den ersten
Sammelphasen.

**Schritt 1 — Indizes aufbauen:** ein Index von Basisname → Kandidaten-UUIDs, sowie ein
Index von Teilpfad → UUID.

**Schritt 2 — Quelldateien durchlaufen:** für jede Quelldatei werden zeichenkettenartige
Treffer erkannt und nach vier Typen klassifiziert:

| Typ | Erklärung |
|---|---|
| `bare_filename` | Der Dateiname erscheint als eigenständiges Zeichenkettenliteral im Quellcode |
| `partial_path` | Ein Teilpfad, der auf den Dateinamen endet, erscheint ohne das Upload-Verzeichnis-Präfix |
| `dynamic_construction` | Der Dateiname erscheint neben einem Verkettungs- oder Interpolationsoperator |
| `ambiguous_match` | Mehrere Dateien teilen sich denselben Basisnamen; es ist nicht bestimmbar, welche referenziert wird |

Quelldateien werden dabei genau einmal durchsucht, unabhängig von der Anzahl der
Kandidaten. Datenbank-Textfelder werden für die Unsicherheitsanalyse nicht erneut
durchsucht — eine bekannte, bewusste Einschränkung.

Quelldateien, die größer als ein konfigurierbares Limit sind (Standard: 5 MiB), werden
übersprungen; Anzahl und Gesamtgröße der übersprungenen Dateien erscheinen im Scan-Bericht.

---

## 10. CSS-Abhängigkeitsauflösung

Eine CSS-Datei kann andere CSS-/SCSS-Dateien im Upload-Verzeichnis über `@import`
einbinden. Ist die einbindende Datei referenziert, die eingebundene Teildatei aber
nirgendwo sonst direkt referenziert, würde sie sonst fälschlich als
`NO_REFERENCES_FOUND` eingestuft.

Erkannt werden vier Referenzarten in Prioritätsreihenfolge: `@import`, SCSS `@use`, SCSS
`@forward`, sowie `url()`. Externe URLs, Data-URIs, reine Sprunganker und SCSS-eigene
Module werden übersprungen. Relative Pfade werden gegen das Verzeichnis der CSS-Datei
selbst aufgelöst, absolute Pfade gegen die Wurzel der Installation.

Ein Abhängigkeitsgraph wird einmalig über alle CSS-/SCSS-/Less-Dateien im
Upload-Verzeichnis aufgebaut (bereits minifizierte `*.min.css`-Dateien und Dateien über
512 KiB werden übersprungen, da kompilierte Bundles ihre Importe bereits eingebettet
haben). Eine Breitensuche ausgehend von jeder bereits referenzierten CSS-/SCSS-/
Less-Datei markiert alle transitiv erreichbaren Abhängigkeiten als referenziert.

Ein Stylesheet, auf das nichts verweist, das aber Dateien aus dem Upload-Verzeichnis lädt,
könnte trotzdem auf einem Weg geladen werden, den kein Collector sieht (z. B. aus einem
Bundle). Es gilt deshalb weder als verwendet noch als unbenutzt: Es selbst und jede Datei,
die *nur* darüber erreichbar ist, werden in beiden Scan-Modi als `UNCERTAIN` eingestuft
(Gründe `unreferenced_stylesheet` und `via_unreferenced_stylesheet`) und so vor dem
Löschen geprüft.

---

## 11. Ignorierregeln

Konfigurierbar über die Backend-Seite **Ignorierregeln** (Pro-Stufe).

**Ignorierte Ordner** — Ordnerregeln, Groß-/Kleinschreibung egal. Ein einfacher Name
(`archive`, `alte Bilder`) überspringt jeden Ordner dieses Namens in jeder Tiefe:
`files/archive/alt.jpg` und `files/2024/Archive/a.jpg` werden beide übersprungen, wenn
`archive` in der Liste steht. Ein Pfad (`Bilder/Archiv`) überspringt genau diesen Ordner
unterhalb der Upload-Wurzel. Standard: `archive`, `backup`, `import`, `old`, `legacy`.

**Ignorierte Dateiendungen** — Endungen ohne führenden Punkt, Groß-/Kleinschreibung egal.
Eine Regel mit Punkt (`tar.gz`) wird mit entsprechend vielen Namensteilen am Ende
verglichen. Standard: `php`, `phar`, `phtml`.

Glob-Muster (`*`, `?`, `[…]`) gelten je Ordnername und je Endung; reguläre Ausdrücke werden
nicht unterstützt. Eingaben werden vor dem Speichern normalisiert (ein eingetipptes
`files/`-Präfix, führende oder abschließende Schrägstriche und führende Punkte werden
entfernt) und validiert (`..`-Segmente und Steuerzeichen werden abgelehnt; Ordnerregeln
dürfen Leerzeichen und Umlaute enthalten).

Ignorierte Dateien werden aus jedem Scan-Modus und jedem Ergebnis vollständig
ausgeschlossen — sie werden nicht einmal als Ergebnis erfasst.

---

## 12. Bereinigung & Export-Löschen-Workflow

### Sicherheitsgarantien

Jeder über die Oberfläche übermittelte Pfad wird vor jeder Dateisystemänderung geprüft
(Pfad-Eingrenzung auf das Upload-Verzeichnis, Ablehnung von Traversierung und
symbolischen Links, Typprüfung, feste Höchstzahl an Dateien pro Vorgang). Diese Prüfungen
werden unmittelbar vor jeder einzelnen Löschoperation erneut durchgeführt.

Der vom Browser gesendete Status wird nie allein vertraut: Unmittelbar vor dem Löschen
ermittelt jeder Löschweg (direktes Löschen, Bestätigung bei Exportieren & Löschen und der
asynchrone Löschauftrag) die aktuellen Referenzen mit den Collectoren des Normal-Scans neu.
Eine ausgewählte Datei, die *jetzt* referenziert wird — weil die Ergebnisseite veraltet ist
oder die Datei nach dem Scan in Verwendung genommen wurde —, bleibt erhalten, und die
Bedienperson erfährt, wo sie verwendet wird.

### Direktes Löschen

Löschen ist ein einstufiger, nicht-destruktiver Vorgang: Dateien wandern in den
Papierkorb und können wiederhergestellt werden, daher gibt es keine zusätzliche
Bestätigungsseite. Eine bereits von der Festplatte verschwundene Datei wird als
bereits gelöscht behandelt (keine Fehlermeldung, keine Papierkorb-Ablage, da keine Bytes
zu sichern sind).

### Export & Löschen

ZIP-Download und Löschung sind **niemals** an dieselbe Anfrage gekoppelt:

1. Auswahl validieren, ZIP-Archiv erstellen (Verzeichnisstruktur bleibt erhalten),
   temporär mit Manifest (Auswahl, Anzahl, Scan-Modus) ablegen. Die Bestätigungsseite
   zeigt einen Download-Link.
2. Ein **separater** Request lädt das Archiv herunter, ohne es zu löschen.
3. Entweder ausdrückliches Bestätigen von **Jetzt löschen** — inklusive erneuter
   Validierung der Auswahl gegen das aktuelle Dateisystem — oder Abbrechen, wodurch die
   ausstehende Exportsitzung verworfen wird, ohne etwas zu löschen.

Verwaiste Exportsitzungen (z. B. durch geschlossene Browser-Tabs) werden nach einer
festen Frist automatisch bereinigt.

### Papierkorb

Gelöschte Dateien sind bis zur manuellen Bereinigung wiederherstellbar — es gibt **keinen**
automatischen Ablauf. Vor dem Entfernen wird die vollständige Contao-Dateiverwaltungs-
Zeile der Datei gesichert und die Datei selbst in den Papierkorb verschoben; erst danach
wird die Datenbankzeile entfernt.

**Warum die Sicherung wichtig ist.** Contao referenziert Dateien über ihre interne UUID,
nicht über den Pfad. Eine originalgetreue Wiederherstellung stellt exakt dieselbe UUID
und dieselben Metadaten wieder her, sodass jedes Inhaltselement, jede Galerie oder jeder
Download, der auf die Datei verwiesen hat, weiterhin funktioniert.

**Wiederherstellung und Konflikte.** Belegt bereits eine Datei den ursprünglichen Pfad,
bietet die Wiederherstellung eine Auswahl zwischen **Ersetzen** und **Überspringen** pro
Datei (mit einer „Für alle anwenden“-Option). **Ersetzen** zerstört die überschriebene
Datei nie: Sie wird samt ihrem Dateimanager-Eintrag zuerst in den Papierkorb verschoben
(markiert als „durch Wiederherstellung ersetzt“) und an ihren Platz zurückgelegt, falls die
Wiederherstellung danach fehlschlägt. Die Wiederherstellung ist absichtlich
**nicht** an die Pro-Lizenz gebunden — Nutzerinnen und Nutzer müssen ihre eigenen Dateien
immer wiederherstellen können.

---

## 13. File Usage Explorer & Evidence Viewer

Führt **keinen eigenen Scan** durch: Er liest einen zuvor gespeicherten Scan-Bericht und
stellt die bereits gesammelten Belege neu dar. Der einzige Dateisystemzugriff ist eine
einzelne Existenzprüfung für die gerade betrachtete Datei.

- **Suche** — Freitextsuche über alle Ergebnisse eines Berichts, sortiert nach
  Nutzungshäufigkeit und Pfad.
- **Detailbericht je Datei** — lädt gezielt das Ergebnis einer einzelnen Datei und
  gliedert die Belege in Datenbankreferenzen, Template-Referenzen und weitere
  Quelldatei-Referenzen (nach Sprache gruppiert).

Für Datenbankreferenzen wird zusätzlich ein sprechender Tabellenname, der Titel des
referenzierenden Datensatzes (soweit auflösbar), eine Hierarchie übergeordneter
Datensätze (z. B. Seite → Artikel → Inhaltselement) sowie ein Bearbeiten-Link zum
Backend-Datensatz ermittelt.

---

## 14. Scan-Verlauf & Aufbewahrung

### Speicherstrategie

Jeder abgeschlossene Scan erzeugt zwei Artefakte: eine Übersichtszeile in der Datenbank
(Anzahl, Modus, Bedienperson, Zeitstempel, Konfigurationsschnappschuss) sowie die
vollständigen Ergebnisse als JSON-Datei unter `var/fi_scans/{id}.json`. Diese Trennung
erlaubt eine effiziente Verlaufsliste, ohne potenziell große JSON-Dateien laden zu
müssen.

### Aufbewahrungsrichtlinie

Zwei unabhängige Grenzen gelten gleichzeitig:

1. **Feste Obergrenze** — maximal 50 gespeicherte Scans; die ältesten werden zuerst
   entfernt.
2. **Alterrichtlinie** — ein von der Bedienperson konfigurierbares Höchstalter in Tagen
   (Pro-Stufe, über die Verlaufsseite einstellbar); bei einer Neuinstallation aktiv mit
   30 Tagen und dort abschaltbar.

Der zuletzt gespeicherte Scan wird von keiner der beiden Richtlinien jemals entfernt —
so kann der Verlauf nach einer langen Pause zwischen Scans nicht vollständig leer werden.

---

## 15. Minifizieren (CSS/JS)

Listet jede CSS-/JS-Datei im Upload-Verzeichnis auf — unabhängig von ihrem
Verwendungsstatus — und minifiziert eine gewählte Auswahl direkt an ihrem ursprünglichen
Pfad. Es entsteht keine neue `.min.css`-Datei; die Originaldatei wird überschrieben.

Nur Leerzeichen- und Kommentar-Minifizierung wird durchgeführt (über
`matthiasmullie/minify`), keine Variablenumbenennung oder andere Transformationen, die
das Verhalten ändern könnten. Vor jedem Überschreiben wird eine Sicherungskopie der
Originaldatei angelegt, sodass eine fehlerhafte Minifizierung manuell rückgängig gemacht
werden kann. Eine Datei, die der Minifizierer nicht verkleinern kann, bleibt unangetastet
und wird als „übersprungen“ gezählt. Da der Minifizierer seine Eingabe nicht parst, läuft
vorher eine konservative Strukturprüfung (ausgeglichene Klammern; Strings, Kommentare,
Template-Literale und reguläre Ausdrücke werden übersprungen). Eine Datei, die fehlerhaft
aussieht, wird nicht minifiziert, und die Bedienperson erfährt, welche Datei in welcher
Zeile betroffen ist.

Das Schreiben erfolgt über eine temporäre Datei mit anschließendem atomarem Umbenennen,
sodass bei einem Abbruch während des Schreibvorgangs nie eine halb geschriebene Datei
zurückbleibt. Nach jeder erfolgreichen Minifizierung wird Contao mitgeteilt, dass sich
der Dateiinhalt geändert hat, damit der gespeicherte Prüfwert neu berechnet wird (rein
informativ — hat keinen Einfluss auf die minifizierte Datei selbst). Ein Register merkt
sich, welche Dateien bereits minifiziert wurden, damit die Übersicht ein zutreffendes
Abzeichen anzeigen kann, auch wenn sich der Dateiname dabei nicht ändert. Ein Vorgang ist
auf eine feste Höchstzahl an Dateien begrenzt. Pro-Stufe.

---

## 16. Bildoptimierung

Wandelt Bilddateien im Upload-Verzeichnis in ein Zielformat (WebP, AVIF oder ICO) um,
ohne die Ausgangsdatei zu verändern — die konvertierte Datei entsteht als neue Datei am
selben Speicherort.

Als Ausgangsformate werden JPEG, PNG, GIF, WebP, BMP und SVG unterstützt; SVG dient dabei
ausschließlich als Ausgangsformat, nicht als Ziel, da eine automatische Umwandlung eines
Rasterbilds in eine echte Vektorgrafik nicht sinnvoll möglich ist.

Die Umwandlung nutzt ausschließlich PHPs GD-Erweiterung, die von Contao ohnehin
vorausgesetzt wird, sowie optional die Imagick-Erweiterung, sofern installiert und mit
SVG-Unterstützung kompiliert — ausschließlich zum Rastern eines SVG-Ausgangsbilds vor der
eigentlichen Umwandlung. WebP- und AVIF-Unterstützung hängt davon ab, ob die jeweilige
Kodierfunktion in der GD-Erweiterung des Servers verfügbar ist; ICO-Erzeugung ist immer
verfügbar, da sie ausschließlich aus GD-gerenderten Bilddaten zusammengesetzt wird. Eine
auf dem jeweiligen Server nicht unterstützte Kombination wird in der Oberfläche mit
Begründung deaktiviert angezeigt, anstatt stillschweigend zu scheitern. Es wird zu keinem
Zeitpunkt ein externer Prozess aufgerufen. Ein Vorgang ist auf eine feste Höchstzahl an
Dateien begrenzt. Pro-Stufe.

---

## 17. Erweiterung des Bundles

### Einen neuen Referenz-Collector hinzufügen

Referenzquellen werden über getaggte Symfony-Dienste eingesammelt. Um eine neue Quelle
abzudecken (z. B. ein individuelles Bildauswahlfeld oder eine Referenz aus einer
externen Anwendung):

```php
use Vtinnovations\FileInspector\Collector\NormalCollectorInterface;
use Vtinnovations\FileInspector\Dto\FileReference;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;

final class MyCustomCollector implements NormalCollectorInterface
{
    public function collect(): iterable
    {
        yield new FileReference(
            'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx', // UUID in Kleinschreibung
            new ReferenceEvidence(
                'tl_my_table',   // Tabellenname (oder Quelldateipfad)
                'my_column',     // Spaltenname (oder 'source')
                42,              // Datensatz-ID (oder Zeilennummer)
                'matched value', // der erkannte Wert (lange Werte kürzen)
                'my_match_type', // beschreibender Treffertyp
            ),
        );
    }
}
```

`NormalCollectorInterface` implementieren, um in beiden Scan-Modi zu laufen, oder
`DeepScanCollectorInterface` für ausschließlich Deep Scan. Die automatische
Diensterkennung übernimmt die Registrierung — keine weitere Änderung nötig.

### Anpassbare Grenzwerte

Die maximale Anzahl gespeicherter Belege pro Datei, das Größenlimit für Quelldateien im
Deep Scan sowie die feste Obergrenze für den Scan-Verlauf lassen sich über die
Dienstkonfiguration der Anwendung überschreiben.

---

## 18. Datenbankschema

### `tl_fi_scan`

Keine eigene Backend-DataContainer-Definition — die Tabelle existiert lediglich, damit
Contaos Schemaaktualisierung sie nicht als verwaist behandelt.

| Spalte | Typ | Beschreibung |
|---|---|---|
| `id` | INT UNSIGNED AUTO_INCREMENT | Primärschlüssel |
| `tstamp` | INT UNSIGNED | Unix-Zeitstempel des Scan-Abschlusses |
| `mode` | VARCHAR(10) | `normal` oder `deep` |
| `status` | VARCHAR(10) | Immer `complete` für gespeicherte Datensätze |
| `operator` | VARCHAR(255) | Ausführende Bedienperson |
| `duration_ms` | INT UNSIGNED | Scan-Dauer in Millisekunden |
| `total_files` | INT UNSIGNED | Gesamtzahl gescannter Upload-Dateien |
| `referenced_count` | INT UNSIGNED | Als `REFERENCED` eingestufte Dateien |
| `uncertain_count` | INT UNSIGNED | Als `UNCERTAIN` eingestufte Dateien |
| `unreferenced_count` | INT UNSIGNED | Als `NO_REFERENCES_FOUND` eingestufte Dateien |
| `unreferenced_bytes` | BIGINT UNSIGNED | Gesamtgröße unreferenzierter Dateien |
| `skipped_source_files` | INT UNSIGNED | Übersprungene Quelldateien (nur Deep Scan) |
| `skipped_source_bytes` | BIGINT UNSIGNED | Größe übersprungener Quelldateien |
| `metadata_json` | MEDIUMTEXT | JSON-Schnappschuss der Scan-Konfiguration |

Vollständige Ergebnisse liegen separat unter `var/fi_scans/{id}.json`.

### `tl_fi_bin`

Eine Zeile pro Datei im Papierkorb: Löschzeitpunkt, Bedienperson, Löschstapel-Kennung,
ursprünglicher Scan, ursprünglicher Pfad, Dateimetadaten, die vollständige gesicherte
Contao-Dateiverwaltungs-Zeile als JSON sowie der Status (`pending`, `restored`,
`purged`).

### `tl_settings`

Nicht im Besitz dieses Bundles — es ergänzt lediglich ein virtuelles Feld zur
bestehenden Contao-Einstellungspalette für den Lizenzbereich. Die maßgebliche
Lizenzinformation liegt nicht in dieser Tabelle, sondern in der signierten Ablage
unter `var/` (siehe [Lizenzierung](Lizenzierung.md)).

---

## 19. Laufzeitverzeichnisse

Alle Laufzeitdaten liegen unterhalb des Symfony-Projektverzeichnisses:

```
var/
├── fi_scans/                  # Vollständige Scan-Ergebnisse (eine JSON-Datei je Scan)
├── fi_scan_jobs/               # Laufende asynchrone Job-Dateien
├── fi_exports/                 # Ausstehende Export-&-Löschen-Sitzungen
├── fi_bin/                     # Papierkorb: Inhalt gelöschter Dateien
├── fi_minified.json             # Register minifizierter Dateien
├── fi_settings.json             # Ignorierregeln-Konfiguration
├── fi_retention.json            # Aufbewahrungsrichtlinie für den Verlauf
├── log/file_inspector/
│   ├── deletions.log               # Lösch-Prüfprotokoll
│   ├── minify.log                  # Minifizierungs-Protokoll
│   └── image_optimization.log      # Bildoptimierungs-Protokoll
└── file_inspector/
    └── state/                      # Lizenzdaten — siehe Lizenzierung
```

---

## 20. Datentransferobjekte (DTOs)

Alle DTOs sind unveränderliche Werteobjekte in `src/Dto/`. Sie tragen keine Logik über
einfache Zugriffsmethoden, Klassifikationshilfen und Serialisierung hinaus. Die
wichtigsten:

| DTO | Beschreibung |
|---|---|
| `ScanReport` | Vollständiges Ergebnis eines Scans: Zähler, Modus, Ergebnisse, übersprungene Dateien |
| `ScanResult` | Eine Datei: Pfad, Größe, Änderungszeit, Status, UUID, Belege, Unsicherheitsgründe |
| `ReferenceEvidence` | Ein bestätigter Beleg: Tabelle, Spalte, Datensatz-ID, erkannter Wert, Treffertyp |
| `UncertaintyReason` | Ein Unsicherheitsindikator: Grundtyp, Fundstelle, Ausschnitt, Erklärung |
| `FileSystemItem` | Eine Upload-Datei: relativer/absoluter Pfad, Größe, Änderungszeit |
| `ScanRecord` | Zusammenfassende Verlaufszeile |
| `SelectionSummary` / `MinifySelectionSummary` / `ImageConversionSelectionSummary` | Validierte Dateiauswahl für Bereinigung, Minifizierung bzw. Bildkonvertierung |
| `CleanupResult` / `MinifyResult` / `ImageConversionResult` | Ergebnis des jeweiligen Vorgangs |
| `ExportManifest` | Manifest einer Exportsitzung |
| `BinEntry` | Ein Papierkorb-Eintrag |
| `RestoreResult` | Ergebnis einer Wiederherstellung |
| `FileUsageReport` | Verwendungsdetails zu einer Datei |

---

## 21. Tests

Die Tests liegen unter `tests/Unit/`, ausgeführt mit PHPUnit 10.5/11.0:

```bash
vendor/bin/phpunit
```

Die Testabdeckung umfasst die Scan-Pipeline, den Papierkorb, den Export-Workflow sowie
gezielt die sicherheitskritischen Bereiche der Lizenz- und Berechtigungsverwaltung — unter
anderem, dass keine vertraulichen Lizenzdaten in Betriebsprotokolle gelangen (siehe
[Sicherheitsmodell](Sicherheit.md)).
