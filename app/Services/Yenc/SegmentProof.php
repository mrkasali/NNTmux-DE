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
            if (isset($frame->trailer['crc32'])) {
                $whole[] = strtolower($frame->trailer['crc32']);
            }
        }
        if ($total < 2 || $slot !== $total || $offset !== $this->bytes) {
            throw new RuntimeException('incomplete');
        }
        $this->crc = hash_final($crc);
        $this->digest = hash_final($md5, true);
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

    public function evidence(string $filename, string $data): void
    {
        if (preg_match('/\.sfv$/iD', $filename)) {
            foreach (explode("\n", $data) as $line) {
                if (preg_match('/^([^;\r\n].*?)[ \t]+([a-f0-9]{8})\s*$/iD', $line, $match)
                    && $match[1] === $this->name) {
                    $this->confirm('SFV', strtolower($match[2]) === $this->crc);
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
