# Gruppenweiter yEnc-Index für alt.binaries.u4e

`php artisan nntmux:yenc-index --limit=512 --mib=512` untersucht einen Abschnitt des bereits erfassten Gruppenbereichs. Der Befehl verlangt den strengen DE-Modus. `--report` gleicht den Index ohne NNTP-Zugriff mit den aktuell wartenden Dateien ab. Es werden keine Releases erstellt und keine Teile in die produktive Datenbank übernommen.

## Betrieb

Die SQLite-Datei liegt unter `storage/app/private/yenc-index/u4e-v1.sqlite` im persistenten Storage-Volume. Ein Dateischloss verhindert parallele Läufe. Der Index enthält Artikelnummern, Hashwerte von Message-ID und Dateikennung, Positionen, Größen und Prüfsummen. Er speichert keine Artikelinhalte. Frühere Diagnosen haben ihre Metadaten nicht gespeichert. Der erste Indexlauf muss die betreffenden Artikel daher erneut lesen.

Der erste Durchgang beginnt bis zu 128 Nummern oberhalb des jüngsten wartenden Segments und arbeitet abwärts. Weitere Aufrufe setzen an der gespeicherten Position fort, nach Erreichen der Untergrenze am aktuellen oberen Gruppenende. Ein Lauf untersucht höchstens 512 Fenster à 512 Nummern. Die Obergrenzen gelten für neue BODY-Versuche und das geschätzte Übertragungsvolumen anhand der gemeldeten Artikelgröße. Pro Artikel werden bis zu 4 MiB gemeldete Größe zugelassen. Tatsächlicher Datenverkehr kann wegen Protokollaufwand und Größenabweichungen höher liegen. Ein leerer oder unvollständiger Überblick ist kein Nachweis fehlender Artikel.

Bereits gespeicherte Message-IDs werden übersprungen, auch bei unbrauchbaren Rahmen. Fehlgeschlagene BODY-Abrufe bleiben für einen späteren Durchgang offen. Fünf aufeinanderfolgende Fehler stoppen den Lauf. Die Artikelnummern gehören zum gewählten Anbieter. Bei einem Anbieterwechsel sollte ein neuer Index mit eigenem Dateinamen verwendet werden.

## Auswertung

- `pending_parts` zählt indexierte Segmente mit Bezug zu aktuell wartenden Dateien. Ohne diese Überlappung ist keine Aussage über die Lücken möglich.
- `counterless_parts` zählt gültige Segmente, die beim Abruf im lokalen Nummernfenster fehlten und keinen erkennbaren Betreffzähler hatten. Die ursprüngliche Ursache ihres Fehlens bleibt offen.
- `adjacent_hints` zählt passende Übergänge zwischen gespeicherten und zählerlosen Teilen. Das ist noch kein vollständiger Nachweis.
- `conflicts` erfasst doppelte Positionen, Überschneidungen, widersprüchliche Zähler, verschiedene lokale Dateizuordnungen und falsche Gesamtprüfsummen.
- `partial` bedeutet unvollständig. `coverage_only` bedeutet lückenlos ohne Gesamtprüfsumme.
- `verified_files` verlangt vollständige Bytebereiche und eine gültige Gesamt-CRC32. Diese wird in Segmentreihenfolge aus den geprüften Teil-CRCs kombiniert. Dateiname und Größe dienen als gemeinsamer Schlüssel unabhängig von Betreff, Absender und Abstand der Artikel.
- `pending_inconclusive` bedeutet, dass nicht alle lokal gespeicherten Positionen der betreffenden Datei im geprüften Satz nachgewiesen wurden.
- `verified_pending_files` zählt vollständig geprüfte Dateien, die genau einer wartenden Datei zugeordnet werden können und mindestens einen zusätzlichen zählerlosen Teil enthalten. `verified_counterless_slots` zählt diese zusätzlichen Positionen.

Die Zähler beschreiben den bisherigen Suchbereich. Spätere Konflikte können frühere Treffer entkräften. Auch eine passende CRC32 ist kein Nachweis für eine bestimmte Sprache oder für die Vollständigkeit des gesamten Releases. Der Inhalt bleibt von der regulären Aufnahme getrennt.
