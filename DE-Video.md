# Deutsche Filme und Serien

Der Fork prüft standardmäßig neue Usenet-Releases vor dem Datenbankeintrag und importierte NZBs vor der Veröffentlichung. Nur Film- und Serienkategorien einschließlich Anime und Dokumentationen sind zugelassen. Sport, reine Untertitel, Audio und XXX sind ausgeschlossen. Unbekannte Releases werden nach der Namensaufbereitung inklusive PreDB-Abgleich verworfen. Es gibt keine nachträgliche Archivprüfung verworfener Kandidaten.

Der Filter verlangt einen Video-Hinweis und eine deutsche Sprachmarkierung. DL und MULTi allein genügen nicht. Wenn beim erneuten Indexieren oder Bereinigen Angaben zu den Tonspuren vorliegen, haben diese Vorrang. Unvollständige Angaben können zu Fehlentscheidungen führen.

## Bestand

Der Befehl **php artisan de:video-filter** zählt passende und abgelehnte Einträge ohne Änderung. Erst **PURGE_NON_GERMAN_VIDEO=true** in der Anwendungsumgebung erlaubt **php artisan de:video-filter --apply** und aktiviert die stündliche Nachkontrolle im Scheduler. Nach Änderungen den Konfigurationscache und die Worker erneuern.

**Achtung** Die Bereinigung entfernt alle abgelehnten Releases samt NZBs dauerhaft, auch unklare Namen. Sie deaktiviert zusätzlich eindeutig ausgeschlossene Gruppen für Import und Backfill. Das betrifft keine extern gespeicherten NZBs. Eine nachträgliche Umbenennung kann bis zur nächsten Bereinigung in der Datenbank verbleiben. Der Filter prüft Metadaten, keine Bild- oder Toninhalte.

Mit **GERMAN_VIDEO_ONLY=false** lassen sich beide Filter und die stündliche Bereinigung deaktivieren.
