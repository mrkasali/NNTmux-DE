<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Redis;
use Throwable;

/** Daily counters, never store subjects, addresses or filenames. */
final class VideoFilterStats
{
    private const PREFIX = 'de:video:v1:';

    private const LABELS = [
        'overview_error' => 'NNTP-Abruf fehlgeschlagen', 'overview_empty' => 'Leere Antwort',
        'overview_invalid' => 'Keine gültige Artikelnummer',
        'received' => 'Im Abruf enthalten', 'not_returned' => 'Keine Antwortzeile für Artikelnummer',
        'outside' => 'Ungültige Artikelnummer oder außerhalb des Bereichs',
        'not_yenc' => 'Kein Segmentzähler', 'blacklisted' => 'Sperrliste',
        'crosspost' => 'Anderer Gruppe zugeordnet', 'store_failed' => 'Validierung oder Speicherung fehlgeschlagen',
        'submitted' => 'Ohne gemeldeten Fehler verarbeitet',
        'accepted' => 'Aufgenommen', 'duplicate' => 'Duplikat',
        'password' => 'Passwortschutz', 'hashed' => 'Kategorie Hashed',
        'category' => 'Kategorie nicht zugelassen', 'group' => 'Gruppe ausgeschlossen',
        'auxiliary' => 'Keine Nutzdatei', 'film_size' => 'Film unter 300 MB',
        'tv_size' => 'TV unter 100 MB', 'blocked' => 'Ausschlussbegriff oder Dateityp',
        'audio' => 'Tonspur ohne Deutsch', 'language' => 'Kein eindeutiger Deutschhinweis',
        'video' => 'Videomerkmal fehlt', 'episode' => 'Staffel oder Folge fehlt',
        'par2Only' => 'Nur PAR2', 'minSize' => 'Leer oder unter Mindestgröße',
        'maxSize' => 'Über Maximalgröße', 'minFiles' => 'Zu wenige Dateien',
        'sample' => 'Nur Sample', 'segments' => 'Fehlerhafte Segmente',
        'incomplete' => 'Unvollständig', 'held' => 'Zurückgestellt',
        'invalid_parts' => 'Ungültige Segmentzahl oder keine Segmente',
        'no_files' => 'Keine zählbaren Dateien',
        'missing_parts' => 'Segmente fehlen', 'missing_files' => 'Dateien fehlen',
        'file_gap' => 'Lücke in den Dateinummern', 'volume_gap' => 'Archivteil fehlt',
    ];

    /** @var array<string,int> */
    private array $counts = [];

    public function admission(int $group, string $reason, string $title, string $subject): void
    {
        $this->count('Aufnahme', $group, $reason);
        $series = GermanVideo::trackedSeries($title) ?? GermanVideo::trackedSeries($subject);
        if ($series !== null) {
            $this->count('Serie '.$series, $group, $reason);
        }
    }

    public function count(string $stage, int $group, string $reason, int $amount = 1): void
    {
        if ($amount > 0) {
            $field = "$stage|$group|$reason";
            $this->counts[$field] = ($this->counts[$field] ?? 0) + $amount;
        }
    }

    public static function event(string $stage, int $group, string $reason, int $amount = 1): void
    {
        $batch = new self;
        $batch->count($stage, $group, $reason, $amount);
        $batch->flush();
    }

    public function flush(): void
    {
        if (!$this->counts) {
            return;
        }
        $counts = $this->counts;
        $this->counts = [];
        try {
            $key = self::PREFIX.gmdate('Y-m-d');
            Redis::connection()->pipeline(static function ($pipe) use ($key, $counts) {
                foreach ($counts as $field => $count) {
                    $pipe->hincrby($key, $field, $count);
                }
                $pipe->expire($key, 8 * 86400);
            });
        } catch (Throwable) {
            // Diagnostics must never interrupt ingestion.
            error_log('NNTmux-DE: Filterstatistik konnte nicht geschrieben werden.');
        }
    }

    /** @return array<string,array<string,array<string,int>>>|null */
    public static function report(int $days = 7): ?array
    {
        $result = [];
        try {
            $now = time();
            for ($day = 0; $day < min(7, max(1, $days)); $day++) {
                $values = Redis::connection()->hgetall(self::PREFIX.gmdate('Y-m-d', $now - 86400 * $day));
                foreach ($values as $field => $value) {
                    [$stage, $group, $reason] = explode('|', $field);
                    $label = self::LABELS[$reason] ?? $reason;
                    $result[$stage][$group][$label] = ($result[$stage][$group][$label] ?? 0) + (int) $value;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return $result;
    }
}
