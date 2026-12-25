<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Binaries\HeaderParser;

final class UploadSearch
{
    private array $keys = [];
    private array $scores = [];
    private array $hits = [];
    public array $stats = ['stride_predictions' => 0, 'id_hits' => 0, 'par_headers' => 0];

    public function __construct(private HeaderParser $parser) {}

    /** Mask variable numeric fields but keep a nontrivial local token and domain. */
    public static function family(string $id): ?string
    {
        $parts = explode('@', trim($id, '<> '));
        if (count($parts) !== 2 || ! $parts[1] || strlen($id) > 1024) {
            return null;
        }
        $token = preg_replace('/\d+/', '#', $parts[0]);
        if (! str_contains($token, '#') || strlen(preg_replace('/[^a-zA-Z]/', '', $token)) < 6) {
            return null;
        }

        return hash('sha256', $token.'@'.strtolower($parts[1]));
    }

    public function seed(string $id): void
    {
        if ($key = self::family($id)) {
            $this->keys[$key] = true;
        }
    }

    /** Infer a signed article stride from consecutive known positions. */
    public static function predict(array $slots, int $gap): ?int
    {
        $map = array_column($slots, 'num', 'slot');
        ksort($map, SORT_NUMERIC);
        $steps = [];
        foreach ($map as $i => $n) {
            if (isset($map[$i - 1]) && $n !== $map[$i - 1]) {
                $step = $n - $map[$i - 1];
                $steps[$step] = ($steps[$step] ?? 0) + 1;
            }
        }
        if (isset($map[$gap - 1], $map[$gap + 1])) {
            return intdiv($map[$gap - 1] + $map[$gap + 1], 2);
        }
        if (! $steps) {
            return null;
        }
        arsort($steps);
        $step = array_key_first($steps);

        return isset($map[$gap - 1]) ? $map[$gap - 1] + $step : $map[$gap + 1] - $step;
    }

    public static function parity(string $subject): bool
    {
        return (bool) preg_match('/\.par2\b/i', $subject);
    }

    public function consider(array $rows, string $group, ?int $prediction = null, ?array $anchor = null): void
    {
        foreach ($rows as $row) {
            $id = trim($row['Message-ID'] ?? '', '<> ');
            $num = (int) ($row['Number'] ?? 0);
            $par = self::parity($row['Subject'] ?? '');
            $family = isset($this->keys[self::family($id) ?? '']);
            $distance = $prediction === null ? PHP_INT_MAX : abs($num - $prediction);
            $timed = false;
            if ($anchor && ! empty($row['Date']) && ! empty($anchor['Date'])) {
                $a = is_numeric($anchor['Date']) ? (int) $anchor['Date'] : strtotime($anchor['Date']);
                $b = is_numeric($row['Date']) ? (int) $row['Date'] : strtotime($row['Date']);
                $timed = $a && $b && abs($a - $b) <= 30 && ! empty($row['Bytes']) && ! empty($anchor['Bytes'])
                    && abs((int) $row['Bytes'] - (int) $anchor['Bytes']) < 65536;
            }
            if (! $id || ! $num || (! $timed && ! $family && ! $par && $distance > 16)) {
                continue;
            }
            $this->parser->reset();
            if ($this->parser->parse([$row], $group)['blacklisted']) {
                continue;
            }
            $this->stats['id_hits'] += (int) $family;
            $this->stats['par_headers'] += (int) $par;
            $score = ($family ? 500 : 0) + ($par ? ($anchor !== null ? 300 : 40) : 0) + max(0, 100 - $distance);
            if ($anchor && $id !== trim($anchor['Message-ID'] ?? '', '<> ')) {
                $score += (int) (! empty($row['From']) && $row['From'] === ($anchor['From'] ?? null)) * 30;
                $score += (int) (abs((int) ($row['Bytes'] ?? 0) - (int) ($anchor['Bytes'] ?? 0)) < 65536) * 10;
            }
            if ($score > ($this->scores[$id] ?? 0)) {
                $this->scores[$id] = $score;
                $this->hits[$id] = $row;
            }
        }
    }

    public function candidates(GroupMetadataIndex $index, ParityEvidence $parity): array
    {
        arsort($this->scores);
        $result = [];
        $par = 0;
        foreach ($this->scores as $id => $score) {
            $row = $this->hits[$id];
            if (self::parity($row['Subject'] ?? '')) {
                if ($parity->seen($id) || ++$par > 32) {
                    continue;
                }
            } elseif ($index->known((string) $id)) {
                continue;
            }
            $result[(int) $row['Number']] = $row;
            if (count($result) >= 96) {
                break;
            }
        }

        return $result;
    }
}
