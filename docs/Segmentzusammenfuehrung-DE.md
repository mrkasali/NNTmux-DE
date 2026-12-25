# Getrennte Dateien in alt.binaries.illuminaten

`php artisan de:merge-segments` liest lokale Header und ruft Artikel ab. Ohne
`--apply` bleiben die Datenbankeinträge unverändert. `--original` beschränkt
die Prüfung auf die zehn historischen ID-Kombinationen von winhv01.
Ein fehlender Kandidat gilt nicht als erfolgreich zusammengeführt.

Der Befehl setzt den strengen Videofilter und die aktive Gruppe voraus.
`MERGE_ILLUMINATEN=true` aktiviert im Laravel-Scheduler täglich um 04:17
(Anwendungszeit) den Lauf mit `--apply`. Standardmäßig ist er deaktiviert.
Pro Lauf werden bis zu 40 Kandidaten betrachtet. Das Abrufbudget beträgt
512 MiB für Artikelkörper mit einer Reserve vor jedem Abruf. Protokollaufwand
und ein unerwartet großer letzter Artikel können darüber hinausgehen.

Die Datumswerte der Sammlungen dürfen höchstens 15 Minuten auseinanderliegen.
Diese Grenze ist eine Heuristik. Name, Absender, Dateinummer, Dateianzahl,
Teilnummern, yEnc-Größe, Bytebereiche und Einzelprüfsummen müssen zusammenpassen.
Als Nachweis der Gesamtdatei zählt die yEnc-CRC32 oder ein passender Eintrag
in einer vollständigen SFV-, MD5-, SHA256- oder PAR2-Datei derselben Sammlungen.
Bei einteiligen Begleitdateien wird auch die CRC des einzigen Teils geprüft.
PAR2-Pakete können durch ihre internen Prüfsummen bestätigt werden. Eine
angegebene falsche Prüfsumme führt immer zum Abbruch für diesen Kandidaten. Die Suche
berücksichtigt maximal 16 im Betreff erkennbare Begleitdateien mit jeweils
höchstens 128 Teilen und 16 MiB. Fehlende oder widersprüchliche Nachweise
führen zu keiner Änderung. Prüfsummen bestätigen keine Herkunft oder Sprache.

Vor dem Verschieben werden Sammlungen, Dateien und Teile in einer Transaktion
gesperrt und erneut verglichen. Die Datei mit Segment 1 bleibt erhalten.
Leere Binärdatensätze werden entfernt und leere Sammlungen zur regulären
Bereinigung markiert. Verbleibende Sammlungen durchlaufen die vorhandene
Vollständigkeitsprüfung. Es werden keine Releases direkt erzeugt oder freigegeben.
Eine Rückkehr zum alten Docker-Image macht bereits bestätigte Datenbankänderungen
nicht rückgängig.
