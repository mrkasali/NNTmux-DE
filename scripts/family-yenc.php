<?php

declare(strict_types=1);

use App\Enums\CollectionFileCheckStatus as Status;
use App\Services\Binaries\{BinaryHandler, CollectionHandler, HeaderParser, PartHandler, SegmentSubject};
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\{ArticlePool, FamilyProof};
use App\Services\YencService;
use App\Support\GermanVideo;
use Illuminate\Support\Facades\DB;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require_once __DIR__.'/../app/Services/Yenc/FamilyProof.php';

const GROUP_NAME = 'alt.binaries.hdtv.german';
const CANDIDATES = 33550;

function snapshot(bool $lock): array
{
    $query = static fn ($q) => $lock ? $q->lockForUpdate() : $q;
    $c = $query(DB::table('collections')->where('id', 146467)->where('groups_id', 53)
        ->whereNull('releases_id')->where('totalfiles', 224)->where('filecheck', Status::PendingCompletion->value))->first();
    $files = $query(DB::table('binaries')->where('collections_id', 146467))->get();
    if (!$c || count($files) !== 1 || (int) $files[0]->totalparts !== 261 || (int) $files[0]->currentparts !== 1
        || (GermanVideo::trackedSeries($c->subject) !== 'family_guy' && GermanVideo::trackedSeries($files[0]->name) !== 'family_guy')) {
        throw new RuntimeException('Target changed; no writes');
    }
    $parts = $query(DB::table('parts')->where('binaries_id', $files[0]->id))->get();
    if (count($parts) !== 1) {
        throw new RuntimeException('Anchor changed');
    }

    return [(int) $files[0]->id, $files[0]->name, (int) $parts[0]->number, (int) $parts[0]->partnumber,
        trim($parts[0]->messageid, '<> '), $c->subject, $c->fromname];
}

function commitFile(array $target, array $verified): void
{
    DB::transaction(static function () use ($target, $verified) {
        if (snapshot(true) !== $target) {
            throw new RuntimeException('Concurrent update');
        }
        $insert = [];
        foreach ($verified as $slot => $p) {
            if ($slot === $target[3]) {
                continue;
            }
            $insert[] = ['binaries_id'=>$target[0], 'partnumber'=>$slot, 'messageid'=>$p['mid'],
                'number'=>$p['num'], 'size'=>$p['bytes']];
        }
        // Never move, replace or detach parts from another binary.
        $owned = DB::table('parts as p')->join('binaries as b', 'b.id', '=', 'p.binaries_id')
            ->join('collections as c', 'c.id', '=', 'b.collections_id')->where('c.groups_id', 53)
            ->whereIn('p.number', array_column($insert, 'number'))->lockForUpdate()->first(['p.number']);
        if ($owned || count($insert) !== 260 || !DB::table('parts')->insert($insert)
            || !(new BinaryHandler)->refreshAggregates([$target[0]])
            || !(new CollectionHandler)->refreshAggregates([146467])) {
            throw new RuntimeException('Ownership conflict or storage error');
        }
        $stored = DB::table('parts')->where('binaries_id', $target[0])->orderBy('partnumber')->get();
        if (count($stored) !== 261) {
            throw new RuntimeException('Incomplete write');
        }
        foreach ($stored as $i => $p) {
            $expected = $verified[$i + 1];
            if ((int) $p->partnumber !== $i + 1 || (int) $p->number !== $expected['num']
                || trim($p->messageid, '<> ') !== trim($expected['mid'], '<> ')) {
                throw new RuntimeException('Readback mismatch');
            }
        }
    });
}

if (!config('nntmux.german_video_only') || PHP_INT_SIZE < 8) {
    throw new RuntimeException('Strict mode required');
}
$client = null;
$disconnect = static function () use (&$client) {
    try {
        $client?->doQuit();
    } catch (Throwable) {
    }
    $client = null;
};
$connect = static function () use (&$client) {
    if (!$client) {
        $client = new NNTPService;
        if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true
            || !is_array($client->selectGroup(GROUP_NAME))) {
            throw new RuntimeException('NNTP connection failed');
        }
    }
    return $client;
};
$decoder = app(YencService::class);
$probe = static function (string $job) use ($connect, $disconnect, $decoder): array {
    [$id, $slot, $limit] = json_decode($job, true, 8, JSON_THROW_ON_ERROR);
    $result = ['mid'=>hash('sha256', $job), 'bytes'=>0, 'entry'=>null];
    try {
        $raw = $connect()->conflictBody($id, $limit);
        if (!$raw) {
            throw new RuntimeException('Body not available');
        }
    } catch (Throwable) {
        $disconnect();
        return $result;
    }
    $result['bytes'] = strlen($raw);
    try {
        $result['entry'] = FamilyProof::evidence($raw, $slot, $decoder);
    } catch (RuntimeException) {
        $result['entry'] = 'invalid';
    }
    return $result;
};
if (($argv[1] ?? '') === '--worker') {
    // Workers receive only parent-reserved jobs, never touch the checkpoint or commit.
    try {
        while (($line = fgets(STDIN, 2048)) !== false) {
            $job = base64_decode(trim($line), true);
            if (!$job) {
                break;
            }
            fwrite(STDOUT, json_encode($probe($job), JSON_THROW_ON_ERROR)."\n");
            fflush(STDOUT);
        }
    } finally {
        $disconnect();
    }
    return;
}
if (!config('nntmux.german_video_only') || PHP_INT_SIZE < 8
    || !DB::table('usenet_groups')->where('id', 53)->where('name', GROUP_NAME)->where('active', 1)->exists()) {
    throw new RuntimeException('Strict mode or group mismatch');
}
umask(0077);
$dir = storage_path('app/private/yenc-index');
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    throw new RuntimeException('No state directory');
}
$path = $dir.'/family-146467-v1.sqlite';
$lock = fopen($path.'.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    throw new RuntimeException('Already running');
}
$target = snapshot(false);
[$bid, $name, $num, $slot, $mid] = $target;
$db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE IF NOT EXISTS progress (id INTEGER PRIMARY KEY, fingerprint TEXT, cursor INTEGER);
    CREATE TABLE IF NOT EXISTS jobs (num INTEGER PRIMARY KEY, mid TEXT UNIQUE, slot INTEGER, bytes INTEGER,
    status TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0, proof TEXT)");
$get = static function ($lo, $hi) use ($connect, $disconnect) {
    for ($i = 0; $i < 3; $i++) {
        try {
            $rows = $connect()->getXOVER("$lo-$hi");
            if (is_array($rows) && $rows) {
                return array_values($rows);
            }
        } catch (Throwable) {
        }
        $disconnect();
        sleep($i + 1);
    }
    throw new RuntimeException('Overview failed; progress retained');
};
$budget = new FamilyProof;
$parser = new HeaderParser;
try {
    $row = $get($num, $num)[0];
    $m = SegmentSubject::parse($row['Subject'] ?? '');
    $time = strtotime($row['Date'] ?? '');
    $poster = $row['From'] ?? '';
    if (!$time || !$poster || !$m || (int) $row['Number'] !== $num || $m[1] !== $name
        || (int) $m[2] !== $slot || (int) $m[3] !== 261 || trim($row['Message-ID'] ?? '', '<> ') !== $mid
        || !$parser->parse([$row], GROUP_NAME)['headers']) {
        throw new RuntimeException('Unverified or filtered anchor');
    }
    $fingerprint = hash('sha256', serialize([$target, $poster, $time]));
    $progress = $db->query('SELECT * FROM progress WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    if (!$progress) {
        $limit = $budget->reserve((int) ($row['Bytes'] ?? $row[':bytes'] ?? 0));
        if ($limit <= 0) {
            throw new RuntimeException('Anchor size');
        }
        $proof = FamilyProof::evidence($connect()->conflictBody($mid, $limit) ?? '', $slot, $decoder);
        $db->beginTransaction();
        $db->prepare('INSERT INTO progress VALUES(1,?,?)')->execute([$fingerprint, $num - 50000]);
        $db->prepare("INSERT INTO jobs(num,mid,slot,bytes,status,proof) VALUES(?,?,?,?,'anchor',?)")
            ->execute([$num, $mid, $slot, $limit - 8192, json_encode($proof, JSON_THROW_ON_ERROR)]);
        $db->commit();
    } elseif ($progress['fingerprint'] !== $fingerprint) {
        throw new RuntimeException('Wrong checkpoint');
    }
    $anchor = json_decode($db->query("SELECT proof FROM jobs WHERE status='anchor'")->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
    $add = $db->prepare('INSERT INTO jobs(num,mid,slot,bytes,status) VALUES(?,?,?,?,?)');
    $hi = $num + 50000;
    for ($start = (int) ($progress['cursor'] ?? $num - 50000); $start <= $hi; $start = $end + 1) {
        $end = min($hi, $start + 1999);
        $rows = $get($start, $end);
        $parser->reset();
        $db->beginTransaction();
        foreach ($rows as $h) {
            $n = (int) ($h['Number'] ?? 0);
            if ($n < $start || $n > $end || ($h['From'] ?? '') !== $poster || abs(strtotime($h['Date'] ?? '') - $time) > 7200) {
                continue;
            }
            $m = SegmentSubject::parse($h['Subject'] ?? '');
            if (!$m || (int) $m[3] !== 261 || $m[1] === $name) {
                continue;
            }
            $parsed = $parser->parse([$h], GROUP_NAME)['headers'][0] ?? null;
            $bytes = (int) ($parsed['Bytes'] ?? 0);
            $id = trim($h['Message-ID'] ?? '');
            $valid = $parsed && !PartHandler::validationError($parsed) && $bytes > 0 && $bytes <= 2097152
                && preg_match('/\A<?[^<>\s@]+@[^<>\s@]+>?\z/', $id);
            $add->execute([$n, $valid ? $id : null, (int) $m[2], $bytes, $valid ? 'pending' : 'excluded']);
        }
        $db->prepare('UPDATE progress SET cursor=? WHERE id=1')->execute([$end + 1]);
        $db->commit();
        echo 'Headers '.($end - $num + 50001).PHP_EOL;
    }
    $count = (int) $db->query("SELECT COUNT(*) FROM jobs WHERE status!='anchor'")->fetchColumn();
    if ($count !== CANDIDATES) {
        throw new RuntimeException("Candidate set changed ($count), no merge");
    }
    $update = $db->prepare('UPDATE jobs SET status=?, proof=?, attempts=attempts+1 WHERE num=?');
    $server = config('nntmux_nntp.use_alternate_nntp_server') ? 'alternate' : 'main';
    $width = (int) config("nntmux_nntp.{$server}_nntp_connections") >= 50 && function_exists('proc_open') ? 4 : 1;
    $pool = new ArticlePool($width, [PHP_BINARY, __FILE__, '--worker']);
    $jobs = FamilyProof::candidates($db, $anchor['size']);
    $failures = $parallel = $checked = $received = 0;
    try {
        foreach ($budget->batches($jobs, $width) as $batch) {
            $results = $pool->fetch($batch, $probe);
            $parallel += (int) (count($batch) > 1);
            $db->beginTransaction();
            foreach ($batch as $index => $job) {
                [, $position, $limit, $number] = json_decode($job, true, 8, JSON_THROW_ON_ERROR);
                $result = $results[$index];
                $e = $result['entry'];
                if ($result['mid'] !== hash('sha256', $job) || $result['bytes'] > $limit
                    || (is_array($e) && $e['slot'] !== $position)) {
                    throw new RuntimeException('Unexpected worker response');
                }
                $received += $result['bytes'];
                $checked++;
                if ($e === null) {
                    $failures++;
                    $update->execute(['pending', null, $number]);
                    continue;
                }
                $status = 'invalid';
                if (is_array($e)) {
                    $status = $anchor['identity'] === $e['identity'] && $anchor['size'] === $e['size'] ? 'match' : 'different';
                }
                $update->execute([$status, $status === 'match' ? json_encode($e, JSON_THROW_ON_ERROR) : null, $number]);
            }
            $db->commit();
            if ($failures >= 3) {
                break;
            }
        }
    } finally {
        $pool->close();
    }
    $stats = $db->query('SELECT status, COUNT(*) FROM jobs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    echo 'FamilyScan '.json_encode(['candidates'=>$count, 'reserved'=>$budget->used(), 'failed'=>$failures,
        'width'=>$width, 'parallel_batches'=>$parallel, 'attempted'=>$checked, 'body_bytes'=>$received, 'status'=>$stats]).PHP_EOL;
    if (($stats['pending'] ?? 0) > 0 || ($stats['match'] ?? 0) !== 260 || ($stats['invalid'] ?? 0) > 0
        || ($stats['excluded'] ?? 0) > 0) {
        echo "No merge: incomplete, ambiguous or excluded articles\n";
        return;
    }
    $entries = [];
    foreach ($db->query("SELECT * FROM jobs WHERE status IN ('anchor','match')", PDO::FETCH_ASSOC) as $job) {
        $e = json_decode($job['proof'], true, 16, JSON_THROW_ON_ERROR);
        if ((int) $job['slot'] !== $e['slot']) {
            throw new RuntimeException('Wrong slot');
        }
        $entries[] = $e + ['num'=>(int) $job['num'], 'mid'=>$job['mid'], 'bytes'=>(int) $job['bytes']];
    }
    $verified = FamilyProof::verify($entries, $slot, $mid);
    if (getenv('NNTMUX_FAMILY_APPLY') === '146467') {
        commitFile($target, $verified);
        echo "Verified and committed 260 additional slots\n";
    } else {
        echo "Verified only; database unchanged\n";
    }
} finally {
    $disconnect();
    fclose($lock);
}
