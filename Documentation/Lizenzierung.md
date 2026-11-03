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
| **Update Licence** | Fragt den Status der hinterlegten Lizenz erneut ab (z. B. nach einer Verlängerung oder einem Tarifwechsel). Der Status wird zusätzlich automatisch erneut geprüft, ohne dass jemand etwas anklicken muss: der Lizenzdatensatz enthält seine eigene Prüffrist (standardmäßig 24 Stunden nach der letzten Prüfung), und sowohl das Backend-Modul als auch der Contao-Cron handeln danach. |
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

### Umzug einer Lizenz auf eine andere Domain

Wird eine Domain bei v-t.one freigegeben oder eine Lizenz von einer Website auf eine
andere umgezogen, wirkt das auf der abgebenden Website unmittelbar — sie läuft nicht bis
zum Ablauf der Lizenz weiter:

1. Der Lizenzdienst benachrichtigt die betroffene Installation, sobald die Änderung
   vorgenommen wird, und diese Installation sperrt ihre Funktionen sofort. Die
   Benachrichtigung ist signiert; eine Installation kann ausschließlich durch etwas
   deaktiviert werden, das sie kryptografisch als von v-t.one stammend geprüft hat.
2. Die Deaktivierung wird dauerhaft festgehalten. Das Zurückspielen einer älteren
   Lizenzdatei aus einem Backup schaltet die Funktionen nicht wieder frei — das kann nur
   eine neuere, von v-t.one ausgestellte Lizenz.
3. Ist die Installation in diesem Moment nicht erreichbar (offline, geänderte DNS, eine
   Firewall), greift anschließend ihre eigene planmäßige Nachprüfung. Damit das zuverlässig
   geschieht, muss auf dieser Installation der Contao-Cron laufen.

Welche Domains die Lizenz nach der Änderung abdeckt, zeigt der Einstellungsbereich an —
so ist erkennbar, wohin die Lizenz umgezogen ist.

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
| Lizenz für diese Installation entzogen | v-t.one hat der Installation die Lizenz entzogen — in der Regel, weil die Domain freigegeben oder die Lizenz auf eine andere Website umgezogen wurde. Die nun abgedeckten Domains stehen unterhalb des Status. |
| Lizenz muss erneut geprüft werden | Die Lizenz enthält eine Prüffrist, deren Kulanzzeitraum ohne erfolgreiche Prüfung verstrichen ist; ihr Inhalt kann damit nicht mehr als aktuell gelten. „Update Licence“ wählen. |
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

Der Lizenzdienst kann diese Installation außerdem über eine Änderung benachrichtigen —
eine Verlängerung, einen geänderten Domainbestand oder einen Entzug — anstatt darauf zu
warten, gefragt zu werden. Eine solche Benachrichtigung wird nur akzeptiert, wenn ihre
Signatur, ihre Integritätshülle und der darin enthaltene Lizenzdatensatz sämtlich gegen
das mit diesem Paket ausgelieferte Prüfmaterial verifizieren, sie an einen Hostnamen
gerichtet ist, den diese Installation tatsächlich ausliefert, und sie neuer ist als das
Hinterlegte. Alles andere wird ohne weitere Erläuterung abgewiesen, und eine
Benachrichtigung kann nie zweimal angewendet werden.

Die reguläre Prüfung, ob eine Funktion freigeschaltet ist, erfolgt lokal anhand der
hinterlegten, signierten Lizenzdaten — ohne bei jeder Aktion erneut den Lizenzdienst zu
kontaktieren. Ist der Lizenzdienst bei einer Aktualisierung vorübergehend nicht
erreichbar, bleibt die zuletzt aktivierte Lizenz unverändert bestehen; es gibt keine
Kulanzfrist über das signierte Ablaufdatum und — sofern die Lizenz eine enthält — ihre
eigene signierte Prüffrist hinaus, weil beides Teil der Lizenzdaten selbst ist. Lehnt der
Lizenzdienst einen Schlüssel bei einer Anfrage ausdrücklich ab, wird die hinterlegte
Lizenz entfernt.

Ausgetauschte Daten sind authentifiziert und gegen Veränderung geschützt; die
Lizenzdaten selbst werden außerhalb des öffentlichen Web-Roots abgelegt.

## Speicherort

Die aktivierte Lizenz und die zugehörigen Verwaltungsdaten liegen außerhalb des
öffentlichen Web-Roots unter `var/file_inspector/`. Bei einem Mehr-Server-Betrieb muss
dieses Verzeichnis auf gemeinsam genutztem Speicher liegen, damit alle Knoten denselben
Lizenzstatus sehen.
