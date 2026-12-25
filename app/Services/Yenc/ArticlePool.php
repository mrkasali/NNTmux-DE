<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use RuntimeException;

/** Parent fetches one article alongside persistent CLI workers. Only metadata crosses pipes. */
final class ArticlePool
{
    private array $workers = [];

    public function __construct(private int $width, private array $command) {}

    public function fetch(array $ids, callable $local): array
    {
        if (! $ids || count($ids) > $this->width) {
            throw new RuntimeException('Invalid batch size');
        }
        $first = array_shift($ids);
        foreach ($ids as $i => $id) {
            if (! isset($this->workers[$i])) {
                $process = proc_open($this->command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
                if (! is_resource($process)) {
                    throw new RuntimeException('Cannot start yEnc worker');
                }
                $this->workers[$i] = [$process, $pipes[0], $pipes[1]];
            }
            $line = base64_encode($id)."\n";
            if (fwrite($this->workers[$i][1], $line) !== strlen($line)) {
                throw new RuntimeException('Worker write failed');
            }
        }
        $results = [$local($first)];
        foreach ($ids as $i => $id) {
            $line = fgets($this->workers[$i][2], 2048);
            $result = $line ? json_decode($line, true) : null;
            if (! is_array($result) || ($result['mid'] ?? '') !== hash('sha256', $id)
                || ! is_int($result['bytes'] ?? null) || ! array_key_exists('entry', $result)) {
                throw new RuntimeException('Invalid worker response');
            }
            $results[] = $result;
        }

        return $results;
    }

    public function close(): void
    {
        foreach ($this->workers as [$process, $in, $out]) {
            fclose($in);
            fclose($out);
            proc_close($process);
        }
        $this->workers = [];
    }
}
