<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Models\Category;
use App\Support\GermanVideo;
use InvalidArgumentException;

/**
 * Use once per list version, then call candidate() on
 * parsed subjects or file names. A hit changes priority only. It must never
 * be used to attach segments, replace a title or approve a release.
 */
final class WantedTitles
{
    private array $index = [];
    private array $cache = [];
    private ?string $asciiTokens = null;

    /**
     * @param array<string,array{type:string,titles:list<string>,year?:int,season?:int,episode?:int}> $wishes
     */
    public function __construct(array $wishes)
    {
        foreach ($wishes as $id => $wish) {
            $movie = ($wish['type'] ?? '') === 'movie';
            if ((!$movie && ($wish['type'] ?? '') !== 'tv') || empty($wish['titles']) || !is_array($wish['titles'])
                || ($movie && (!isset($wish['year']) || isset($wish['season'])))
                || (isset($wish['episode']) && !isset($wish['season']))) {
                throw new InvalidArgumentException('Incomplete wish: '.$id);
            }
            foreach (['year' => [1870, 2100], 'season' => [0, 999], 'episode' => [0, 9999]] as $field => [$min, $max]) {
                if (isset($wish[$field]) && (!is_int($wish[$field]) || $wish[$field] < $min || $wish[$field] > $max)) {
                    throw new InvalidArgumentException('Invalid '.$field);
                }
            }
            foreach ($wish['titles'] as $title) {
                if (!is_string($title) || strlen($title) > 512) {
                    throw new InvalidArgumentException('Invalid title');
                }
                $key = self::normalize($title);
                if ($key === '') {
                    continue;
                }
                $token = '';
                foreach (explode(' ', $key) as $word) {
                    if (strlen($word) > strlen($token)) {
                        $token = $word;
                    }
                }
                $this->index[$token][] = [(string) $id, $key, $wish];
            }
        }
    }

    /** On ASCII headers normalization cannot introduce letters or digits.
     * Non-ASCII subjects and large lists always go through full matching. */
    public function possible(string $raw): bool
    {
        if (count($this->index) > 64 || strlen($raw) > 4096 || preg_match('/[\x80-\xff]/', $raw)) {
            return true;
        }
        if (!$this->index) {
            return false;
        }
        if ($this->asciiTokens === null) {
            $tokens = array_map(static fn ($t) => preg_quote((string) $t, '~'), array_keys($this->index));
            $this->asciiTokens = '~(?:'.implode('|', $tokens).')~i';
        }
        return preg_match($this->asciiTokens, $raw) !== 0;
    }

    public function empty(): bool
    {
        return !$this->index;
    }

    private static function normalize(string $text): string
    {
        $text = strtr(mb_strtolower($text, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '');
    }

    public function candidate(string $group, string $stableSubject): ?string
    {
        if ($stableSubject === '' || strlen($stableSubject) > 2048 || GermanVideo::excludedGroup($group)) {
            return null;
        }
        if (!array_key_exists($stableSubject, $this->cache)) {
            if (count($this->cache) >= 4096) {
                $this->cache = [];
            }
            $this->cache[$stableSubject] = $this->lookup($stableSubject);
        }
        return $this->cache[$stableSubject];
    }

    private function lookup(string $subject): ?string
    {
        if (preg_match('~(?<![a-z0-9])(?:password|passwort|encrypted|verschluesselt|verschlüsselt|english[ ._-]+only)(?![a-z0-9])~iu', $subject)) {
            return null;
        }
        $text = ' '.self::normalize($subject).' ';
        $hits = [];
        $episodes = [];
        $auxiliary = null;
        $best = -1;
        foreach (array_unique(explode(' ', $text)) as $token) {
            foreach ($this->index[$token] ?? [] as [$id, $key, $wish]) {
                $offset = strpos($text, ' '.$key.' ');
                if ($offset === false || ($auxiliary ??= GermanVideo::auxiliary($subject))) {
                    continue;
                }
                $suffix = substr($text, $offset + strlen($key) + 2);
                if ($wish['type'] === 'movie') {
                    if (!str_starts_with($suffix, $wish['year'].' ') || preg_match('/\b(?:s\d+ ?e\d+|\d+x\d+)\b/', $text)) {
                        continue;
                    }
                    $category = Category::MOVIE_HD;
                } elseif (!isset($wish['year']) && !isset($wish['season'])
                    && in_array($key, ['one piece', 'onepiece'], true)
                    && preg_match('/^(?:(?:e|ep|episode|folge) ?)?\d{2,4}(?:v\d+)? /', $suffix)
                    && GermanVideo::seriesCategory(Category::OTHER_MISC, $subject, '') === Category::TV_ANIME) {
                    // Absolute anime numbering cannot prove a particular season or episode.
                    $category = Category::TV_ANIME;
                } else {
                    // A season can have hundreds of missing episodes sharing this title.
                    if (! isset($episodes[$key])) {
                        preg_match('/^(?:(19\d{2}|20\d{2}) )?(?|s(\d{1,3}) ?e(\d{1,4})|(\d{1,3})x(\d{1,4})|(?:staffel|season) ?(\d{1,3}) (?:folge|episode) ?(\d{1,4})|(?:s|staffel |season )(\d{1,3})) /', $suffix, $parts);
                        $episodes[$key] = $parts;
                    }
                    $m = $episodes[$key];
                    if (! $m) {
                        continue;
                    }
                    if ((isset($wish['season']) && $wish['season'] !== (int) $m[2])
                        || (isset($wish['episode']) && $wish['episode'] !== (int) ($m[3] ?? -1))
                        || (isset($wish['year']) && $wish['year'] !== (int) $m[1])) {
                        continue;
                    }
                    $category = Category::TV_HD;
                }
                if (GermanVideo::titleDecision($category, $subject, '') === 'accepted') {
                    $score = (int) isset($wish['year']) + 2 * (int) isset($wish['season']) + 4 * (int) isset($wish['episode']);
                    if ($score > $best) {
                        $hits = [];
                        $best = $score;
                    }
                    if ($score === $best) {
                        $hits[$id] = true;
                    }
                }
            }
        }
        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }
}
