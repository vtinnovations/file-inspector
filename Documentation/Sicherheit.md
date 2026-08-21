# Sicherheitsmodell

[English version](Security.en.md) · [Zurück zum README](../README.md)

Dieses Dokument beschreibt das Sicherheitsmodell von File Inspector auf einer für
Administratorinnen und Administratoren angemessenen Ebene. Es erklärt, welche Schutzmaßnahmen
bestehen und unter welchen Bedingungen — nicht, wie sie im Code umgesetzt sind.

## Zugriff und Berechtigungen

File Inspector ist ausschließlich über das Contao-Backend unter **System › File
Inspector** erreichbar und unterliegt damit der regulären Backend-Authentifizierung und
den Berechtigungen des Backend-Benutzers. Jede schreibende Aktion (Löschen, Export,
Minifizieren, Bildkonvertierung, Einstellungen speichern) prüft ein gültiges
Anfrage-Token, bevor sie ausgeführt wird.

## Lizenz- und Funktionsfreigabe

Jede geschützte Funktion prüft ihre eigene Freigabe serverseitig, unabhängig von der
Benutzeroberfläche — die Oberfläche blendet nicht freigeschaltete Funktionen zwar aus,
das ist jedoch reine Bequemlichkeit; die eigentliche Durchsetzung erfolgt an der
jeweiligen Stelle im Code selbst, auch bei direkten Aufrufen. Details zum Lizenzmodell
stehen in der [Lizenzierung](Lizenzierung.md).

## Pfad- und Dateisystemschutz

Jeder von der Oberfläche übermittelte Dateipfad wird vor jeder Dateisystemänderung
geprüft: Er muss sich nachweislich innerhalb des konfigurierten Upload-Verzeichnisses
befinden, darf keine Verzeichnis-Traversierung (`..`) enthalten, darf kein symbolischer
Link sein, und es muss sich um eine reguläre Datei handeln. Diese Prüfung wird unmittelbar
vor jeder einzelnen Dateioperation erneut durchgeführt — nicht nur einmal zu Beginn eines
Vorgangs — als zusätzliche Absicherung, falls sich der Zustand der Datei zwischen Anfrage
und Ausführung geändert hat. Ein einzelner Vorgang ist zusätzlich auf eine feste Höchstzahl
an Dateien begrenzt.

## Sicheres Löschverhalten

Dateien werden beim Löschen nicht unwiderruflich entfernt, sondern in den Papierkorb
verschoben; das zugehörige Contao-Dateiverwaltungs-Datenbankfeld wird erst danach entfernt.
Jede Löschung wird in einer eigenen Protokolldatei nachvollziehbar dokumentiert
(siehe „Protokollierung“ unten). Eine Wiederherstellung aus dem Papierkorb stellt die
ursprüngliche Datei mit ihrer ursprünglichen internen Kennung wieder her, sodass
bestehende Inhaltselemente weiterhin korrekt darauf verweisen.

Der ZIP-Export und die anschließende Löschung sind bewusst in getrennte Anfragen
aufgeteilt, sodass ein heruntergeladenes Archiv niemals ungewollt mit einer bereits
erfolgten Löschung verknüpft ist.

## Externe Kommunikation

Externe Serverkommunikation findet ausschließlich über vertrauenswürdige,
zertifikatsgeprüfte HTTPS-Verbindungen mit dem Lizenzdienst unter v-t.one statt und
geht ausschließlich vom Server aus, niemals aus dem Browser. Details stehen in der
[Lizenzierung](Lizenzierung.md).

## Protokollierung und Schwärzung vertraulicher Daten

Betriebsprotokolle (z. B. das Lösch-Protokoll unter
`var/log/file_inspector/deletions.log`, das Minify-Protokoll und das Protokoll der
Bildoptimierung) enthalten Vorgang, Ergebnis, Zeitstempel und die betroffenen Pfade —
keine Lizenzschlüssel, keine Authentifizierungsdaten und keine sonstigen vertraulichen
Inhalte. Die Trennung zwischen Betriebsprotokoll und vertraulichen Daten ist Teil der
automatisierten Testabdeckung des Projekts.

## Bekannte Grenzen

Ein Scan ist ein starkes Indiz, kein Beweis. „Keine Referenz gefunden“ bedeutet, dass in
den durchsuchten Quellen keine Referenz erkannt wurde — nicht, dass eine Datei
garantiert an keiner Stelle mehr verwendet wird. Referenzen, die ausschließlich zur
Laufzeit dynamisch aus Zeichenketten zusammengesetzt werden, in externen Systemen liegen
oder von Drittanbieter-Erweiterungen erzeugt werden, die nicht durchsucht werden, können
unentdeckt bleiben. Genau dafür existiert der Status **Unsicher**. Vor dem endgültigen
Löschen sollte das Ergebnis daher stets geprüft werden; der eingebaute Export-Workflow
unterstützt dies als Standardweg.

Dieses Dokument beschreibt keine absolute Unangreifbarkeit des Lizenz- oder
Sicherheitsmodells — es beschreibt die tatsächlich vorhandenen, verifizierten
Schutzmaßnahmen.
