<?php
use App\Services\Configuration\ConfigurationProvider;
use App\Services\NNTP\NNTPService;
use Illuminate\Support\Facades\DB;
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!config('nntmux.german_video_only')) throw new RuntimeException('Strikter Filter nicht aktiv');
$cfg = app(ConfigurationProvider::class);
$i = $cfg->ingestion();
echo gmdate('c')." Filter=strikt Modus=".$cfg->tmux()->backfillMode." TageModus=$i->backfillDaysMode Threads=$i->backfillThreads Menge=$i->backfillQuantity SafeRepair=".(int)$i->safePartRepair."\n";
$n = new NNTPService;
if ($n->doConnect(false, (bool)config('nntmux_nntp.use_alternate_nntp_server')) !== true) throw new RuntimeException('NNTP Verbindung fehlgeschlagen');
try {
    echo "Gruppe | Stichprobe | Anker_OK | Anker_fehlt | anderer_Anker | Fehler | Nummern_im_Fenster | ohne_Antwortzeile | passend_lokal | lokal_fehlend_innen | davor | danach\n";
    foreach (DB::table('usenet_groups')->where('active',1)->orderBy('id')->get() as $g) {
        $info = $n->selectGroup($g->name);
        if (!is_array($info) || !isset($info['first'],$info['last'])) { echo "$g->name GROUP Fehler\n"; continue; }
        $bins = DB::select("SELECT b.id,b.totalparts FROM collections c JOIN binaries b ON b.collections_id=c.id
            WHERE c.groups_id=? AND c.filecheck=19 AND b.currentparts>0 AND b.currentparts<b.totalparts
            ORDER BY c.id DESC,b.id LIMIT 48",[$g->id]);
        $s = array_fill(0,11,0);
        foreach (array_chunk($bins,6) as $block) {
            $b = $block[0];
            $anchor = DB::table('parts')->where('binaries_id',$b->id)->orderBy('partnumber')->first();
            if (!$anchor) continue;
            $s[0]++;
            $a = (int)$anchor->number;
            $lo = max((int)$info['first'],$a-128);
            $hi = min((int)$info['last'],$a+128);
            if ($a<$lo || $a>$hi) { $s[2]++; continue; }
            $rows = $n->getXOVER("$lo-$hi");
            if (!is_array($rows)) { $s[4]++; continue; }
            $map = [];
            foreach ($rows as $h) if (isset($h['Number']) && $h['Number'] >= $lo && $h['Number'] <= $hi) $map[(int)$h['Number']]=$h;
            $s[5]+=$hi-$lo+1;
            $s[6]+=$hi-$lo+1-count($map);
            if (!isset($map[$a])) { $s[2]++; continue; }
            $ref = $map[$a];
            if (empty($ref['Message-ID']) || trim($ref['Message-ID'],'<> ')!==trim($anchor->messageid,'<> ')) { $s[3]++; continue; }
            $pattern = '~^(.+\byEnc)\s+\((\d+)/(\d+)\)~i';
            if (!preg_match($pattern,$ref['Subject']??'',$m) || empty($ref['From']) || (int)$m[2] !== (int)$anchor->partnumber || (int)$m[3] !== (int)$b->totalparts) { $s[4]++; continue; }
            $s[1]++;
            $local = DB::table('parts')->where('binaries_id',$b->id)->pluck('partnumber')->flip();
            $seen = [];
            foreach ($map as $num=>$h) {
                if (($h['From']??'')!==$ref['From'] || !preg_match($pattern,$h['Subject']??'',$p) || $p[1]!==$m[1] || $p[3]!==$m[3]) continue;
                $part = (int)$p[2];
                if ($part<1 || $part>$b->totalparts || isset($seen[$part])) continue;
                $seen[$part]=true;
                $s[$local->has($part)?7:($num<$g->first_record?9:($num>$g->last_record?10:8))]++;
            }
        }
        echo "$g->name | ".implode(' | ',$s)." Start=$g->first_record_postdate\n";
    }
} finally { $n->doQuit(); }
echo "Ende. Fehlende XOVER-Zeilen sind keine Beweise fuer fehlende Dateisegmente.\n";
