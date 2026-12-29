@extends('layouts.admin')
@section('content')
@if(request()->query('ansicht')==='system')
<a class="text-sm font-semibold" href="{{ route('admin.index',[],false) }}">← Indexmonitor</a>

<div x-data="adminDashboard" id="adminDashboard" class="admin-dashboard-page space-y-4"
     data-data-url="{{ route('admin.api.dashboard-data') }}"
     data-badge-classes="{{ json_encode([
         'service' => \App\Enums\ServiceStatusEnum::badgeClassMap(),
         'impact' => \App\Enums\IncidentImpactEnum::badgeClassMap(),
         'registration' => \App\Enums\RegistrationStatus::badgeClassMap(),
     ]) }}">
    <script type="application/json" nonce="{{ csp_nonce() }}" data-snapshot>@json($dashboard)</script>
    <x-admin.page-header title="Admin Dashboard" icon="fas fa-gauge-high">
        <x-slot:actions>
            <div class="text-xs text-fg-muted sm:text-right">
                <p>Statistics as of <time class="font-semibold tabular-nums text-fg" x-text="updated">{{ $dashboard['generated_at_time'] }}</time></p>
                <p>Health every minute · Statistics every 15 min</p>
            </div>
            <x-button variant="secondary" size="sm" icon="fas fa-rotate" @click="refresh()" ::disabled="busy">
                <span x-text="refreshLabel">Refresh</span>
            </x-button>
        </x-slot:actions>
    </x-admin.page-header>

    @php
        try {
            $de32 = \Illuminate\Support\Facades\Cache::remember('de:dash32',45,static function(){
                $stats=\App\Support\VideoFilterStats::report(7);
                if($stats===null)throw new \RuntimeException;
                [$probe,$when]=\Illuminate\Support\Facades\Cache::get('de:probe32',[[],null]);
                $rows=[];
                foreach(\Illuminate\Support\Facades\DB::table('usenet_groups')->where('active',1)->orWhereIn('name',array_keys($probe))->get(['id','name','active','backfill','backfill_target']) as $g){
                    $ad=$stats['Aufnahme'][$g->id]??[];
                    $checks=array_sum($ad);
                    $ok=$ad['Aufgenommen']??0;
                    $focus=$stats['Episodensuche'][$g->id]??[];
                    $rows[]=['name'=>$g->name,'state'=>!$g->active?'Nur Probe':($g->backfill?'Aktiv · '.$g->backfill_target.' Tage':'Aktiv'),
                        'checks'=>$checks,'ok'=>$ok,'rate'=>$checks?100*$ok/$checks:null,
                        'nzb'=>$stats['VerifiedNZB'][$g->id]['inserted']??0,
                        'parts'=>[$focus['focus_hit']??0,$focus['focus_checked']??0],
                        'probe'=>$probe[$g->name]??null];
                }
                usort($rows,static fn($a,$b)=>[$b['ok'],$b['checks'],$b['name']]<=>[$a['ok'],$a['checks'],$a['name']]);
                return [$rows,$when];
            });
        } catch(\Throwable $error){$de32=null;}
    @endphp
    <section class="rounded-xl border border-border bg-surface p-4" id="de-gruppen">
      <h2 class="text-lg font-semibold">Trefferquote nach Gruppe</h2>
      <p class="text-sm text-fg-muted">Letzte 7 UTC-Kalendertage · Quote der angenommenen Release-Prüfungen. Direkte NZBs und bestätigte Upload-Teile werden separat gezählt.</p>
      @if($de32)
        <div class="overflow-x-auto">
        <table class="w-full text-sm text-right tabular-nums">
          <thead><tr class="border-b border-border">
          @foreach(['Gruppe','Betrieb','Geprüft','Angenommen','Quote','Direkte NZBs','Teile / geprüft','Probe · passende Header / gesamt'] as $label32)
          <th class="p-2 whitespace-nowrap {{ $loop->index < 2 ? 'text-left' : 'text-right' }}">{{ $label32 }}</th>
          @endforeach
          </tr></thead>
          <tbody>
          @foreach($de32[0] as $r32)
            <tr class="border-b border-border"><td class="text-left p-2">{{ $r32['name'] }}</td><td class="text-left whitespace-nowrap p-2">{{ $r32['state'] }}</td>
              <td class="p-2">{{ $r32['checks'] }}</td><td class="p-2">{{ $r32['ok'] }}</td>
              <td class="p-2 font-semibold">{{ $r32['rate']===null?'—':number_format($r32['rate'],2,',','.').' %' }}</td>
              <td class="p-2">{{ $r32['nzb'] }}</td><td class="p-2">{{ implode(' / ',$r32['parts']) }}</td>
              <td class="p-2">{{ $r32['probe'] ? $r32['probe'][1].' / '.$r32['probe'][0] : '—' }}</td>
            </tr>
          @endforeach
          </tbody>
        </table></div>
        <p class="mt-2 text-xs text-fg-muted">Beim Seitenaufruf aktualisiert · Stichprobe {{ $de32[1] ?? 'ausstehend' }} · Mehrere Header können zum selben Release gehören.</p>
      @else
        <p>Gruppenstatistik zurzeit nicht verfügbar.</p>
      @endif
    </section>


    <div x-show="error" x-cloak role="alert" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-danger-300 bg-danger-50 px-4 py-2 text-sm text-danger-800 dark:border-danger-800 dark:bg-danger-950 dark:text-danger-200">
        <span x-text="error"></span>
        <x-button variant="secondary" size="sm" @click="refresh()" ::disabled="busy">Try again</x-button>
    </div>

    @include('partials.admin-dashboard.health')
    @include('partials.admin-dashboard.overview')

    <div class="dashboard-resources grid items-start gap-4">
        @if(!empty($grafanaPanels))
            @include('admin.partials.grafana-panels')
        @else
            @include('partials.admin-dashboard.resources')
        @endif
        @include('partials.admin-dashboard.registration')
    </div>

    @include('partials.admin-dashboard.traffic')
    @include('partials.admin-dashboard.activity')
</div>

@else
{{-- NM_START --}}
@php
$hours = match(request()->query('zeit')) { '6'=>6, '168'=>168, default=>24 };
$nf = static fn($v,$n=0) => is_numeric($v) ? number_format((float)$v,$n,',','.') : '–';
$timeFmt = static fn($ts,$format='d.m. H:i') => (new DateTimeImmutable('@'.(int)$ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format($format);
$shortGroup = static fn($g) => preg_replace('/^alt\.binaries\./i','',(string)$g);
$baseLink = route('admin.index',[],false);
$releaseLink = route('admin.release-list',[],false);
$period = [6=>'6 Stunden',24=>'24 Stunden',168=>'7 Tage'][$hours];
$error1066=false;
try {
  $snapshot=\Illuminate\Support\Facades\Cache::remember('de:monitor:v1069:'.$hours,25,static function()use($hours){
    $db=\Illuminate\Support\Facades\DB::class;
    $now=time(); $n=$hours===168?14:12; $step=intdiv($hours*3600,$n);
    $from=$now-$hours*3600;
    $source=static fn()=>$db::table('releases as r')->where('r.passwordstatus',0)->where('r.nzbstatus',1)
        ->where(static fn($q)=>$q->whereBetween('r.categories_id',[2000,2999])->orWhereBetween('r.categories_id',[5000,5999]));
    $summary=$source()->selectRaw('count(*) stock, sum(r.categories_id < 3000) movies, sum(r.categories_id >= 5000) tv, sum(r.size) bytes, count(distinct case when r.categories_id >= 5000 and r.videos_id>0 then r.videos_id end) shows_count, sum(r.categories_id >= 5000 and r.videos_id>0 and r.tv_episodes_id>0) linked')->first();
    $recent=$source()->whereBetween('r.adddate',[gmdate('Y-m-d H:i:s',$from),gmdate('Y-m-d H:i:s',$now)]);
    $bins=array_fill(0,$n,[0,0]); $movies=$tv=0;
    foreach((clone $recent)->selectRaw('FLOOR(TIMESTAMPDIFF(SECOND,?,r.adddate)/?) AS bucket, SUM(r.categories_id<3000) AS movies, SUM(r.categories_id>=5000) AS tv',[gmdate('Y-m-d H:i:s',$from),$step])->groupBy('bucket')->get() as $row){
        $k=max(0,min($n-1,(int)$row->bucket));
        $bins[$k][0]+=(int)$row->movies;$bins[$k][1]+=(int)$row->tv;
        $movies+=$row->movies;$tv+=$row->tv;
    }
    $groups=(clone $recent)->join('usenet_groups as g','r.groups_id','=','g.id')->groupBy('g.name')->selectRaw('g.name AS name, count(*) AS hits, sum(r.categories_id<3000) AS films, sum(r.categories_id>=5000) AS tv')->orderByDesc('hits')->orderBy('g.name')->limit(12)->get()->all();
    $active=$db::table('usenet_groups')->where('active',1)->count();
    $backfill=$db::table('usenet_groups')->where('active',1)->where('backfill',1)->count();
    $pending=$db::table('releases')->where('passwordstatus','<',0)->count();
    $failed=$db::table('failed_jobs')->where('failed_at','>=',gmdate('Y-m-d H:i:s',$now-86400))->count();
    $news=$source()->orderByDesc('r.adddate')->orderByDesc('r.id')->limit(9)->get(['r.id','r.searchname','r.categories_id','r.adddate','r.size','r.videos_id','r.tv_episodes_id'])->all();
    $strict=(bool)config('nntmux.german_video_only');
    $limit=\App\Services\Yenc\RepairBatch::BYTES;
    $reports=cache()->get('de:auto86:reports',[]);
    $latest=$reports[0]??[];$stamp=strtotime($latest['at']??'')?:0;
    $missing=$latest['missing']??null;$shows=$latest['shows']??null;
    $runs=[];$hdr=$done=$errs=$reused=$peak=$timeouts=0;
    foreach($reports as $r){
        $at=strtotime($r['at']??'')?:0;
        if(!$at||$at<$now-3600||$at>$now)continue;
        $done++;$hdr+=($r['fresh_headers']??$r['all_headers']??0);$reused+=($r['reused_headers']??0);
        $peak=max($peak,$r['reserved']??0);
        $errs+=(int)(!empty($r['error'])||!empty($r['short_title_error']));
        foreach([$r,$r['extra']??[],$r['third']??[],$r['fourth']??[],$r['fifth']??[]] as $inner)$timeouts+=(int)($inner['overview_timeouts']??0);
        $runs[]=['at'=>$at,'stage'=>$r['stage']??'–','group'=>$r['group']??'','fresh'=>$r['fresh_headers']??$r['all_headers']??0,'sec'=>$r['elapsed']??null,'spent'=>$r['reserved']??null,'errors'=>!empty($r['error'])];
    }
    $history=cache()->get('de:local-series:v1:1322:history',[]); $links=$linkErr=0;
    foreach($history as $r){$links+=count($r['linked']??[]);$linkErr+=count($r['errors']??[]);}
    $ln=count($history);
    $archives=[];
    foreach(['paired817','zip305'] as $key){
        $q=cache()->get('de:auto86:'.$key,[]);
        if(!$q)continue;
        $need=$have=$hint=null;
        // Project holes onto PAR2 slices without any Usenet requests.
        if(isset($q['manifest'][2],$q['slots'],$q['rows'],$q['all'])){
            $w=(int)$q['manifest'][0];$vols=$q['manifest'][2];
            $stride=0;$ok=$w>=16384&&count($vols)>0&&count($vols)<=256;
            foreach($q['all'] as $v)if(($v['total']??0)>1&&($v['step']??0)>0){
                if($stride&&$stride!==$v['step'])$ok=false;
                $stride=$v['step'];
            }
            if($ok&&$stride>=16384){
                $blocks=0;$checked=0;
                foreach($vols as $i=>$meta){
                    $size=(int)$meta[0];$slots=(int)($q['slots'][$i]??0);
                    $checked+=$slots;
                    if($size<=0||$slots<1||$slots!==1+intdiv($size-1,$stride)||$checked>25000){$ok=false;break;}
                    $last=-1;
                    for($piece=1;$piece<=$slots;$piece++){
                        if(isset($q['rows'][$i][$piece])||isset($q['all'][$i]['parts'][$piece]))continue;
                        $a=intdiv(($piece-1)*$stride,$w);$b=intdiv(min($size,$piece*$stride)-1,$w);
                        $blocks+=max(0,$b-max($a,$last+1)+1);$last=$b;
                    }
                }
                if($ok)$hint=$blocks;
            }
        }
        foreach($reports as $r){
            if(empty($r['archive_par'])||empty($r['target'])||$r['target']!==($q['head'][0]??null)||strtotime($r['at']??'')<($q['created']??PHP_INT_MAX))continue;
            $need=$r['archive_par']['need']??null;$have=$r['archive_par']['have']??null;break;
        }
        $archives[]=['name'=>$q['head'][0]??$q['sfv']['title']??'Archiv','read'=>$q['read']??0,'total'=>$q['total']??0,'holes'=>$q['holes']??0,'bytes'=>$q['bytes']??0,'group'=>$q['group']??'','hint'=>$hint,'need'=>$need,'have'=>$have,'tries'=>$q['tries']??0];
    }
    return compact('now','from','step','bins','movies','tv','groups','active','backfill','summary','news','strict','pending','failed','limit','stamp','missing','shows','runs','hdr','done','errs','reused','peak','timeouts','links','linkErr','ln','archives');
  });
  $s1066=$snapshot['summary']; $peak1066=max(1,...array_map('array_sum',$snapshot['bins']));
  $fresh1066=$snapshot['stamp']&&$snapshot['now']-$snapshot['stamp']<360;
  $scale1066=max([1,...array_map(static fn($row)=>$row->hits,$snapshot['groups'])]);
  $stages1066=['headers'=>'Headersuche','rar_collect'=>'RAR sammeln','rar_catalogue'=>'RAR prüfen','rar_verify'=>'RAR verifizieren','zip_collect'=>'ZIP sammeln','pair_ownership'=>'Quelle prüfen','pair_article_unavailable'=>'Artikel fehlt','no_anchor'=>'Kein Anker','rar_incomplete'=>'RAR unvollständig','rar_missing_parity'=>'PAR2 fehlt'];
} catch(\Throwable $error) {
  $error1066=true;
  report($error);
}
@endphp
<style nonce="{{ csp_nonce() }}">
#nm-de{--paper:#fff;--ink:#172637;--muted:#586d7d;--rule:#dfe6eb;--bg:#f4f7f9;--teal:#007c72;--aqua:#10a593;--blue:#526ce6;--warn:#a9550c;--soft:#e6f7f2;--danger:#c94c3e;max-width:1570px;margin:auto;color:var(--ink);font:14px/1.48 ui-sans-serif,system-ui,sans-serif;font-variant-numeric:tabular-nums;container-type:inline-size}
.dark #nm-de,[data-theme=dark] #nm-de{--paper:#141f2b;--bg:#101a25;--ink:#edf5fa;--muted:#a3b6c8;--rule:#2e4050;--blue:#8da0ff;--teal:#56d8bd;--aqua:#25bba4;--soft:#123732;--warn:#ffbe72;--danger:#fe9f94}
#nm-de *{box-sizing:border-box;min-width:0}#nm-de :is(h1,h2,h3,p,ul){margin:0}#nm-de a{color:inherit;text-decoration:none}
#nm-de a:focus-visible,#nm-de button:focus-visible,#nm-de summary:focus-visible{outline:3px solid var(--blue);outline-offset:3px}
#nm-de .de-line,#nm-de .de-head,#nm-de .de-tabs,#nm-de .de-lineup{display:flex;align-items:center;gap:12px}
#nm-de .de-head,#nm-de .de-line{justify-content:space-between}#nm-de .de-head{margin:2px 0 20px;flex-wrap:wrap}
#nm-de h1{font-size:clamp(23px,3cqw,33px);font-weight:730;letter-spacing:-.043em;line-height:1.16}#nm-de h2{font-size:17px;font-weight:690;letter-spacing:-.025em}
#nm-de .de-meta{font-size:12px;color:var(--muted);font-weight:480}#nm-de .de-tag{font-size:11px;text-transform:uppercase;letter-spacing:.11em;font-weight:720}
#nm-de .de-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
#nm-de .de-btn,#nm-de .de-tabs a{display:inline-flex;align-items:center;justify-content:center;gap:7px;cursor:pointer;font-size:13px;font-weight:620;white-space:nowrap;line-height:1.3}
#nm-de .de-btn{background:var(--paper);border:1px solid var(--rule);border-radius:9px;padding:10px 13px;min-height:40px}
#nm-de #nm-reload{min-width:40px}#nm-de #nm-reload[aria-busy=true]{color:var(--teal);background:var(--soft)}#nm-de .de-btn:hover,#nm-de .de-tabs a:hover{color:var(--teal);border-color:var(--teal)}
#nm-de .de-tabs{background:var(--bg);padding:3px;border:1px solid var(--rule);border-radius:10px;gap:2px}
#nm-de .de-tabs a{padding:7px 12px;color:var(--muted);border-radius:7px}
#nm-de .de-tabs a[aria-current=page]{background:var(--paper);box-shadow:0 1px 4px #0f172a1c;color:var(--ink)}
#nm-de .de-link{font-size:13px;color:var(--teal);font-weight:650}#nm-de .de-link:hover,#nm-de .de-name a:hover{text-decoration:underline}
#nm-de .de-grid{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));gap:16px;align-items:stretch}
#nm-de .de-card{grid-column:span 4;background:var(--paper);border:1px solid var(--rule);box-shadow:0 2px 4px #10253604;border-radius:16px;padding:20px;overflow:hidden}
#nm-de .de-card.de-full{grid-column:1/-1}#nm-de .de-card.de-wide{grid-column:span 8}#nm-de .de-card.de-half{grid-column:span 6}
#nm-de .de-card.de-kpi{grid-column:span 3;padding:17px 19px}
#nm-de .de-kpi .de-line{gap:4px;font-size:13px;font-weight:600;color:var(--muted)}
#nm-de .de-kpi strong{display:block;font-size:clamp(26px,3.2cqw,35px);line-height:1.13;font-weight:720;letter-spacing:-.045em;margin:8px 0 6px}
#nm-de .de-kpi i{font-size:15px;color:var(--teal)}
#nm-de .de-pill{display:inline-flex;align-items:center;gap:6px;border-radius:20px;padding:4px 10px;background:var(--soft);color:var(--teal);font-weight:650;font-size:12px}
#nm-de .de-dot{display:inline-block;width:8px;height:8px;background:currentColor;border-radius:50%;flex:none}
#nm-de .de-warn{color:var(--warn)}#nm-de .de-good{color:var(--teal)}#nm-de .de-bad{color:var(--danger)}
#nm-de .de-legend{display:flex;align-items:center;gap:16px;flex-wrap:wrap;font-size:12px;margin:12px 0}
#nm-de .de-legend span{display:inline-flex;align-items:center;gap:6px}
#nm-de .de-tv{color:var(--blue)}#nm-de .de-mov{color:var(--aqua)}
#nm-de .de-plot{display:flex;align-items:stretch;gap:3px;height:174px;padding-top:5px;border-bottom:1px solid var(--rule);background:repeating-linear-gradient(to top,transparent 0,transparent calc(25% - 1px),var(--rule) calc(25% - 1px),var(--rule) 25%);margin:18px 0 8px}
#nm-de .de-col{display:flex;align-items:center;flex:1;flex-direction:column;justify-content:flex-end;position:relative;font-size:11px;font-weight:600;gap:3px}
#nm-de .de-col svg{width:72%;max-width:34px;overflow:hidden;border-radius:4px 4px 0 0}
#nm-de .de-col:is(:hover,:focus){cursor:default;background:var(--bg)}
#nm-de .de-tip{display:none;position:absolute;z-index:3;top:15px;left:0;padding:7px 9px;border-radius:8px;background:#162737;color:white;font-size:11px;white-space:nowrap;line-height:1.7;text-align:left;min-width:max-content;pointer-events:none}
#nm-de .de-col:nth-child(n+7) .de-tip{right:0;left:auto}#nm-de .de-col:is(:hover,:focus) .de-tip{display:block}
#nm-de .de-ink{background:linear-gradient(130deg,#102439,#123643 80%,#10434a);color:white;--muted:#b3cdd5;--rule:#31515e;--bg:#2c4b57;--teal:#69e3cb;border-color:#153e49}
#nm-de .de-ink b{font-weight:650}#nm-de .de-track{display:block;width:100%;height:8px;border-radius:5px;background:var(--bg);overflow:hidden}
#nm-de .de-state{font-size:13px;margin:12px 0 5px}#nm-de .de-name{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-size:13px;font-weight:580}
#nm-de .de-row{padding:10px 0;border-bottom:1px solid var(--rule);gap:10px}
#nm-de .de-row:last-child{border-bottom:0;padding-bottom:0}
#nm-de .de-numbers{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:16px 0}
#nm-de .de-numbers strong{display:block;font-size:21px;font-weight:680;letter-spacing:-.035em}
#nm-de .de-numbers>div+div{border-left:1px solid var(--rule);padding-left:12px}
#nm-de .de-scroll{overflow:auto}#nm-de table{width:100%;text-align:right;font-size:13px;border-collapse:collapse;white-space:nowrap}
#nm-de :is(th,td){padding:10px 8px;border-bottom:1px solid var(--rule)}#nm-de th{font-weight:560;font-size:12px;color:var(--muted)}
#nm-de tr:last-child td{border:0}#nm-de :is(th,td):first-child{padding-left:0;text-align:left}#nm-de :is(td,th):last-child{padding-right:0}
#nm-de .de-text{text-align:left}#nm-de summary{cursor:pointer;font-weight:630}#nm-de .de-gap{margin-top:14px}
#nm-de .de-end{flex:none;text-align:right}#nm-de .de-note{margin-top:14px;font-size:12px;color:var(--muted);line-height:1.6}
#nm-de .de-foot{margin:16px 0;color:var(--muted);font-size:12px;flex-wrap:wrap}
@container(max-width:980px){#nm-de .de-card.de-kpi{grid-column:span 6}#nm-de .de-card.de-wide{grid-column:span 7}#nm-de .de-card{grid-column:span 5;padding:16px}#nm-de .de-grid{gap:12px}}
@container(max-width:740px){#nm-de .de-card,#nm-de .de-card.de-wide,#nm-de .de-card.de-half{grid-column:1/-1}#nm-de .de-grid{gap:10px}#nm-de .de-head{margin-bottom:13px;gap:13px}#nm-de .de-card.de-kpi{padding:14px}#nm-de .de-kpi .de-line{font-size:12px}#nm-de .de-kpi i{display:none}#nm-de .de-plot{height:142px;gap:1px}#nm-de .de-kpi .de-meta{font-size:11px}#nm-de .de-numbers strong{font-size:19px}#nm-de .de-tabs a{padding:8px 9px}#nm-de .de-actions{gap:6px}#nm-de .de-btn{padding:9px}#nm-de .de-reload-text{display:none}#nm-de .de-head h1{font-size:26px}#nm-de h2{font-size:16px}}
@container(max-width:380px){#nm-de .de-card.de-kpi{padding:12px 10px}#nm-de .de-tabs a{padding:8px}#nm-de .de-grid{gap:8px}#nm-de .de-card{padding:13px}#nm-de .de-link{font-size:12px}}
</style>
<div id="nm-de">
  <header class="de-head">
    <div>
      <h1>Indexmonitor</h1>
      <div class="de-meta">NNTmux DE · Deutsche Filme und Serien</div>
    </div>
    <div class="de-actions">
      <nav class="de-tabs" aria-label="Zeitraum für Neuzugänge">
      @foreach([6=>'6 Std.',24=>'24 Std.',168=>'7 Tage'] as $len=>$label)
        <a href="{{ $baseLink }}?zeit={{ $len }}" @if($hours===$len) aria-current="page" @endif>{{ $label }}</a>
      @endforeach
      </nav>
      <a href="{{ $baseLink }}?zeit={{ $hours }}" class="de-btn" id="nm-reload" aria-label="Aktualisieren"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 5v6h-6M20 11a8 8 0 1 0-2 6"/></svg><span class="de-reload-text">Aktualisieren</span></a>
      <a href="{{ $baseLink }}?ansicht=system" class="de-btn">System <span aria-hidden="true">↗</span></a>
    </div>
  </header>
  <div id="nm-live" role="status" class="de-meta"></div>
  <div id="nm-snapshot">
  @if($error1066)
     <div class="de-card de-warn" role="alert">Statistiken sind gerade nicht verfügbar. <a class="de-link" href="{{ $baseLink }}?ansicht=system">Systemübersicht öffnen</a></div>
  @else
  <div class="de-grid">
    <div class="de-card de-kpi">
      <div class="de-line">Video-Releases <i class="fas fa-layer-group" aria-hidden="true"></i></div>
      <strong>{{ $nf($s1066->stock) }}</strong>
      <div class="de-meta">{{ $nf($s1066->movies) }} Filme · {{ $nf($s1066->tv) }} TV</div>
    </div>
    <div class="de-card de-kpi">
      <div class="de-line">Neu in {{ $hours===168?'7 Tagen':$hours.' Std.' }} <i class="fas fa-arrow-trend-up" aria-hidden="true"></i></div>
      <strong class="de-good">{{ $nf($snapshot['movies']+$snapshot['tv']) }}</strong>
      <div class="de-meta">{{ $nf($snapshot['movies']) }} Filme · {{ $nf($snapshot['tv']) }} TV</div>
    </div>
    <div class="de-card de-kpi">
      <div class="de-line">Offene Folgen <i class="fas fa-magnifying-glass" aria-hidden="true"></i></div>
      <strong>{{ $nf($snapshot['missing']) }}</strong>
      <div class="de-meta">{{ $nf($snapshot['shows']) }} Serien in der Suche</div>
    </div>
    <div class="de-card de-kpi">
      <div class="de-line">Neue Header · 1 Std. <i class="fas fa-wave-square" aria-hidden="true"></i></div>
      <strong>{{ $nf($snapshot['hdr']) }}</strong>
      <div class="de-meta">{{ $nf($snapshot['hdr']/60) }} / Min. · {{ $snapshot['done'] }} Suchläufe</div>
    </div>
    <section class="de-card de-wide">
      <div class="de-line"><h2>Neuzugänge</h2><span class="de-meta">{{ $period }}</span></div>
      <div class="de-legend"><span><i class="de-dot de-mov"></i>Filme <b>{{ $snapshot['movies'] }}</b></span><span><i class="de-dot de-tv"></i>TV <b>{{ $snapshot['tv'] }}</b></span></div>
      <div class="de-plot" role="group" aria-label="Neue Releases je Zeitabschnitt">
        @foreach($snapshot['bins'] as $i=>[$film,$serie])
          @php
            $amount=$film+$serie;
            $begin=$snapshot['from']+$i*$snapshot['step'];
            $tooltip=$timeFmt($begin).' – '.$timeFmt($begin+$snapshot['step'],$hours===168?'d.m. H:i':'H:i');
          @endphp
          <div class="de-col" tabindex="0" aria-label="{{ $tooltip }} · {{ $film }} Filme, {{ $serie }} TV">
            <span class="de-tip">{{ $tooltip }}<br>{{ $film }} Filme · {{ $serie }} TV</span>
            <span>{{ $amount?:'·' }}</span>
            <svg viewBox="0 0 10 {{ max(1,$amount) }}" height="{{ max(2,round(75*$amount/$peak1066,2)) }}%" preserveAspectRatio="none" aria-hidden="true">
              <rect class="de-tv" width="10" height="{{ $serie }}" fill="currentColor"/>
              <rect class="de-mov" y="{{ $serie }}" width="10" height="{{ $film }}" fill="currentColor"/>
            </svg>
          </div>
        @endforeach
      </div>
      <div class="de-line de-meta"><span>{{ $timeFmt($snapshot['from']) }}</span><span>{{ $snapshot['step']===1800?'30 Min.':($snapshot['step']/3600).' Std.' }} je Balken</span><span>{{ $timeFmt($snapshot['now']) }}</span></div>
    </section>
    <section class="de-card de-ink">
      <div class="de-line"><h2>Archivprüfung</h2><span class="de-tag de-good">{{ count($snapshot['archives'])?'Aktiv':'Bereit' }}</span></div>
      @forelse($snapshot['archives'] as $archive)
        <div class="de-gap de-name" title="{{ $archive['name'] }}">{{ $archive['name'] }}</div>
        <div class="de-meta">{{ $shortGroup($archive['group']) }} · {{ $nf($archive['bytes']/1048576,1) }} MiB gespeichert</div>
        @php
          $pct=$archive['total']?min(100,100*$archive['read']/$archive['total']):0;
        @endphp
        <div class="de-line de-state"><span>{{ $nf($archive['read']) }} / {{ $nf($archive['total']) }} Positionen</span><b>{{ $archive['total']?$nf($pct,1).' %':'Katalogprüfung' }}</b></div>
        <svg class="de-track" aria-hidden="true"><rect width="{{ round($pct,2) }}%" height="100%" rx="4" fill="#56dfc2"/></svg>
        <div class="de-numbers">
          <div><strong>{{ $nf(max(0,$archive['read']-$archive['holes'])) }}</strong><div class="de-meta">Segmente</div></div>
          <div><strong>{{ $nf($archive['holes']) }}</strong><div class="de-meta">Lücken bisher</div></div>
          <div><strong>{{ $nf($archive['need']??$archive['hint']) }}</strong><div class="de-meta">PAR2-Bedarf</div></div>
        </div>
        <p class="de-meta">@if($archive['have']!==null){{ $nf($archive['have']) }} bestätigte Reparaturblöcke im laufenden Prozess.@elseif($archive['hint']!==null)Bedarf in Blöcken aus den bekannten Lücken des gesamten Archivs geschätzt.@else Die Blockzahl wird nach der Segmentprüfung ermittelt. @endif</p>
      @empty
        <div class="de-gap"><div class="de-good"><i class="fas fa-circle-check"></i> Keine laufende Archivprüfung</div><p class="de-note">Hier erscheinen aktive RAR- und ZIP-Prüfungen mit Fortschritt, Segmentlücken und PAR2-Bedarf.</p></div>
      @endforelse
      <div class="de-line de-note"><span>Maximal je Suchlauf</span><b>{{ $nf($snapshot['limit']/1048576) }} MiB</b></div>
    </section>
    <section class="de-card de-wide">
      <div class="de-line"><h2>Zuletzt aufgenommen</h2><a class="de-link" href="{{ $releaseLink }}">Release-Liste →</a></div>
      @forelse($snapshot['news'] as $release)
        <div class="de-line de-row">
          <div class="de-name">
            <a href="{{ $releaseLink }}?search={{ rawurlencode($release->searchname) }}" title="{{ $release->searchname }}">{{ $release->searchname }}</a>
            <div class="de-meta">
              @if($release->categories_id<3000)<span class="de-good">Film</span>
              @elseif($release->videos_id>0 && $release->tv_episodes_id>0)<a class="de-link de-tv" href="/series/{{ (int)$release->videos_id }}">Serienseite ↗</a>
              @else TV · Ohne Folgenlink @endif
              · {{ $timeFmt(strtotime($release->adddate.' UTC')) }}
            </div>
          </div>
          <div class="de-end de-meta">{{ $nf($release->size/1073741824,2) }} GiB</div>
        </div>
      @empty <p class="de-note">Keine freigegebenen Video-Releases vorhanden.</p>
      @endforelse
    </section>
    <section class="de-card">
      <div class="de-line"><h2>Systemstatus</h2><span class="de-pill {{ $fresh1066?'':'de-warn' }}"><i class="de-dot"></i>{{ $fresh1066?'Aktuell':'Daten prüfen' }}</span></div>
      <div class="de-line de-row"><span>Letzter Suchlauf</span><b>{{ $snapshot['stamp']?$timeFmt($snapshot['stamp'],'H:i:s'):'–' }}</b></div>
      <div class="de-line de-row"><span>Deutscher Videofilter</span><b class="{{ $snapshot['strict']?'de-good':'de-bad' }}">{{ $snapshot['strict']?'Streng':'Aus' }}</b></div>
      <div class="de-line de-row"><span>Aktive Gruppen</span><b>{{ $snapshot['active'] }}</b></div>
      <div class="de-line de-row"><span>Mit Backfill</span><b>{{ $snapshot['backfill'] }}</b></div>
      <div class="de-line de-row"><span>Passwortprüfung offen</span><b>{{ $snapshot['pending'] }}</b></div>
      <div class="de-line de-row"><span>Fehlgeschlagene Jobs · 24 h</span><b class="{{ $snapshot['failed']?'de-warn':'de-good' }}">{{ $snapshot['failed'] }}</b></div>
      <div class="de-line de-row"><span>Suchfehler · 1 h</span><b>{{ $snapshot['errs'] }}</b></div>
      <div class="de-line de-row"><span>NNTP-Timeouts · 1 h</span><b>{{ $snapshot['timeouts'] }}</b></div>
      <div class="de-state de-line"><b>Spitze · 1 h</b><span>{{ $nf($snapshot['peak']/1048576,1) }} / {{ $nf($snapshot['limit']/1048576) }} MiB</span></div>
      <svg class="de-track" aria-hidden="true"><rect width="{{ min(100,round(100*$snapshot['peak']/max(1,$snapshot['limit']),2)) }}%" height="100%" rx="4" fill="currentColor" class="{{ $snapshot['peak']>$snapshot['limit']?'de-bad':'de-mov' }}"/></svg>
      <p class="de-note">Höchste Reservierung je Suchlauf. Der tatsächliche Transfer kann geringer sein.</p>
    </section>
    <section class="de-card de-half">
      <div class="de-line"><h2>Ertrag nach Gruppe</h2><span class="de-meta">{{ $period }}</span></div>
      @forelse($snapshot['groups'] as $g)
      <div class="de-gap">
        <div class="de-state de-line"><span class="de-name" title="{{ $g->name }}">{{ $shortGroup($g->name) }}</span><span class="de-end"><span class="de-meta">{{ $g->films }} Film · {{ $g->tv }} TV</span> &nbsp; <b>{{ $nf($g->hits) }}</b></span></div>
        <svg class="de-track" aria-hidden="true">
          <rect width="{{ round($g->films*100/$scale1066,2) }}%" height="100%" class="de-mov" fill="currentColor"/>
          <rect x="{{ round($g->films*100/$scale1066,2) }}%" width="{{ round($g->tv*100/$scale1066,2) }}%" height="100%" class="de-tv" fill="currentColor"/>
        </svg>
      </div>
      @empty <p class="de-note">Keine Aufnahmen im gewählten Zeitraum.</p>
      @endforelse
      <div class="de-note"><a class="de-link" href="{{ $baseLink }}?ansicht=system#de-gruppen">Alle Gruppen und Filterquoten →</a></div>
    </section>
    <section class="de-card de-half">
      <h2>Serien und Bestand</h2>
      <div class="de-numbers">
        <div><strong>{{ $nf($s1066->shows_count) }}</strong><div class="de-meta">Serien</div></div>
        <div><strong>{{ $nf($s1066->linked) }}</strong><div class="de-meta">TV mit Folgenlink</div></div>
        <div><strong>{{ $nf($s1066->bytes/1099511627776,2) }}</strong><div class="de-meta">TiB indiziert</div></div>
      </div>
      <div class="de-line de-row"><span>TV ohne Folgenlink</span><b>{{ $nf($s1066->tv-$s1066->linked) }}</b></div>
      <div class="de-line de-row"><span>Automatisch verknüpft</span><b>{{ $snapshot['links'] }}</b></div>
      <div class="de-line de-row"><span>Zuordnungsfehler</span><b>{{ $snapshot['linkErr'] }}</b></div>
      <p class="de-note">Die letzten beiden Werte beziehen sich auf die letzten {{ $snapshot['ln'] }} Zuordnungsläufe. Staffelpakete zählen ebenfalls zu TV ohne Folgenlink.</p>
    </section>
    <section class="de-card de-full">
      <div class="de-line"><h2>Letzte Suchläufe</h2><span class="de-meta">1 Stunde · Berliner Zeit</span></div>
      <div class="de-scroll">
        <table>
          <thead><tr><th>Start</th><th class="de-text">Gruppe</th><th class="de-text">Aufgabe</th><th>Neue Header</th><th>Dauer</th><th>Reserviert</th></tr></thead>
          <tbody>
          @forelse(array_slice($snapshot['runs'],0,10) as $run)
            <tr>
              <td>{{ $timeFmt($run['at'],'H:i:s') }}</td>
              <td class="de-text">{{ $shortGroup($run['group'])?:'–' }}</td>
              <td class="de-text {{ $run['errors']?'de-bad':'' }}">{{ $run['errors']?'Fehler':($stages1066[$run['stage']]??str_replace('_',' ',$run['stage'])) }}</td>
              <td>{{ $nf($run['fresh']) }}</td><td>{{ $nf($run['sec'],1) }} s</td><td>{{ isset($run['spent'])?$nf($run['spent']/1048576,1).' MiB':'–' }}</td>
            </tr>
          @empty <tr><td colspan="6">Noch keine Läufe in der letzten Stunde.</td></tr>
          @endforelse
          </tbody>
        </table>
      </div>
      <p class="de-note">Die Headersuche und die Archivprüfung wechseln sich ab. Bereits gelesene Header zählen nicht erneut. In der letzten Stunde wurden {{ $nf($snapshot['reused']) }} Header wiederverwendet.</p>
    </section>
  </div>
  <div class="de-line de-foot">
    <span>Stand {{ $timeFmt($snapshot['now'],'d.m.Y H:i:s') }} · Berlin · Aktualisierung jede Minute</span>
    <span>Bestand und Neuzugänge zählen Film- und TV-Releases mit NZB und bestandener Passwortprüfung.</span>
  </div>
  @endif
  </div>
</div>
<script nonce="{{ csp_nonce() }}">
(() => {
  const panel = document.getElementById('nm-de');
  if (!panel) return;
  const refresh = panel.querySelector('#nm-reload');
  const message = panel.querySelector('#nm-live');
  let busy = false;
  async function update(manual) {
    if (busy || (!manual && (document.hidden || panel.querySelector('#nm-snapshot :focus')))) return;
    busy=true;
    const controller=new AbortController();
    const timeout=setTimeout(()=>controller.abort(),15000);
    try {
      refresh.setAttribute('aria-busy','true');
      if(manual) message.textContent='Aktualisiere …';
      const response=await fetch(refresh.href,{cache:'no-store',credentials:'same-origin',redirect:'error',signal:controller.signal});
      if(!response.ok) throw Error();
      const html=await response.text();
      const node=new DOMParser().parseFromString(html,'text/html').querySelector('#nm-de #nm-snapshot');
      if(!node || !node.querySelector('.de-grid')) throw Error();
      const old=panel.querySelector('#nm-snapshot');
      const scroll=old.querySelector('.de-scroll')?.scrollLeft||0;
      old.replaceWith(node);
      const table=node.querySelector('.de-scroll');
      if(table)table.scrollLeft=scroll;
      message.textContent='';
    } catch (e) { message.textContent='Aktualisierung fehlgeschlagen. Letzter Stand bleibt sichtbar. Bitte Seite neu laden.'; }
    finally {clearTimeout(timeout);refresh.removeAttribute('aria-busy');busy=false;}
  }
  refresh.addEventListener('click',e=>{ e.preventDefault();update(true); });
  setInterval(()=>update(false),60000);
})();
</script>
{{-- NM_END --}}
@endif
@endsection
