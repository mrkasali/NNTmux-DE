<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Category;

final class GermanVideo
{
    private const CATEGORIES = [
        Category::MOVIE_FOREIGN, Category::MOVIE_OTHER, Category::MOVIE_SD,
        Category::MOVIE_HD, Category::MOVIE_UHD, Category::MOVIE_3D,
        Category::MOVIE_BLURAY, Category::MOVIE_DVD, Category::MOVIE_WEBDL,
        Category::MOVIE_X265, Category::TV_WEBDL, Category::TV_FOREIGN,
        Category::TV_SD, Category::TV_HD, Category::TV_UHD, Category::TV_OTHER,
        Category::TV_ANIME, Category::TV_DOCU, Category::TV_X265,
    ];

    public static function excludedGroup(string $group): bool
    {
        return preg_match('~(?:^|[._-])(?:xxx|adult|erotica|erotik|porn\w*|sex|audio|music|musik|mp3|flac|sounds|audiobooks?|hoerbuecher|ebooks?|warez|apps|games|software|sports?)(?:[._-]|$)~i', $group) === 1;
    }

    /** @param array<string,mixed> $row */
    public static function acceptsDocument(array $row): bool
    {
        return self::documentDecision($row) === 'accepted';
    }

    /** @param array<string,mixed> $row */
    public static function documentDecision(array $row): string
    {
        return self::decision((int) ($row['categories_id'] ?? 0), (string) ($row['searchname'] ?? ''),
            (string) ($row['name'] ?? ''), (int) ($row['size'] ?? 0), (int) ($row['totalpart'] ?? 0),
            (string) ($row['group_name'] ?? ''), (int) ($row['passwordstatus'] ?? 0),
            (string) ($row['media_audio_language'] ?? ''));
    }

    public static function auxiliary(string $subject): bool
    {
        return preg_match('~\.(?:nfo|sfv|par2?|srr|nzb(?:\.gz)?|md5|sha256|txt|jpe?g|png|srt|sub|idx|ass)(?=["\s\]\)]|$)|(?<![a-z0-9])(?:samples?|trailers?)(?![a-z0-9])~i', $subject) === 1;
    }

    /** A single complete, explicitly named video can identify an opaque post.
     * The caller still checks the original subject, group, size and password. */
    public static function episodeFile(string $header, int $bytes, int $parts, int $received): ?string
    {
        if ($bytes < 100_000_000 || $parts < 1 || $parts !== $received || self::auxiliary($header)
            || self::titleDecision(Category::TV_OTHER, $header, '') !== 'accepted') {
            return null;
        }
        if (strlen($header) > 2048 || preg_match('~[[:cntrl:]]~', $header)
            || preg_match_all('~(?<![a-z0-9])(?:family[ ._-]*guy|one[ ._-]*piece)(?![a-z0-9])~i', $header) !== 1
            || preg_match_all('~\.(?:mkv|mp4|avi)(?![a-z0-9])~i', $header) !== 1
            || preg_match('~\b(?:password|passwort|encrypted|verschlüsselt|verschluesselt|xxx|subbed|subs|omu|english[ ._-]+only)\b~iu', str_replace('_', '.', $header))) {
            return null;
        }
        // SegmentSubject always appends yEnc, even for an unquoted filename.
        $file = preg_replace('~(?:\s+(?:yEnc|\d+(?:\s+bytes)?))+\s*$~iD', '', trim($header));
        if (preg_match('~^[^"]*"([^"]+)"$~D', $file, $match)) {
            $file = $match[1];
        }
        // Strip only a file counter or an explicit opaque posting identifier.
        // Language, video and episode evidence must survive inside the file.
        $file = preg_replace('~^(?:(?:\[\d{1,5}/\d{1,5}\]|\[[a-f0-9]{16,64}\]|[a-f0-9]{24,64})[ ._-]+){1,2}~i', '', $file);
        $episode = '(?:s\d{1,2}e\d{1,4}|\d{1,2}x\d{1,3}|staffel[ ._-]+\d{1,2}[ ._-]+folge[ ._-]+\d{1,4})';
        if (strlen($file) > 250 || preg_match('~[[:cntrl:]"/\\\\]~', $file)
            || !preg_match('~^((?:family[ ._-]*guy|one[ ._-]*piece)[ ._-]+(?:(?:\((?:19|20)\d{2}\)|(?:19|20)\d{2})[ ._-]+)?(?:'.$episode.'|\['.$episode.'\])[ ._-]+.+)\.(?:mkv|mp4|avi)$~iD', $file, $match)
            || preg_match_all('~(?<![a-z0-9])(?:'.$episode.'|(?:e|ep|episode|folge|staffel|season|s)[ ._-]*\d{1,4})(?![a-z0-9])~i', $header) !== 1) {
            return null;
        }
        $name = $match[1];
        $category = self::seriesCategory(Category::OTHER_MISC, $name, '');

        return $category !== Category::OTHER_MISC && self::titleDecision($category, $name, '') === 'accepted' ? $name : null;
    }

    /** Fixed diagnostic keys, never use arbitrary title text as a metric. */
    public static function trackedSeries(string $title): ?string
    {
        return preg_match('~(?<![a-z0-9])(family[ ._-]*guy|one[ ._-]*piece)(?![a-z0-9])~i', $title, $m)
            ? (strtolower($m[1][0]) === 'f' ? 'family_guy' : 'one_piece') : null;
    }

    // Classification only. The caller must still check payload, language, group and password.
    public static function seriesCategory(int $category, string $title, string $source): int
    {
        if ($category !== Category::OTHER_MISC && ! in_array($category, self::CATEGORIES, true)) {
            return $category;
        }
        if (preg_match('~(?<![a-z0-9])(?:movie|film|manga|comic|ost|ova|live[ ._-]*action|the[ ._-]+movie)(?![a-z0-9])~i', $title.' '.$source)) {
            return $category;
        }
        foreach ([$title, $source] as $name) {
            if (! preg_match('~(?<![a-z0-9])(family[ ._-]*guy|one[ ._-]*piece)(?=[ ._()\[\]-])(.+)~i', $name, $match)) {
                continue;
            }
            $onePiece = str_starts_with(strtolower($match[1]), 'one');
            $episode = ltrim($match[2], " ._-[(");
            // A year disambiguates a series only when followed by an explicit season.
            $episode = preg_replace('~^(?:19|20)\d{2}[ ._()\[\]-]+(?=(?:s|staffel|season)[ ._-]*\d)~i', '', $episode);
            $absolute = $onePiece && preg_match('~^(?:(?:e|ep|episode|folge)[ ._-]*)?(?!19\d\d|20\d\d)(?!0{2,4}(?!\d))\d{2,4}(?:v[1-9]\d?)?(?![a-z0-9]|[ ._-]*(?:/|bit\b|[pi]\b|fps\b|of\b|mb\b|gb\b|kbps\b|x\d))~i', $episode);
            if (! $absolute && ! preg_match('~^(?:s\d{1,3}(?:[ ._-]?e\d{1,4})*|\d{1,2}x\d{1,3}|(?:staffel|season|episode|folge)[ ._-]*\d{1,4})(?![a-z0-9])~i', $episode)) {
                continue;
            }
            if (self::titleDecision(Category::TV_ANIME, $name, '') !== 'accepted') {
                continue;
            }
            if ($onePiece && ($absolute || preg_match('~(?:^|[ ._-])(?:anime|s\d{1,3}e\d{3,4})(?![a-z0-9])~i', $episode))) {
                return Category::TV_ANIME;
            }
            if ($category >= 5000 && ! in_array($category, [Category::TV_OTHER, Category::TV_DOCU, Category::TV_ANIME], true)) {
                return $category;
            }
            if ($onePiece && $category === Category::TV_ANIME) {
                return $category;
            }
            return match (true) {
                (bool) preg_match('~(?<![a-z0-9])(?:2160[pi]|4k|uhd)(?![a-z0-9])~i', $name) => Category::TV_UHD,
                (bool) preg_match('~(?<![a-z0-9])(?:1080[pi]|720[pi]|hdtv)(?![a-z0-9])~i', $name) => Category::TV_HD,
                (bool) preg_match('~(?<![a-z0-9])(?:480[pi]|576[pi]|dvdrip)(?![a-z0-9])~i', $name) => Category::TV_SD,
                default => Category::TV_OTHER,
            };
        }
        return $category;
    }

    public static function allows(int $category, string $title, string $source, int $size, int $files, string $group = '', int $password = 0, string $audio = ''): bool
    {
        return self::decision($category, $title, $source, $size, $files, $group, $password, $audio) === 'accepted';
    }

    public static function decision(int $category, string $title, string $source, int $size, int $files, string $group = '', int $password = 0, string $audio = ''): string
    {
        if ($password > 0) {
            return 'password';
        }
        if (! in_array($category, self::CATEGORIES, true)) {
            return $category === Category::OTHER_HASHED ? 'hashed' : 'category';
        }
        if (self::excludedGroup($group)) {
            return 'group';
        }

        $minimum = $category < 3000 ? 300_000_000 : 100_000_000;
        if ($files < 1 || ($files === 1 && (self::auxiliary($source) || self::auxiliary($title)))) {
            return 'auxiliary';
        }
        if ($size < $minimum) {
            return $category < 3000 ? 'film_size' : 'tv_size';
        }

        return self::titleDecision($category, $title, $source, $audio);
    }

    /** Header evidence only. Admission still requires the full decision above. */
    public static function titleDecision(int $category, string $title, string $source, string $audio = ''): string
    {
        $text = $title.' '.$source;
        if (preg_match('~(?<![\pL\pN])(?:xxx|porn\w*|adult|erotik|erotica|hentai|sex|hardcore|onlyfans|18plus|audiobook|hörbuch|hoerbuch|podcast|soundtrack|ost|musicvideo|musikvideo|audio[ ._-]*only|tonspur|subpack|subfix|untertitel\w*|sample|trailer|sports?|bundesliga|ufc|wwe|nba|nfl|formula[ ._-]?1)(?![\pL\pN])|\.(?:mp3|flac|m4a|m4b|wav|ogg|srt|idx|sub|epub|pdf|exe|apk)\b~iu', $text) !== 0) {
            return 'blocked';
        }

        // Prefer track metadata when the track language is known.
        $audio = trim(preg_replace('~\b(?:und|unknown|undefined|zxx|n/a)\b~i', '', $audio) ?? '', " \t,;/");
        if ($audio !== '' && ! preg_match('~\b(?:de|ger|deu|german|deutsch)\b~i', $audio)) {
            return 'audio';
        }

        $reason = 'language';
        foreach ([$title, $source] as $name) {
            $name = preg_replace('~\balt\.binaries\.[\w.-]+|(?:subtitles?|subs?|ut|omu)[ ._:=\-]*(?:german|deutsch|deu|ger)\b~i', ' ', $name) ?? '';
            if ($audio === '' && (! GermanContent::matches($name) || preg_match('~(?:german|deu|ger|deutsch)[ ._-]*(?:sub(?:s|bed|titles?)?|ut|untertitel)|\b(?:omu|german[ ._-]*forced)\b~i', $name))) {
                continue;
            }
            if ($audio === '' && preg_match('~^(?:the[ ._-]+|a[ ._-]+)?german[ ._-]+[a-z]{3,}[ ._-]+(?:19|20)\d{2}\b~i', $name)
                && ! GermanContent::matches(substr($name, (int) stripos($name, 'german') + 6))) {
                continue;
            }
            if ($reason === 'language') {
                $reason = 'video';
            }
            if (! preg_match('~(?<![a-z0-9])(?:480[pi]|576[pi]|720[pi]|1080[pi]|2160[pi]|4k|uhd|[xh][ ._-]?26[45]|hevc|avc|xvid|divx|blu[ ._-]?ray|bd(?:rip|remux)|dvd(?:rip|scr|[59])?|web[ ._-]?(?:dl|rip)|hdtv|mkv|mp4|avi|m2ts)(?![a-z0-9])~i', $name)) {
                continue;
            }
            if ($category < 3000 || in_array($category, [Category::TV_DOCU, Category::TV_ANIME], true)
                || preg_match('~(?<![a-z0-9])(?:s\d{1,3}(?:[ ._-]?e\d{1,4})*|\d{1,2}x\d{1,3}|(?:staffel|season|episode|folge)[ ._-]*\d+|complete)(?![a-z0-9])~i', $name)) {
                return 'accepted';
            }
            $reason = 'episode';
        }

        return $reason;
    }
}
