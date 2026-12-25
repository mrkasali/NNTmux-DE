<?php
// Run from the repository root with docker compose exec -T web php < deploy/diagnostics/pending-de.php.
// Aggregates only. Matching archive names are clues, not authorization to merge.
use Illuminate\Support\Facades\DB;
use App\Services\Binaries\CollectionCompletion;
use App\Enums\CollectionFileCheckStatus;
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!config('nntmux.german_video_only')) throw new RuntimeException('Strikter Filter nicht aktiv');
$state = CollectionFileCheckStatus::PendingCompletion->value;
$ids = DB::table('collections')->where('filecheck',$state)->orderBy('id')->pluck('id')->all();
$names = DB::table('usenet_groups')->pluck('name','id');
echo gmdate('c')." Status 19: ".count($ids)." - Pruefung der lokalen Segmentnummern\n";
$totals = $byGroup = $archives = $split = [];
$n = $missing = $files = 0;
foreach (array_chunk($ids,100) as $page) {
    $page = implode(',',array_map('intval',$page));
    $rows = DB::select("SELECT c.id,c.groups_id,c.totalfiles,c.fromname,b.id bid,b.name,b.filenumber,b.totalparts,b.currentparts,
        (SELECT COUNT(DISTINCT p.partnumber) FROM parts p WHERE p.binaries_id=b.id AND p.partnumber BETWEEN 1 AND b.totalparts) actual
        FROM collections c LEFT JOIN binaries b ON b.collections_id=c.id
        WHERE c.filecheck=? AND c.id IN ($page) ORDER BY c.id",[$state]);
    $sets = [];
    foreach ($rows as $row) $sets[$row->id][] = $row;
    foreach ($sets as $set) {
        ++$n;
        $g = $names[$set[0]->groups_id] ?? 'unbekannt';
        $decl = (int)$set[0]->totalfiles;
        $check = new CollectionCompletion;
        $flags = $numbers = $stems = [];
        $count = 0;
        foreach ($set as $b) {
            if ($b->bid === null) continue;
            ++$count; ++$files;
            $num = (int)$b->filenumber; $want = (int)$b->totalparts; $have = (int)$b->actual;
            if ($have !== (int)$b->currentparts) $flags['Zaehlerabweichung']=1;
            if ($want < 1) $flags['Segmentzahl_ungueltig']=1;
            if ($have < $want) { $flags['Segmentluecke']=1; $missing += $want-$have; }
            if ($num>0) {
                if (isset($numbers[$num])) $flags['Doppelte_Dateinummer']=1;
                if ($decl>0 && $num>$decl) $flags['Nummer_ausserhalb']=1;
                $numbers[$num]=true;
            }
            if ($want>1 && $decl===0 && stripos((string)$b->name,'yEnc')===false) $flags['Moeglich_verkuerzter_Betreff']=1;
            if (preg_match('~"([^"]{6,}?)\.(part\d+\.rar|r\d{2,}|7z\.\d+|zip\.\d+)"~i',(string)$b->name,$m)) {
                $stem = strtolower($m[1]);
                $stems[$stem]=true;
                $key = hash('sha256',serialize([$g,$b->fromname,$decl,$stem]));
                if (isset($archives[$key]) && $archives[$key]!==$b->id) {
                    $split[$archives[$key]]=$split[$b->id]=true;
                }
                $archives[$key]=$b->id;
            }
            $check->add((string)$b->name,$num,$want,$have);
        }
        if (count($stems)>1) $flags['Mehrere_Archivnamen']=1;
        if (!$count) $flags['Ohne_Dateien']=1;
        if ($count<$decl) $flags['Zu_wenige_Dateien']=1;
        if ($count>$decl+1 && $decl>0) $flags['Zu_viele_Dateien']=1;
        if ($numbers && count($numbers)<$decl) $flags['Dateinummern_fehlen']=1;
        if ($check->eligible($decl,100)) $flags['Jetzt_vollstaendig']=1;
        elseif (!isset($flags['Segmentluecke'])) $flags['Blockiert_ohne_Segmentluecke']=1;
        $byGroup[$g] ??= [0,0,0,0];
        $byGroup[$g][0]++;
        $byGroup[$g][1]+=$flags['Segmentluecke']??0;
        $byGroup[$g][2]+=$flags['Blockiert_ohne_Segmentluecke']??0;
        $byGroup[$g][3]+=$flags['Jetzt_vollstaendig']??0;
        foreach ($flags as $key=>$v) $totals[$key]=($totals[$key]??0)+1;
    }
    if ($n && $n%2000===0) echo "Geprueft: $n\n";
}
echo "Geprueft=$n Status_gewechselt_oder_entfernt=".(count($ids)-$n)." Dateien=$files Fehlende_Segmentnummern=$missing\n";
echo "Gruppe | Gesamt | Segmentluecke | sonstige Sperre | jetzt vollstaendig\n";
foreach ($byGroup as $g=>$values) echo "$g | ".implode(' | ',$values)."\n";
echo "Merkmale pro Sammlung (Mehrfachnennungen moeglich)\n";
echo "Archivname_in_mehreren_Sammlungen=".count($split)." (Indiz, auch Reposts moeglich)\n";
arsort($totals);
foreach ($totals as $key=>$val) echo "$key=$val\n";
echo "Ende ".gmdate('c')."\n";
