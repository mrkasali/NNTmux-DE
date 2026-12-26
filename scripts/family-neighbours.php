<?php

declare(strict_types=1);

use App\Services\Binaries\{HeaderParser, PartHandler, SegmentSubject};
use App\Services\NNTP\NNTPService;
use App\Support\GermanVideo;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Read only. No BODY downloads, no requeueing, no release promotion.
$group = 'alt.binaries.hdtv.german';
if (!config('nntmux.german_video_only')) {
    exit(3);
}
$file = DB::table('collections as c')->join('usenet_groups as g', 'g.id', '=', 'c.groups_id')
    ->join('binaries as b', 'b.collections_id', '=', 'c.id')
    ->where('c.id', 146467)->where('g.id', 53)->where('g.name', $group)->whereNull('c.releases_id')
    ->where('b.totalparts', 261)->orderBy('b.id')->first(['b.id', 'b.name', 'c.subject']);
if (!$file || (GermanVideo::trackedSeries($file->subject) !== 'family_guy' && GermanVideo::trackedSeries($file->name) !== 'family_guy')) {
    exit("Family Guy collection changed, check series report\n");
}
$known = DB::table('parts')->where('binaries_id', $file->id)->orderBy('partnumber')->get(['number', 'partnumber', 'messageid']);
if (!$known->count()) {
    exit("Missing local anchor\n");
}
$anchor = $known[0];
$number = (int) $anchor->number;
$slots = [];
foreach ($known as $part) {
    $slots[(int) $part->partnumber] = trim($part->messageid, '<> ');
}
$client = new NNTPService;
if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
    exit(5);
}
try {
    $info = $client->selectGroup($group);
    if (!is_array($info) || !isset($info['first'], $info['last'])) {
        exit(6);
    }
    $probe = $client->getXOVER("$number-$number");
    $row = is_array($probe) && count($probe) === 1 ? reset($probe) : [];
    $m = SegmentSubject::parse($row['Subject'] ?? '');
    $time = strtotime($row['Date'] ?? '');
    $poster = $row['From'] ?? '';
    if (!$time || !$poster || !$m || (int) $row['Number'] !== $number || $m[1] !== $file->name
        || (int) $m[2] !== (int) $anchor->partnumber || (int) $m[3] !== 261
        || trim($row['Message-ID'] ?? '', '<> ') !== $slots[(int) $anchor->partnumber]) {
        exit("Unverified Family Guy anchor\n");
    }
    $lo = max((int) $info['first'], $number - 50000);
    $hi = min((int) $info['last'], $number + 50000);
    $stats = ['headers'=>0, 'failed_blocks'=>0, 'family_subjects'=>0, 'other_subject_same_total'=>0,
        'same_poster_no_counter'=>0, 'different_poster_or_date'=>0, 'local_slots'=>count($slots)];
    $parser = new HeaderParser;
    $ids = array_flip($slots);
    $found = $conflicts = [];
    for ($start = $lo; $start <= $hi; $start = $end + 1) {
        $end = min($hi, $start + 4999);
        $rows = $client->getXOVER("$start-$end");
        if (!is_array($rows) || !$rows) {
            if (++$stats['failed_blocks'] >= 3) {
                break;
            }
            continue;
        }
        $matches = [];
        foreach ($rows as $row) {
            if (!isset($row['Number']) || $row['Number'] < $start || $row['Number'] > $end) {
                continue;
            }
            $stats['headers']++;
            $subject = $row['Subject'] ?? '';
            if (GermanVideo::trackedSeries($subject) === 'family_guy') {
                $stats['family_subjects']++;
            }
            $near = ($row['From'] ?? '') === $poster && abs(strtotime($row['Date'] ?? '') - $time) <= 7200;
            $m = SegmentSubject::parse($subject);
            if (!$m && $near) {
                $stats['same_poster_no_counter']++;
            }
            if (!$m || (int) $m[3] !== 261) {
                continue;
            }
            if ($m[1] !== $file->name) {
                $stats['other_subject_same_total'] += (int) $near;
            } elseif (!$near) {
                $stats['different_poster_or_date']++;
            } else {
                $matches[] = $row;
            }
        }
        $parser->reset();
        foreach ($parser->parse($matches, $group)['headers'] as $row) {
            if (PartHandler::validationError($row) !== null || (int) $row['Bytes'] <= 0) {
                continue;
            }
            $slot = (int) $row['matches'][2];
            $id = trim($row['Message-ID'], '<> ');
            if (isset($ids[$id]) && $ids[$id] !== $slot) {
                $conflicts[$ids[$id]] = $conflicts[$slot] = true;
            }
            if (($slots[$slot] ?? $found[$slot] ?? $id) !== $id) {
                $conflicts[$slot] = true;
            }
            $ids[$id] = $slot;
            $found[$slot] = $id;
        }
    }
    $stats['candidate_slots'] = count(array_diff_key($found, $slots, $conflicts));
    $stats['conflicts'] = count($conflicts);
    $stats['missing_without_candidate'] = 261 - count($slots) - $stats['candidate_slots'];
    echo 'Family Guy 146467 '.json_encode($stats, JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $client->doQuit();
}
