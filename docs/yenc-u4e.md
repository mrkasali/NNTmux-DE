# yEnc-Diagnose für alt.binaries.u4e

`php artisan nntmux:yenc-pending --limit=128` erfordert den strengen DE-Filter und eine aktive Gruppe. Der Befehl zählt unveröffentlichte Sammlungen im Status 19 und untersucht vorhandene Segmente unvollständiger mehrteiliger Dateien. Er erfasst keine Artikel, die bisher ausschließlich auf dem NNTP-Server liegen.

Der Standardlauf untersucht bis zu 128 der neuesten gespeicherten Artikel nach Artikelnummer. Das ist eine zusammenhängende Stichprobe und kann ältere Uploads verfehlen. Ein höheres Limit bis 50000 kann viele GiB NNTP-Traffic verursachen. Die Schätzung in MiB beruht auf den gespeicherten Artikelgrößen. Wiederholte Läufe lesen dieselben Artikel erneut. Die Abfragen nutzen eine Verbindung. Fünf aufeinanderfolgende Abruffehler beenden den Lauf.

Der Befehl verarbeitet BODY-Antworten im Arbeitsspeicher. Er speichert keine Artikel, führt keine Sammlungen zusammen und erzeugt keine Releases. Der Bericht enthält nur Summen und Konfigurationsmerkmale. Die API-Schlüssel werden weder ausgegeben noch auf Gültigkeit getestet.

- `files_with_adjacent_parts_across_collections` zählt Dateien mit zusammenhängenden Segmenten aus unterschiedlichen Sammlungen. Diese Zahl überschneidet sich mit den Dateikategorien.
- `partial` und `isolated` bedeuten, dass der untersuchte Ausschnitt keine vollständige Datei belegt.
- `conflict` markiert unter anderem widersprüchliche Nummern, doppelte Positionen, Überlappungen und unpassende Gesamtprüfsummen.
- `coverage_only` bedeutet lückenlose Bytebereiche mit gültigen Teilprüfsummen ohne bestätigte Gesamtprüfsumme.
- `crc_verified_files` verlangt zusätzlich eine passende CRC32 der vollständigen Datei. `collections_in_verified_files` zählt die unterschiedlichen daran beteiligten Sammlungen.
- Wenn yEnc keine Gesamtzahl liefert, nutzt die Prüfung den gespeicherten Zähler und prüft das Dateiende anhand der Bytepositionen. Die Beobachtung erscheint unter `valid_without_yenc_total`.

Eine passende CRC32 bestätigt die Konsistenz der Bytes. Sie belegt weder die Herkunft noch die Sprache, Kategorie oder Vollständigkeit des gesamten Releases. Die regulären Aufnahmebedingungen bleiben unverändert.
