# Lizenzierung

[English version](Licensing.en.md) · [Zurück zum README](../README.md)

File Inspector ist ein kommerziell lizenziertes Bundle. Der Quellcode steht unter der
LGPL-3.0-or-later ([`LICENSE`](../LICENSE)), die Nutzung der Funktionen ist jedoch an eine
aktivierte Lizenz gebunden — auch die kostenlose Stufe erfordert einen aktivierten
Lizenzschlüssel.

## Verwaltungsoberfläche

Es gibt genau eine administrative Oberfläche für die Lizenz: **Contao → Einstellungen →
File Inspector Licence management**. Innerhalb des Backend-Moduls selbst gibt es keine
Lizenzseite; die Navigation verlinkt von dort lediglich auf diesen Einstellungsbereich.

Drei Aktionen stehen zur Verfügung:

| Aktion | Beschreibung |
|---|---|
| **Verify and Activate Licence** | Prüft einen neu eingegebenen Lizenzschlüssel beim Lizenzdienst und aktiviert ihn bei Erfolg. |
| **Update Licence** | Fragt den Status der hinterlegten Lizenz erneut ab (z. B. nach einer Verlängerung oder einem Tarifwechsel). Zusätzlich wird der Status automatisch im Hintergrund geprüft, wenn seit der letzten Prüfung mehr als 24 Stunden vergangen sind. |
| **Remove Licence** | Entfernt die hinterlegte Lizenz von dieser Installation. |

Bei aktiver Lizenz zeigt der Einstellungsbereich den Status, den hinterlegten Schlüssel
(maskiert), das Paket, das Gültigkeitsdatum „von“ und „bis“ (oder „unbegrenzt“ bei einer
Lifetime-Lizenz) sowie den Zeitpunkt der letzten Prüfung. Ist auf dieser Installation
keine Domain konfiguriert, weist der Bereich zusätzlich ausdrücklich darauf hin, da in
diesem Fall keine Lizenz aktiviert werden kann.

## Domainbindung

Eine Lizenz ist an exakte Hostnamen gebunden, die aus der Domain-Einstellung der
Root-Seiten dieser Installation stammen. `example.com` und `www.example.com` gelten als
unterschiedliche Domains — eine Lizenz, die an eine der beiden gebunden ist, deckt die
andere nicht automatisch mit ab. Eine Installation, die auf keiner Root-Seite eine Domain
hinterlegt hat, kann keine Lizenz aktivieren; der Einstellungsbereich weist in diesem Fall
konkret darauf hin.

## Tatsächliche Lizenzzustände

Die folgenden Zustände werden in der Oberfläche verwendet und entsprechen dem
tatsächlichen Verhalten der Implementierung:

| Zustand | Bedeutung |
|---|---|
| Keine aktive Lizenz | Es ist kein gültiger Lizenzdatensatz hinterlegt. |
| Kostenlose Lizenz aktiv | Eine gültige Lizenz der kostenlosen Stufe ist aktiv. |
| Pro-Lizenz aktiv | Eine gültige Lizenz der bezahlten Stufe ist aktiv; alle Funktionen sind freigeschaltet. |
| Lizenz abgelaufen | Die hinterlegte Lizenz ist zeitlich abgelaufen. |
| Aktualisierung erforderlich | Die Lizenz ist echt, stammt aber aus einer älteren Fassung des Lizenzformats und muss über „Update Licence“ erneuert werden. |
| Domain nicht zugeordnet | Die Lizenz ist an keine der auf dieser Installation konfigurierten Domains gebunden. |
| Keine Domain konfiguriert | Für diese Installation ist auf keiner Root-Seite eine Domain hinterlegt. |
| Prüfung nicht möglich | Diese Programmversion enthält kein gültiges Prüfmaterial (z. B. bei einer beschädigten Installation). |
| Pro-Lizenz abgelaufen — kostenlose Funktionen aktiv | Eine bezahlte Lizenz ist zeitlich abgelaufen, erlaubt aber ausdrücklich die Rückstufung auf die kostenlose Stufe. |
| Lizenz ungültig | Der hinterlegte Lizenzdatensatz ist beschädigt, wurde nicht für dieses Produkt ausgestellt oder ist noch nicht gültig. |

Eine bezahlte Lizenz, die abläuft, wird — lokal, anhand desselben bereits hinterlegten
signierten Lizenzdatensatzes — nur dann auf die kostenlose Stufe zurückgestuft, wenn die
jeweilige Lizenz dies ausdrücklich vorsieht; andernfalls bleibt der zuvor beschriebene
Zustand „Lizenz abgelaufen“ bestehen. Das System erfindet niemals einen Zustand, einen
Funktionsumfang oder eine Lizenz, die über die tatsächlich vom Lizenzdienst signierten
Daten dieses Datensatzes hinausgeht.

## Was durch eine Lizenz freigeschaltet wird

| Funktion | Kostenlose Stufe | Pro-Stufe |
|---|---|---|
| Normal Scan | Verfügbar | Verfügbar |
| Papierkorb / Wiederherstellung | Verfügbar | Verfügbar |
| Deep Scan | Nicht verfügbar | Verfügbar |
| Asynchrone Hintergrund-Scans | Nicht verfügbar (Normal Scan läuft synchron ohne Fortschrittsanzeige) | Verfügbar |
| Export & Löschen | Nicht verfügbar | Verfügbar |
| Ignorierregeln verwalten | Nicht verfügbar | Verfügbar |
| Scan-Verlauf ansehen | Verfügbar | Verfügbar |
| Scan-Verlauf löschen / Aufbewahrungsrichtlinie | Nicht verfügbar | Verfügbar |
| Minifizieren (CSS/JS) | Nicht verfügbar | Verfügbar |
| Bilder optimieren | Nicht verfügbar | Verfügbar |

Jede geschützte Aktion prüft ihre eigene Berechtigung an ihrer eigenen Stelle im Code —
die Prüfung gilt also auch dann, wenn eine Aktion direkt aufgerufen wird, ohne den
regulären Weg über die Backend-Oberfläche zu nehmen. Die Papierkorb-Wiederherstellung ist
absichtlich nicht an eine Lizenz gebunden: Eigene, bereits gelöschte Dateien müssen immer
wiederhergestellt werden können, unabhängig vom Lizenzstatus.

## Externe Kommunikation

Während des normalen Betriebs kontaktiert das Bundle bei bestimmten
lizenzbezogenen Vorgängen (Aktivierung, manuelle und automatische Aktualisierung) den
Lizenzdienst unter v-t.one über eine vertrauenswürdige HTTPS-Verbindung. Anfragen gehen
ausschließlich vom Server aus — niemals aus dem Browser der Redakteurin oder des
Redakteurs. Der Lizenzschlüssel und weiteres Authentifizierungsmaterial erscheinen nicht
in Browser-Ausgaben oder in den regulären Protokolldateien.

Die reguläre Prüfung, ob eine Funktion freigeschaltet ist, erfolgt lokal anhand der
hinterlegten, signierten Lizenzdaten — ohne bei jeder Aktion erneut den Lizenzdienst zu
kontaktieren. Ist der Lizenzdienst bei einer Aktualisierung vorübergehend nicht
erreichbar, bleibt die zuletzt aktivierte Lizenz unverändert bestehen; es gibt keine Kulanzfrist über das
signierte Ablaufdatum hinaus, weil die Lizenz ihr eigenes Ablaufdatum bereits enthält.
Lehnt der Lizenzdienst einen Schlüssel bei einer Anfrage ausdrücklich ab, wird die
hinterlegte Lizenz entfernt.

Ausgetauschte Daten sind authentifiziert und gegen Veränderung geschützt; die
Lizenzdaten selbst werden außerhalb des öffentlichen Web-Roots abgelegt.

## Speicherort

Die aktivierte Lizenz und die zugehörigen Verwaltungsdaten liegen außerhalb des
öffentlichen Web-Roots unter `var/file_inspector/`. Bei einem Mehr-Server-Betrieb muss
dieses Verzeichnis auf gemeinsam genutztem Speicher liegen, damit alle Knoten denselben
Lizenzstatus sehen.
