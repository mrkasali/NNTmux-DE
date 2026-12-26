<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\ArticlePool;
use App\Services\Yenc\RepairBatch;
use PHPUnit\Framework\TestCase;

final class RepairBatchTest extends TestCase
{
    public function test_limits_are_shared_and_not_reset_between_chunks(): void
    {
        $batch = new RepairBatch(50);
        self::assertSame(-1, $batch->reserve(2097153));
        for ($i = 0; $i < 200; $i++) {
            self::assertGreaterThan(0, $batch->reserve(500));
        }
        self::assertSame(0, $batch->reserve(1));
        self::assertSame([789 => 'Prueflimit'], iterator_to_array($batch->check([789 => ['Bytes' => 100]], [])));
        self::assertSame(1, $batch->metrics()['Batch mit Anfragelimit']);
        self::assertSame(0, $batch->metrics()['Batch mit Byte-Limit']);
        $batch = new RepairBatch(50);
        for ($i = 0; $i < 32; $i++) {
            self::assertSame(2097152, $batch->reserve(2097152 - 8192));
        }
        self::assertSame(0, $batch->reserve(1));
        self::assertSame(67108864, RepairBatch::BYTES);
        self::assertSame(1, $batch->metrics()['Batch mit Byte-Limit']);
        self::assertSame(0, $batch->metrics()['Batch mit Anfragelimit']);
    }

    public function test_parallel_results_keep_request_order_across_batches(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('No process support');
        }
        $pool = new ArticlePool(4, [PHP_BINARY, '-r', <<<'PHP'
while ($line = fgets(STDIN)) {
    $id = base64_decode(trim($line));
    echo json_encode(['entry'=>$id, 'bytes'=>1, 'mid'=>hash('sha256', $id), 'pid'=>getmypid()])."\n";
    fflush(STDOUT);
}
PHP]);
        try {
            foreach ([['a', 'b', 'c', 'd'], ['e', 'f'], ['g', 'h', 'i', 'j']] as $jobs) {
                $results = $pool->fetch($jobs, fn ($id) => ['entry' => $id, 'pid' => getmypid()]);
                self::assertSame($jobs, array_column($results, 'entry'));
                self::assertCount(count($jobs), array_unique(array_column($results, 'pid')));
            }
        } finally {
            $pool->close();
        }
    }
}
