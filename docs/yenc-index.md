# Gruppenweiter yEnc-Index für alt.binaries.u4e

`php artisan nntmux:yenc-index --limit=512 --mib=512` untersucht einen Abschnitt des bereits erfassten Gruppenbereichs. Der Befehl verlangt den strengen DE-Modus. `--report` gleicht den Index ohne NNTP-Zugriff mit den aktuell wartenden Dateien ab. Es werden keine Releases erstellt und keine Teile in die produktive Datenbank übernommen.

## Betrieb

### Dateiendungen und Gruppenvergleich

`.\src\scripts\Yenc-U4E.ps1 -Review '40919,58339'` prüft bis zu 32
u4e-Datei-IDs in einem Durchlauf. `-ReportOnly` beschränkt den Aufruf auf
lokale Statistiken. Die Endung stammt aus einem geprüften yEnc-Segment mit
passender Position und Segmentanzahl. Sie sagt nichts über Sprache oder
Archivinhalt aus. Der Bericht gibt keine kompletten Dateinamen aus.

Für dieselben Sammlungen prüft der Lauf bis zu 128 lokal vollständig erfasste
mehrteilige PAR2-Volumes mit PAR2 im Namen, höchstens 128 Teile und 16 MiB
dekodierte Daten pro Volume. Alle Teile müssen in Reihenfolge vorliegen.
Die Prüfung verwirft Lücken, abweichende Namen, ungültige Paketprüfsummen
und widersprüchliche Gesamtprüfsummen. Das Volume bleibt im Arbeitsspeicher.
Nur die geprüften Paketmetadaten bleiben im lokalen SQLite-Index.
Es erfolgt keine Reparatur und keine Änderung der produktiven Datenbank.

Der Vergleich zählt pro aktiver oder für Backfill markierter Hauptgruppe
die in den letzten sieben UTC-Kalendertagen einschließlich heute hinzugefügten,
noch vorhandenen Releases, die den aktuellen DE-Filter bestehen. films und
series zählen Releases, audio_de die Teilmenge mit deutscher Tonspurangabe.
rejected zählt aktuell durchgefallene Einträge. per_million ist der Ertrag
pro Million empfangener Header einschließlich Mehrfachabrufen. accept_pct ist
der Annahmeanteil der protokollierten Aufnahmeentscheidungen einschließlich
Duplikaten. Fehlende Nenner ergeben null im JSON. Die Zähler können bei
unvollständiger Redis-Historie verzerrt sein. Sie messen keine Trefferquote
gegen einen vollständigen Bestand bekannter deutscher Titel.

### Upload-Muster und PAR2

`.\src\scripts\Yenc-U4E.ps1 -Patterns` aktiviert die erweiterte Prüfung
(`--trace --patterns`). Der strenge DE-Modus bleibt Voraussetzung. Die Suche
vergleicht Message-IDs mit gleichem Textanteil und Domain bei variablen Ziffern.
Sie nutzt die gruppenweiten Stichproben, benachbarte Positionen, Zeit und Größe.
Bei mehreren bekannten Teilen wird ein Abstand oder ein Mittelpunkt geschätzt.
Bei einem einzelnen Teil prüft jeder Lauf einen weiteren Bereich abwechselnd
oberhalb und unterhalb. Pro Lauf kommen bis zu 96 zusätzliche Kandidaten in
Betracht, darunter bis zu 32 PAR2-Kandidaten. Das gemeinsame BODY-Budget gilt weiter.

Datei zeigt die interne ID, die fehlende Position (gap) und die Anzahl lokal
zugeordneter, im Index überprüfter Segmente (checked). split meldet einen
Kandidaten mit übereinstimmender yEnc-Kennung für die Lücke unter einer anderen
wartenden ID. protected setzt einen passenden Dateinamen und eine passende Größe
im geschützten Teil eines PAR2-Satzes voraus. blocks_for_gap vergleicht nur die
Zahl verschiedener geprüfter Reparaturblöcke mit den von dieser Lücke betroffenen
Blöcken. Weitere Schäden im Satz können eine Reparatur verhindern.

Die Diagnose liest vollständige Pakete innerhalb einzelner dekodierter Artikel
mit erkennbarem PAR2-Betreff. Über Artikelgrenzen verteilte Pakete bleiben offen.
Es erfolgt keine Rekonstruktion. Nur crc bestätigt eine lückenlose Zuordnung
mit Gesamtprüfsumme. Es werden keine produktiven Dateien oder NZBs geändert.
Paketformat gemäß [PAR 2.0](https://parchive.sourceforge.net/docs/specifications/parity-volume-spec/article-spec.html).

### Speicherprüfung und Einzellücken

`.\src\scripts\Yenc-U4E.ps1 -Trace` startet die Speicherprüfung.
`-HeadersOnly` beschränkt sie auf Übersichten und lokale Daten. Artisan verwendet
`--trace` und optional `--headers-only`. Die Diagnose legt keine Releases an.
Das Tageslimit ist standardmäßig aus. Pro Lauf bleiben 512 MiB BODY-Ziel und
512 Abrufversuche voreingestellt. Vier Läufe können zusammen ca. 2 GiB abrufen.

Gruppe verteilt bis zu 16 Fenster mit je 512 Nummern über den Gruppenbereich
und setzt sie beim nächsten Lauf fort. Die Muster vergleichen Betreffstruktur,
Minutenintervall und Größenklasse von 64 KiB. Ähnliche Muster beweisen keine Zugehörigkeit.

Speicher wiederholt bis zu 64 Fenster bis zur zuletzt geprüften Datei des alten
Audits. Dieser Endpunkt bleibt ab dem ersten Aufruf fest. Bei verändertem Bestand
kann die Auswahl abweichen. observations zählt Beobachtungen, unique unterschiedliche
Message-IDs. invalid_part prüft die Speicherregeln, same_group und other_group
suchen die ID über alle Nummern und Gruppen, repair_queue prüft die Reparaturtabelle.
local_slot_hint vergleicht Betreff, Absender, Position und Sollzahl mit lokal
vorhandenen Artikeln im untersuchten Bereich. repeated_slot_hint vergleicht die
fehlenden IDs untereinander. Beide Hinweise können sich mit anderen Zählern
überschneiden. unexplained bleibt ohne direkten Datenbanknachweis.

Einzelluecken untersucht bis zu 32 Dateien mit exakt einer fehlenden Position,
kleinste zuerst. Die Suche prüft bis zu 128 Nummern auf beiden Seiten der
gespeicherten Nachbarsegmente und lädt auch die bekannten Teile zur CRC-Prüfung.
one_gap_crc_verified zählt im Gesamtindex vollständig geprüfte Dateien mit genau
einer lokal fehlenden Position. Der Zähler umfasst auch Teile mit Segmentzähler.

### Gezielte Prüfung

`.\src\scripts\Yenc-U4E.ps1 -Audit` bzw. Artisan mit `--audit` untersucht pro Lauf
bis zu 32 wartende Dateien nach rotierender Datenbank-ID. Der separate Prüfstand
rückt nach der Headerabfrage weiter, auch wenn das BODY-Budget erschöpft ist.
Pro Datei werden bis zu 32 Artikelnummern auf jeder Seite des ersten gespeicherten
Artikels im Bereich abgefragt. Die Message-ID muss zur lokalen Datei passen.
Der aktuelle HeaderParser prüft die Betreffzeile und Listenregeln erneut.
Die Diagnose schreibt keine Listenstatistik und ändert die produktive Aufnahme nicht.

Der Bericht Bestand zählt alle wartenden Dateien mit gespeicherten Teilen.
single_slot zählt Dateien mit einer gespeicherten Position, one_missing Dateien
mit genau einer offenen Position. count_mismatch vergleicht den internen Zähler
mit der Zahl verschiedener Positionen. spread_over_10x zählt Dateien mit mehreren
Positionen, deren Artikelnummern mehr als das Zehnfache der Sollanzahl auseinanderliegen.
Die Kategorien können sich überschneiden.

Header zählt Beobachtungen je Fenster. overview_gaps sind fehlende Nummern in
der aktuellen Übersicht. anchor_changed zeigt eine abweichende Message-ID.
subject_rejected und list_rejected trennen die beiden Ablehnungsgründe.
accepted_absent zählt aktuell akzeptierte Header ohne lokalen Treffer im Fenster.
matching_gap und matching_gap_blocked prüfen den gleichen normalisierten Betreff,
die Sollanzahl und eine offene Position. within_10s ist in within_60s enthalten.
Pro Anker werden höchstens vier Kandidaten nach Betreff, Absender, Zeit und
Nummernabstand ausgewählt. Listenblockaden bleiben bestehen.

comparable_pairs zählt Vergleiche mit gültigen yEnc-Metadaten beider Artikel.
rejected_same_identity_gap bzw. accepted_same_identity_gap zeigen Übereinstimmungen
von Dateiname, Größe und Segmentanzahl für eine offene Position. Sie sind Hinweise.
Erst verified_pending_files bestätigt eine vollständige Datei einschließlich CRC.
Die Wiederholung mit aktuellen Regeln rekonstruiert keine historischen Logs.
Das optionale UTC-Budget gilt für BODY. XOVER bleibt separat.

Im Windows-Docker-Verzeichnis mit dem Fork unter `src` startet
`.\src\scripts\Yenc-U4E.ps1 -Workers 2 -Passes 4 -MiB 512 -DailyMiB 0`
bis zu vier aufeinanderfolgende Läufe. Der nächste Aufruf setzt den Index fort.
Es gibt keinen dauerhaft laufenden Dienst. Mit `-ReportOnly` erfolgt ein lokaler Abgleich.
Die Verbindungen zählen zusätzlich zum normalen Indexer. Bei knappen Anbieterlimits
`-Workers 1` verwenden. Der direkte Artisan-Aufruf verwendet standardmäßig eine
Verbindung und unterstützt `--workers=1` bis `--workers=4` sowie `--daily-mib=0`.

Das Tagesbudget gilt für BODY-Abrufe dieses Index seit dem Update pro UTC-Tag.
Die gemeldeten Größen werden vor jedem Parallelabruf reserviert, auch bei Fehlern.
Größere Antworten werden nachgebucht. Ein laufender Abruf kann das Budget überschreiten.
XOVER, Protokollaufwand und sonstige Dienste sind nicht enthalten.

Innerhalb jedes 512er-Fensters erhalten zitierte, exakt bekannte Dateinamen mit
wartendem Bezug Vorrang (`name_targets`), dann wartende Artikel (`pending_targets`)
und deren Umgebung bis acht Nummern Abstand (`near_targets`). Der zusätzliche
Namenshash liegt nur für neu erfasste Dateien vor. Angebrochene Fenster werden
erneut geprüft, bekannte Artikel übersprungen. Die Reihenfolge ersetzt keine Prüfung.

`pending_binaries` zählt lokal wartende mehrteilige Dateien. `pending_identities`
zählt konfliktfreie yEnc-Dateikennungen mit Bezug dazu. `pending_with_candidates`
zählt darunter Kennungen mit zusätzlichen zählerlosen Teilen, `pending_gaps` die
im Index noch offenen Positionen dieser konfliktfreien Kennungen insgesamt.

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
