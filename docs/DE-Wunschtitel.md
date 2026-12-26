# Gezielte Suche nach deutschen Filmen und Serien

Die Funktion benötigt den strengen deutschen Videofilter und die Umgebungsvariable `NNTMUX_DE_WANTED=1` im Indexer. Bei abgeschalteter Funktion bleibt die gewöhnliche Verarbeitung erhalten. Die untenstehenden Befehle laufen im Indexer-Container. Unter Windows im Compose-Verzeichnis jeweils `docker compose --profile indexing exec -T indexer` voranstellen.

## Einen Wunsch prüfen und speichern

```sh
php artisan de:wunsch --title="Family Guy" --alias=FamilyGuy --catalog --local=50000
php artisan de:wunsch --title="Family Guy" --alias=FamilyGuy --save
php artisan de:wunsch --title="Family Guy" --season=5 --episode=3 --blocks=4
php artisan de:wunsch --type=movie --title="Beispieltitel" --year=2025 --save
```

Die Folge ist ein Formatbeispiel. Bei Filmen ist das Jahr Pflicht. Eine einzelne Episode braucht eine Staffel. Die optionale Angabe `--tmdb=ID` fragt mit der eingerichteten TMDB-Verbindung die ID für den gewählten Medientyp ab. Sie ergänzt Originalnamen und alternative Titel aus Deutschland, Österreich, der Schweiz, Großbritannien und den USA. Das Filmjahr kann aus dem Datensatz kommen. Eine widersprüchliche Jahresangabe führt zum Abbruch. Die ID ist kein Nachweis für eine deutsche Tonspur.

`--save` schreibt in `storage/app/private/wanted-de.json`. Dieses Verzeichnis muss im Container persistent sein. Der ausgegebene Schlüssel erlaubt das Entfernen eines einzelnen Wunsches mit `php artisan de:wunsch --forget=manual:…`. Eine Änderung der Namensvarianten erzeugt einen neuen Schlüssel. Vor dem Ersetzen den alten Wunsch entfernen. Die Anwendung liest zusätzlich bis zu 2.000 unterschiedliche Einträge der lokalen Watchlists mit verfügbarem Titel und bei Filmen mit Jahr. Diese gelten für die Priorisierung serverweit. Benutzerkennungen werden nicht in die Warteschlange übernommen. Bei einem Ausfall der Watchlist-Abfrage bleiben manuelle Titel nutzbar.

## Den Suchbereich vergrößern

```sh
php artisan de:wunsch --catalog --local=50000 --blocks=3
php artisan de:wunsch --local=50000 --blocks=3 --apply
php artisan de:wunsch --title="Family Guy" --alias=FamilyGuy --group=alt.binaries.hdtv.german --blocks=6 --resume --apply
```

Ohne expliziten Titel oder TMDB-ID werden die gespeicherten Wünsche gemeinsam geprüft. Ohne `--apply` werden keine Sammlungen priorisiert oder Header gespeichert. `--save` und `--forget` verwalten die Liste unabhängig davon.

* `--catalog` zählt unter den letzten 5.000 Releases mit NZB-Status 1 eindeutige Titel, die auch die reguläre Dokumentprüfung bestehen. Es erfolgt kein Abruf der NZB. Der Zähler bestätigt weder die physische Datei noch die Sichtbarkeit über die API.
* `--local` prüft bis zu 100.000 der jüngsten Sammlungen nach ID. Gezählt werden offene Sammlungen der ausgewählten aktiven Gruppen. Die Obergrenze gilt für diese Gruppen zusammen. Treffer erhalten mit `--apply` für maximal 24 Stunden Vorrang. Bis zu 512 IDs bleiben in Redis. Die normale Verarbeitung behält mindestens die Hälfte der Plätze in vollen Stapeln.
* `--blocks` fragt pro aktiver Gruppe bis zu 20 Bereiche zu je 2.000 Artikelnummern ab. Standard ist 0. Die Suche liest nur Übersichten und lädt keine Artikelinhalte. Das separate yEnc-Budget bleibt unverändert. Header und TMDB-Anfragen erzeugen zusätzlichen Netzwerkverkehr.
* `--offset` verschiebt den Start vom aktuellen Gruppenende aus. `--resume` speichert stattdessen mit `--apply` nach jedem erfolgreich verarbeiteten Block die nächste Artikelnummer je Gruppe und Wunschbestand für sieben Tage im Cache. Ein Wechsel der Wünsche, Cacheverlust oder Ablauf startet wieder am Gruppenende. Ein leerer Antwortblock stoppt die Fortsetzung. Die regulären Backfill-Zeiger bleiben unverändert.
* `--group` kann bis zu acht einzelne aktive Gruppen wählen. Andernfalls beginnen Seriensuchen in tv.deutsch, hdtv.german und tv.german. Die automatische Priorität der beiden ersten Gruppen beruht auf einer lokalen Stichprobe.

## Gezielter Backfill bis 90 Tage

Mit zusätzlichem `NNTMUX_DE_HISTORY=90` im Indexer plant der Header-Runner bei laufender Indizierung höchstens einmal pro Minute bis zu zwei Suchaufträge in seinem vorhandenen Worker-Pool ein. Jeder Auftrag liest höchstens sechs Blöcke zu 2.000 Artikelnummern. Die Gruppe wechselt reihum. Die allgemeine Backfill-Dauer bleibt unberührt. Für einen manuellen Durchlauf mit allen gespeicherten Wünschen dient der folgende Befehl.

```sh
php artisan de:wunsch --days=90 --blocks=2 --resume --apply
```

Mit `NNTMUX_DE_BATCH=1` bündelt der automatische Lauf jeweils zwei benachbarte Blöcke in einem Abruf. Bei sechs vollen Blöcken bleiben es 12.000 Artikelnummern in drei statt sechs Anfragen. Jeder Block behält seinen eigenen Speicherpunkt. Die regulären Header-, Sprach- und Freigabeprüfungen bleiben für Treffer aktiv. Ein Vorfilter überspringt rein ASCII-kodierte Betreffzeilen, denen bei kleinen Wunschlisten alle erforderlichen Suchbegriffe fehlen.

Unter `Wunsch90` zählt `requests` logische Abrufe ohne interne Verbindungswiederholungen. `age_d_N` zählt Läufe mit einer Datumsstichprobe von N Tagen im letzten verarbeiteten Block. Das ist keine Garantie für eine lückenlose Abdeckung. Ältere Läufe ohne die neuen Zähler sind in der Wochenstatistik enthalten.

### Parallelisierung im vorhandenen Worker-Pool

Mit `NNTMUX_DE_WANTED_PARALLEL=1` ersetzt der Header-Runner die obige Planung durch bis zu vier Gruppen pro 30 Sekunden, begrenzt auf die Hälfte der vorhandenen Worker. Wenn längere reguläre Aufträge noch laufen, prüft er auch zwischendurch, ob Plätze frei sind. Laufende und wartende Suchgruppen werden dabei mitgezählt. Eine Gruppe bekommt im selben Pool keinen zweiten gleichzeitigen Suchauftrag. Eine belegte Gruppensperre bewirkt, dass der automatische Auftrag aussetzt. Es gibt keine zusätzlichen Worker oder BODY-Abrufe. Das Volumen der Header pro Stunde kann steigen.

Jeder Suchauftrag umfasst weiterhin höchstens sechs logische Blöcke mit je 2.000 Artikelnummern. Ein neuer Start ist erst möglich, wenn ein Worker frei ist. 48.000 Artikelnummern pro 30 Sekunden sind eine rechnerische Obergrenze für die Planung. Die tatsächliche Rate hängt unter anderem von Gruppendichte, Verfügbarkeit und Serverantwortzeit ab.

Für den Durchsatz über die gesamte Zeit die Änderung von `headers` durch die Messdauer in Sekunden teilen. Für die Rate pro aktivem Suchworker die Änderung von `timed_headers` durch die Änderung von `active_ms` in Sekunden teilen. `overview_ms` enthält die Dauer der Übersichtsabfragen einschließlich der dabei ausgeführten Wiederholungen bei erfolgreichen Abrufen. Zeiten paralleler Worker summieren sich. Die Zähler gelten erst ab Installation der neuen Version.

### Langsame Gruppen getrennt verarbeiten

Mit `NNTMUX_DE_PACE=1` gilt die Anpassung nur für automatische Wunschläufe. Bei einem Abruf ab sechs Sekunden sinkt die nächste Abrufgröße schrittweise von 4.000 auf bis zu 500 Artikelnummern. Nach zwei schnellen Läufen mit höchstens zwei Sekunden je Abruf steigt sie wieder um eine Stufe. Die historischen Suchpositionen bleiben je Gruppe getrennt. Eine langsame Gruppe erhält höchstens einen der vorhandenen Plätze für langsame Gruppen. Weitere langsame Gruppen wechseln sich auf diesem Platz ab. Freie Plätze bleiben für reguläre Header und schnelle Suchen verfügbar.

Für die Suchverbindung gilt ein Leerlauflimit von höchstens acht Sekunden. Wenn PCNTL verfügbar und das Alarmsignal frei ist, erhält der Verbindungsaufbau mit Gruppenwahl sowie jeder Abruf jeweils 15 Sekunden. Nach 20 Sekunden Laufzeit beginnt der Worker keinen neuen Abruf mehr. Laufende Anfragen und die Verarbeitung bereits empfangener Blöcke können länger dauern. Bei einem fehlgeschlagenen oder leeren Abruf bleibt die nächste Artikelnummer erhalten. Der nächste Versuch erfolgt frühestens nach 45 Sekunden, bei wiederholten Fehlern nach bis zu fünf Minuten. Bei kleineren Blöcken wird die Altersgrenze weiterhin über 4.000 aufeinanderfolgende Artikelnummern geprüft, sofern der Gruppenanfang nicht früher erreicht ist.

Die Statistik `Wunsch90` zählt zurückgestellte Verbindungen als `open_deferred`, zurückgestellte Übersichten als `deferred`, kleinere Abrufgrößen als `small` und Läufe mit erreichtem Zeitfenster als `yielded`. Diese Steuerung ruft keine Artikelinhalte ab.

Der Suchlauf berücksichtigt zusätzlich Gruppen aus früheren Treffern. Als Startwerte dienen für Family Guy hdtv.german und für One Piece anime.german, dvd.german und barbarella. Neue eindeutige Titelhinweise aus der Speicherung ergänzen die Auswahl für bis zu 90 Tage. Nur aktive Gruppen kommen infrage. Explizites `--group` ersetzt die automatische Auswahl.

Der Zeitrahmen gilt für die gesondert geladenen Header. Datumslose oder zu alte Artikel werden dabei nicht gespeichert. Zwei vollständig ältere Blöcke in Folge oder der Gruppenanfang lösen eine Pause von 24 Stunden aus. Das ist eine Näherung bei nicht chronologischen Artikeln. Leere oder fehlerhafte Abrufe behalten ihre Position für den nächsten Versuch. Der Suchstand hängt vom Wunschbestand ab. Änderungen können einen neuen Durchlauf auslösen.

Bei einer priorisierten Sammlung mit mindestens 90 Prozent der deklarierten Dateizahl und einer unvollständigen Datei mit mindestens 90 Prozent der Segmente kann der erste Block im Umfeld eines bekannten Artikels liegen. Der Block ersetzt einen regulären Suchblock. Er verändert den historischen Suchstand nicht. Die regulären Prüfungen bleiben erforderlich. Die Suche lädt keine BODY-Daten. Die bestehende Obergrenze für yEnc-Reparaturen beträgt auf winhv01 64 MiB pro Durchlauf. Statistik zum automatischen Lauf steht unter `Wunsch90` in den Filterstatistiken.

## Was als Treffer zählt

`matching_parts` zählt passende Header und `submitted` die Übergaben an die normale Speicherung. Darin können Duplikate sein. `failed` weist auf Speicherprobleme hin. `Local` zählt Sammlungen und `Catalog` bereits gefilterte Releases. Diese Werte dürfen nicht addiert werden.

Bei neuen Headern erfolgt die Priorisierung nach erfolgreicher Transaktion. Ein genauer Episodenwunsch hat Vorrang vor einem allgemeinen Serienwunsch. Gleichrangige mehrdeutige Zuordnungen erhalten keinen Vorrang. Verschleierte Betreffzeilen ohne verwertbaren Titel bleiben der normalen Verarbeitung überlassen. Die Funktion ordnet keine fremden Segmente zu und schaltet keine unvollständigen Releases frei.
