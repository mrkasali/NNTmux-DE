<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Models\Category;
use App\Services\Binaries\SegmentSubject;
use App\Support\GermanVideo;

final class GroupSurvey
{
    /** No group activation, article bodies, or release creation. */
    public static function candidates(iterable $catalog, array $active): array
    {
        $names = [];
        $targets = ['series' => [], 'hdtv' => [], 'web' => [], 'animation' => []];
        foreach ($catalog as $item) {
            $name = $item['group'] ?? '';
            if (! preg_match('/^alt\.binaries\.[a-z0-9._-]{1,100}$/iD', $name)
                || ! \App\Support\NzbSourceGroups::allows($name)
                || GermanVideo::excludedGroup($name) || in_array($name, $active, true)
                || preg_match('/porn|xxx|hentai|eroti|adult|sex|audio|music|mp3|ebook|game|tonspur|xbox|playstation|cover|subtitle|soundtrack|flac|mpg3|warez|sports?|nintendo|hentai|musik/i', $name)) {
                continue;
            }
            $de = preg_match('/german|deutsch|[.-](?:de|deu|ger)\b/i', $name);
            $topic = match (true) {
                (bool) preg_match('/[._-](?:anime|animation|cartoons?)(?:[._-]|$)/i', $name) => 'animation',
                (bool) preg_match('/web[._-]?(?:dl|rip)\b/i', $name) => 'web',
                (bool) preg_match('/(?:uhd|hd)[._-]?tv\b/i', $name) => 'hdtv',
                (bool) preg_match('/[._-](?:tv|tvseries|tvshows?|series?|serien|staffel|episodes?)(?:[._-]|$)/i', $name) => 'series',
                default => null,
            };
            if ($topic !== null) {
                $targets[$topic][$name] = $de ? 0 : 1;
                continue;
            }
            $video = preg_match('/movie|film|serie|hdtv|dvd|blu.?ray|tvseries|\.tv\b|\.hd\b/i', $name);
            if ($name === 'alt.binaries.milo') {
                $names[$name] = 0;
            } elseif (preg_match('/german|deutsch|[.-](?:de|deu|ger)\b/i', $name)) {
                $names[$name] = $video ? 1 : 2;
            } elseif (in_array($name, ['alt.binaries.hdtv', 'alt.binaries.tv', 'alt.binaries.movies',
                'alt.binaries.movies.hd', 'alt.binaries.multimedia', 'alt.binaries.tvseries'], true)) {
                $names[$name] = 3;
            }
        }
        // Reserve sample slots for every topic even in DVD-heavy provider catalogs.
        $selected = [];
        foreach ($targets as $topic => $bucket) {
            ksort($bucket);
            asort($bucket);
            $targets[$topic] = array_keys($bucket);
        }
        for ($i = 0; $i < 12 && count($selected) < 12; $i++) {
            foreach ($targets as $bucket) {
                if (isset($bucket[$i])) {
                    $selected[] = $bucket[$i];
                }
            }
        }
        asort($names);

        return array_slice(array_merge($selected, array_keys($names)), 0, 12);
    }

    public static function sample(object $client, string $name): array
    {
        $info = $client->selectGroup($name);
        if (! is_array($info) || ! isset($info['first'], $info['last']) || $info['last'] < max(1, $info['first'])) {
            return ['state' => 'unavailable'];
        }
        $seen = [];
        $counts = ['headers' => 0, 'auxiliary' => 0, 'film_hints' => 0, 'episode_hints' => 0, 'hdtv_hints' => 0, 'webdl_hints' => 0];
        $first = max(1, (int) $info['first']);
        foreach ([0, 4096, 32768] as $offset) {
            $high = (int) $info['last'] - $offset;
            if ($high < $first) {
                break;
            }
            $rows = $client->getXOVER(max($first, $high - 511).'-'.$high);
            if (! is_array($rows)) {
                return ['state' => 'overview_failed'] + $counts;
            }
            foreach ($rows as $row) {
                $counts['headers']++;
                $subject = (string) ($row['Subject'] ?? '');
                if (GermanVideo::auxiliary($subject) || UploadSearch::parity($subject)) {
                    $counts['auxiliary']++;
                    continue;
                }
                $title = SegmentSubject::parse($subject)[1] ?? $subject;
                $key = strtolower(preg_replace('~\.part\d+\.rar\b|\.(?:rar|r\d\d)\b|\d+\s*/\s*\d+~i', '', $title));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $target = GermanVideo::trackedSeries($title);
                $category = GermanVideo::seriesCategory(Category::TV_HD, $title, '');
                $reason = GermanVideo::titleDecision($category, $title, '');
                if ($target !== null) {
                    $field = $target.'_'.($reason === 'accepted' ? 'hints' : $reason);
                    $counts[$field] = ($counts[$field] ?? 0) + 1;
                }
                if ($reason === 'accepted') {
                    $counts['episode_hints']++;
                } elseif ($reason === 'episode' && preg_match('/\b(?:19|20)\d{2}\b/', $title)) {
                    $counts['film_hints']++;
                } else {
                    continue;
                }
                // Source tags are subsets, not additional titles.
                $counts['hdtv_hints'] += (int) preg_match('/(?<![a-z0-9])hdtv(?![a-z0-9])/i', $title);
                $counts['webdl_hints'] += (int) preg_match('/(?<![a-z0-9])web[ ._-]?dl(?![a-z0-9])/i', $title);
            }
        }

        return ['state' => $counts['headers'] ? 'ok' : 'empty'] + $counts;
    }
}
