<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Support\GermanVideo;
use App\Support\NzbSourceGroups;

/** Builds search hints only. Nothing here authorizes a release or joins parts. */
final class EpisodeGaps
{
    public const KEY = 'de:episode-gaps:v1';

    public const WORKERS = 5;

    public const MAX_BLOCKS = 12;

    /** Keep short requests for slow groups and installations without a time slice. */
    public static function blocks(bool $paced, array $state): int
    {
        return $paced && WantedPace::width($state) === 4000 ? self::MAX_BLOCKS : 4;
    }

    /** Expand only unique, multi-word names for exact episode searches.
     * Keep the original plan intact so a new spelling does not reset the cursor.
     */
    public static function aliases(array $wishes): array
    {
        $owners = [];
        foreach ($wishes as $wish) {
            foreach ($wish['titles'] as $title) {
                $key = self::title($title);
                $owners[str_replace(' ', '', $key)][$key] = true;
            }
        }
        foreach ($wishes as $id => $wish) {
            if ($wish['type'] !== 'tv' || ! isset($wish['season'], $wish['episode'])) {
                continue;
            }
            foreach ($wish['titles'] as $title) {
                $key = self::title($title);
                $alias = str_replace(' ', '', $key);
                if ($alias !== $key && mb_strlen($alias) >= 7 && ! is_numeric($alias)
                    && count($owners[$alias]) === 1 && ! in_array($alias, $wishes[$id]['titles'], true)) {
                    $wishes[$id]['titles'][] = $alias;
                }
            }
        }

        return $wishes;
    }

    /** Each scheduled process owns one lane. Extra sources rotate within that lane. */
    public static function source(array $groups, int $slot, int $minute): ?string
    {
        if ($slot < 0 || $slot >= self::WORKERS || $minute < 0) {
            return null;
        }
        $groups = array_values(array_filter(array_unique($groups), NzbSourceGroups::allows(...)));
        if (! isset($groups[$slot])) {
            return null;
        }
        $count = intdiv(count($groups) - 1 - $slot, self::WORKERS) + 1;

        return $groups[$slot + ($minute % $count) * self::WORKERS];
    }

    private array $shows = [];

    public static function title(string $value): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value)) ?? '');
    }

    /** Accept a shortened TVS name only if the matching PAR2 set identifies one episode. */
    public static function parityTitle(string $stem, iterable $subjects): ?string
    {
        if (! preg_match('~^tvs-tbbt-[a-z0-9-]+-(\d{3,4})(-rp)?$~iD', $stem, $code)) {
            return null;
        }
        $number = (int) $code[1];
        $episode = sprintf('S%02dE%02d', intdiv($number, 100), $number % 100);
        $matches = [];
        foreach ($subjects as $subject) {
            if (preg_match('~^(The\.Big\.Bang\.Theory\.S\d{2}E\d{2}\..+?-TVS)(?:\.vol\d+\+\d+)?\.par2(?:\s|$)~i', $subject, $match)) {
                $matches[$match[1]] = true;
            }
        }
        $name = array_key_first($matches);
        if (count($matches) !== 1 || ! str_contains(strtoupper($name), '.'.$episode.'.')
            || (isset($code[2]) && ! preg_match('/\bREPACK\b/i', $name))
            || strlen($name) > 220 || ! preg_match('~^[\p{L}\p{N} ._()&+\x27\[\]-]+$~uD', $name)) {
            return null;
        }

        return $name;
    }

    public function observe(array $row): void
    {
        $name = (string) ($row['searchname'] ?? '');
        $group = (string) ($row['group_name'] ?? '');
        if ((int) ($row['nzbstatus'] ?? 0) !== 1 || intdiv((int) ($row['categories_id'] ?? 0), 1000) !== 5
            || ! preg_match('/^alt\.binaries\.[a-z0-9._-]{1,100}$/iD', $group)
            || ! GermanVideo::acceptsDocument($row)
            || ! preg_match('~^(.{2,130}?)[ ._-]+(?:(19\d{2}|20\d{2})[ ._-]+)?S(\d{1,3})[ ._-]?E(\d{1,4})(?:[ab])?(?![a-z0-9]|[ ._-]*E\d|-\d+\b)~iu', $name, $m)) {
            return;
        }
        $title = self::title($m[1]);
        $season = (int) $m[3];
        $episode = (int) $m[4];
        if (! $season || ! $episode || mb_strlen($title) < 3 || is_numeric($title)) {
            return;
        }
        $this->shows[$title]['episodes'][$season][$episode] = true;
        $this->shows[$title]['groups'][$group][$season.':'.$episode] = true;
        if ($m[2] !== '') {
            $this->shows[$title]['years'][(int) $m[2]] = true;
        }
        if ((int) ($row['tmdb'] ?? 0) > 0) {
            $this->shows[$title]['ids'][(int) $row['tmdb']] = true;
        }
    }

    /** A removed wish alone is not evidence that an episode arrived. */
    public function filled(array $previous): int
    {
        $count = 0;
        foreach ($previous as $wish) {
            $show = $this->shows[$wish['titles'][0]] ?? [];
            if (isset($show['episodes'][$wish['season']][$wish['episode']])
                && count($show['ids'] ?? []) <= 1 && count($show['years'] ?? []) <= 1) {
                $count++;
            }
        }

        return $count;
    }

    /** The optional resolver returns aired episode numbers for a verified show and season. */
    public function plan(?callable $aired = null): array
    {
        $wishes = $sources = $counts = [];
        $skipped = 0;
        ksort($this->shows);
        foreach ($this->shows as $title => $show) {
            $ids = $show['ids'] ?? [];
            if (count($ids) > 1 || count($show['years'] ?? []) > 1) {
                $skipped++;

                continue;
            }
            $groups = array_map('count', $show['groups']);
            arsort($groups);
            ksort($show['episodes']);
            foreach ($show['episodes'] as $season => $present) {
                $numbers = array_keys($present);
                $external = $aired && $ids ? $aired(array_key_first($ids), $title, $season) : [];
                $targets = $external ?: (max($numbers) - min($numbers) <= 100 ? range(min($numbers), max($numbers)) : []);
                foreach ($targets as $episode) {
                    if (! is_int($episode) || $episode < 1 || $episode > 9999 || isset($present[$episode])) {
                        continue;
                    }
                    $key = 'gap:'.hash('sha256', $title.'|'.$season.'|'.$episode);
                    if (isset($wishes[$key])) {
                        continue;
                    }
                    $wishes[$key] = ['type' => 'tv', 'titles' => [$title], 'season' => $season, 'episode' => $episode];
                    $counts[$title] = ($counts[$title] ?? 0) + 1;
                    foreach (array_slice($groups, 0, 3, true) as $group => $weight) {
                        $sources[$group][$key] = $weight;
                    }
                    if (count($wishes) >= 512) {
                        break 3;
                    }
                }
            }
        }
        uasort($sources, static fn ($a, $b) => array_sum($b) <=> array_sum($a));
        if (($allowed = NzbSourceGroups::names()) !== null) {
            $sources = $wishes ? array_fill_keys($allowed, array_fill_keys(array_keys($wishes), 1)) : [];
        }

        return compact('wishes', 'sources', 'counts', 'skipped');
    }
}
