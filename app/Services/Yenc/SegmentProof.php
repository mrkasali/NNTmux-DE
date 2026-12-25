<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\YencService;
use RuntimeException;

/** Verify a complete file in slot order without persisting NNTP bodies. */
final class SegmentProof
{
    private string $name = '';
    private int $bytes = 0;
    private string $crc;
    private string $digest;
    private string $sha256;
    private array $sources = [];

    public static function checkCollections(array $collections, int $expected): void
    {
        if ($expected < 2 || count($collections) !== $expected || count(array_unique(array_column($collections, 'fromname'))) !== 1
            || trim((string) $collections[0]->fromname) === '' || count(array_unique(array_column($collections, 'totalfiles'))) !== 1) {
            throw new RuntimeException('state, poster or file count');
        }
        $times = array_map(static fn ($row) => strtotime((string) $row->date), $collections);
        if (min($times) <= 0 || max($times) - min($times) > 900) {
            throw new RuntimeException('upload window >15min or unknown');
        }
    }

    public function __construct(iterable $articles, int $total, YencService $decoder)
    {
        $crc = hash_init('crc32b');
        $md5 = hash_init('md5');
        $sha = hash_init('sha256');
        $whole = [];
        $offset = $slot = 0;
        foreach ($articles as $raw) {
            $frame = ArticleFrame::parse($raw);
            if (! $frame || ! $frame->part || (int) ($frame->header['part'] ?? 0) !== ++$slot
                || (int) ($frame->header['total'] ?? $total) !== $total
                || (int) ($frame->part['begin'] ?? 0) !== $offset + 1) {
                throw new RuntimeException('range');
            }
            $name = $frame->header['name'] ?? '';
            $size = (int) ($frame->header['size'] ?? 0);
            if ($slot === 1) {
                $this->name = $name;
                $this->bytes = $size;
            }
            if (trim($name) === '' || $name !== $this->name || $size !== $this->bytes) {
                throw new RuntimeException('identity');
            }
            $part = $decoder->decode($raw);
            if (! is_string($part) || $part === '') {
                throw new RuntimeException('part');
            }
            $offset += strlen($part);
            hash_update($crc, $part);
            hash_update($md5, $part);
            hash_update($sha, $part);
            if (isset($frame->trailer['crc32'])) {
                $whole[] = self::crcValue($frame->trailer['crc32']);
            }
        }
        if ($total < 2 || $slot !== $total || $offset !== $this->bytes) {
            throw new RuntimeException('incomplete');
        }
        $this->crc = hash_final($crc);
        $this->digest = hash_final($md5, true);
        $this->sha256 = hash_final($sha);
        foreach ($whole as $value) {
            $this->confirm('yEnc', $value === $this->crc);
        }
    }

    private function confirm(string $source, bool $matches): void
    {
        if (! $matches) {
            throw new RuntimeException('conflict-'.$source);
        }
        $this->sources[$source] = true;
    }

    public function sources(): array
    {
        return array_keys($this->sources);
    }

    private static function crcValue(string $value): string
    {
        if (! preg_match('/\A[0-9a-f]{1,8}\z/i', $value)) {
            throw new RuntimeException('invalid CRC format');
        }

        return str_pad(strtolower($value), 8, '0', STR_PAD_LEFT);
    }

    /** A companion's own checksum never certifies the candidate. */
    public function companion(iterable $articles, int $total, YencService $decoder): string
    {
        $name = $size = null;
        $data = '';
        $checks = [];
        $slot = 0;
        foreach ($articles as $raw) {
            $frame = ArticleFrame::parse($raw);
            $name ??= $frame->header['name'] ?? '';
            $size ??= (int) ($frame->header['size'] ?? 0);
            if (! $frame || $name === '' || $size < 1 || $size > 16777216 || $name !== $frame->header['name']
                || $size !== (int) $frame->header['size'] || (int) ($frame->part['begin'] ?? 1) !== strlen($data) + 1
                || (int) ($frame->header['part'] ?? 1) !== ++$slot
                || (int) ($frame->header['total'] ?? $total) !== $total || ($total > 1 && ! $frame->part)) {
                throw new RuntimeException('reference metadata');
            }
            $chunk = $decoder->decode($raw);
            if (! is_string($chunk) || $chunk === '' || strlen($data) + strlen($chunk) > $size) {
                throw new RuntimeException('reference size');
            }
            if (isset($frame->trailer['pcrc32']) && self::crcValue($frame->trailer['pcrc32']) !== hash('crc32b', $chunk)) {
                throw new RuntimeException('reference part CRC mismatch');
            }
            if (isset($frame->trailer['crc32'])) {
                $checks[] = self::crcValue($frame->trailer['crc32']);
            }
            $data .= $chunk;
        }
        if ($slot !== $total || strlen($data) !== $size) {
            throw new RuntimeException('reference incomplete');
        }
        if (array_diff($checks, [hash('crc32b', $data)])) {
            throw new RuntimeException('reference whole CRC mismatch');
        }
        $packet = str_starts_with($data, "PAR2\0PKT");
        if (! $checks && $total === 1 && ! isset($frame->trailer['pcrc32']) && ! $packet) {
            throw new RuntimeException('reference missing CRC');
        }
        $type = $packet ? 'par2' : strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($type, ['sfv', 'md5', 'sha256', 'par2'], true)) {
            return 'unknown';
        }
        $this->evidence('ref.'.$type, $data);

        return $type;
    }

    private function matchesName(string $value): bool
    {
        if (strlen($value) > 1 && $value[0] === '"' && str_ends_with($value, '"')) {
            $value = substr($value, 1, -1);
        }
        if (str_starts_with($value, './') || str_starts_with($value, '.\\')) {
            $value = substr($value, 2);
        }

        return $value === $this->name;
    }

    public function evidence(string $filename, string $data): void
    {
        if (preg_match('/\.(sfv|md5|sha256)$/iD', $filename, $ext)) {
            $format = strtolower($ext[1]);
            if (str_starts_with($data, "\xef\xbb\xbf")) {
                $data = substr($data, 3);
            }
            $data = str_replace("\r", "\n", $data);
            for ($start = 0; $start < strlen($data); $start = $end + 1) {
                $end = strpos($data, "\n", $start);
                $end = $end === false ? strlen($data) : $end;
                if ($end - $start > 8192) {
                    throw new RuntimeException('reference line too long');
                }
                $line = substr($data, $start, $end - $start);
                if ($format === 'sfv' && preg_match('/^([^;\r\n].*?)[ \t]+([a-f0-9]{8})\s*$/iD', $line, $match)
                    && $this->matchesName($match[1])) {
                    $this->confirm('SFV', strtolower($match[2]) === $this->crc);
                } elseif ($format !== 'sfv' && preg_match('/^([a-f0-9]{32}|[a-f0-9]{64}) [ *](.+)$/iD', $line, $match)
                    && $this->matchesName($match[2])) {
                    $this->confirm(strtoupper($format), strtolower($match[1]) === ($format === 'md5' ? bin2hex($this->digest) : $this->sha256));
                }
            }
        } elseif (preg_match('/\.par2$/iD', $filename)) {
            for ($p = 0; $p < strlen($data); $p += $length) {
                if (substr($data, $p, 8) !== "PAR2\0PKT" || strlen($data) - $p < 64) {
                    throw new RuntimeException('packet');
                }
                $length = unpack('P', $data, $p + 8)[1];
                if ($length < 64 || $length % 4 || $length > strlen($data) - $p
                    || md5(substr($data, $p + 32, $length - 32), true) !== substr($data, $p + 16, 16)) {
                    throw new RuntimeException('packet-hash');
                }
                if (substr($data, $p + 48, 16) !== "PAR 2.0\0FileDesc") {
                    continue;
                }
                $body = substr($data, $p + 64, $length - 64);
                $name = rtrim(substr($body, 56), "\0");
                if ($name === $this->name) {
                    $this->confirm('PAR2', unpack('P', $body, 48)[1] === $this->bytes
                        && substr($body, 16, 16) === $this->digest
                        && substr($body, 0, 16) === md5(substr($body, 32, 24).$name, true));
                }
            }
        }
    }
}
