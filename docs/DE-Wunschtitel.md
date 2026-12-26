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
* `--local` prüft bis zu 100.000 der jüngsten Sammlungen nach ID. Die Obergrenze gilt über alle Gruppen hinweg. Nur ausgewählte aktive Gruppen werden berücksichtigt. Treffer erhalten mit `--apply` für maximal 24 Stunden Vorrang. Bis zu 512 IDs bleiben in Redis. Die normale Verarbeitung behält mindestens die Hälfte der Plätze in vollen Stapeln.
* `--blocks` fragt pro aktiver Gruppe bis zu 20 Bereiche zu je 2.000 Artikelnummern ab. Standard ist 0. Die Suche liest nur Übersichten und lädt keine Artikelinhalte. Das separate yEnc-Budget bleibt unverändert. Header und TMDB-Anfragen erzeugen zusätzlichen Netzwerkverkehr.
* `--offset` verschiebt den Start vom aktuellen Gruppenende aus. `--resume` speichert stattdessen mit `--apply` nach jedem erfolgreich verarbeiteten Block die nächste Artikelnummer je Gruppe und Wunschbestand für sieben Tage im Cache. Ein Wechsel der Wünsche, Cacheverlust oder Ablauf startet wieder am Gruppenende. Ein leerer Antwortblock stoppt die Fortsetzung. Die regulären Backfill-Zeiger bleiben unverändert.
* `--group` kann bis zu acht einzelne aktive Gruppen wählen. Andernfalls beginnen Seriensuchen in tv.deutsch, hdtv.german und tv.german. Die automatische Priorität der beiden ersten Gruppen beruht auf einer lokalen Stichprobe.

## Was als Treffer zählt

`matching_parts` zählt passende Header und `submitted` die Übergaben an die normale Speicherung. Darin können Duplikate sein. `failed` weist auf Speicherprobleme hin. `Local` zählt Sammlungen und `Catalog` bereits gefilterte Releases. Diese Werte dürfen nicht addiert werden.

Bei neuen Headern erfolgt die Priorisierung nach erfolgreicher Transaktion. Ein genauer Episodenwunsch hat Vorrang vor einem allgemeinen Serienwunsch. Gleichrangige mehrdeutige Zuordnungen erhalten keinen Vorrang. Verschleierte Betreffzeilen ohne verwertbaren Titel bleiben der normalen Verarbeitung überlassen. Die Funktion ordnet keine fremden Segmente zu und schaltet keine unvollständigen Releases frei.
