# Prüfung von u4e-Artikeln ohne Segmentzähler

`php artisan nntmux:yenc-skipped --anchors=24` vergleicht pro ausgewählter Sammlung eine mehrteilige Datei mit genau einem gespeicherten Segment. Erforderlich sind die aktive Gruppe alt.binaries.u4e und der strenge DE-Filter. Der Befehl erzeugt weder Releases noch NZBs und schreibt keine Zuordnungen.

Die Auswahl verteilt sich nach Artikelnummer über die verfügbaren Sammlungen im Status 19. Pro Anker prüft das Programm die Message-ID beim Anbieter und untersucht bis zu 64 Artikelnummern in jeder Richtung innerhalb des erfassten Gruppenbereichs. Es liest höchstens zwölf nahe Artikel desselben Absenders ohne erkennbaren Zähler, deren Message-ID lokal im Fenster fehlt. Ein fehlender lokaler Eintrag belegt keine historische Ablehnung. Auch nachträglich bereinigte Artikel können fehlen.

Bei 24 Ankern werden maximal 312 BODY-Abfragen ausgeführt. Die Auswahl beschränkt sich auf Artikel mit gemeldeter Größe bis 4 MiB. Bei den bisher beobachteten Größen entspricht das ungefähr 225 MiB. Body-Daten werden nur vorübergehend im Arbeitsspeicher verarbeitet.

- `windows` zählt bestätigte Ankerfenster. `without_counter` zählt mögliche Kandidaten vor Absender- und Größenprüfung. `candidate_bodies` zählt tatsächlich gelesene Kandidaten.
- `other_file` steht für einen anderen yEnc-Namen oder eine andere Dateigröße. `no_multipart` bedeutet, dass kein mehrteiliger yEnc-Rahmen lesbar war.
- `anchors_with_adjacent_match` zählt Anker mit mindestens einer unmittelbar anschließenden fehlenden Position. `adjacent_missing_slots` zählt diese Positionen. Dafür müssen Nummern, Gesamtzahl, Bytebereiche und Teilprüfsummen passen. Konflikte schließen das Fenster aus.
- `ambiguous_anchor` und `invalid_anchor` dürfen keine automatische Zuordnung auslösen.
- `too_large_for_complete_sample` zählt Anker mit mehr als 13 Teilen. Hier kann diese Stichprobe keine vollständige Datei belegen.
- `coverage_without_file_crc` weist auf lückenlose Bytebereiche ohne Gesamtprüfsumme hin. Nur `crc_verified_files` bestätigt die vollständigen Dateibytes per CRC32. Die Zähler beziehen sich auf Ankerfenster, nicht auf verschiedene Releases.

Die Untersuchung ist lokal begrenzt. Abweichende Absender, andere Artikelbereiche und Kandidaten außerhalb der zwölf nächsten Positionen bleiben offen. Selbst eine vollständige Datei belegt weder deutsche Sprache noch die Vollständigkeit des gesamten Releases.
