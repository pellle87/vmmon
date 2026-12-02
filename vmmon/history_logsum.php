<?php
// History -> Firewall, summary: daily totals from the table log_fw_daily (filled by the receiver in real time, independent of how long the raw log is kept).
require_once __DIR__.'/config.php';
require_once __DIR__.'/lib.php';
if(!function_exists('top')||!isset($_SESSION['u'])){
    http_response_code(403);
    exit;
}
$dv=function($k,$d){
    $s=trim((string)($_GET[$k]??''));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/',$s)&&strtotime($s)!==false?$s:$d;
};
$from=$dv('from',date('Y-m-d',time()-6*86400));
$to=$dv('to',date('Y-m-d'));
if($from>$to){
    $x=$from;
    $from=$to;
    $to=$x;
}
$fd=trim((string)($_GET['dev']??''));
$fa=in_array($_GET['act']??'block',['block','pass','all'],true)?($_GET['act']??'block'):'block';
$w=['day>=?','day<=?'];
$p=[$from,$to];
if($fd==='u') $w[]='server_id=0';
elseif(ctype_digit($fd)&&$fd!==''){
    $w[]='server_id=?';
    $p[]=(int)$fd;
}
$wh=' WHERE '.implode(' AND ',$w);
$wa=$wh;
$pa=$p;
if($fa!=='all'){
    $wa.=' AND act=?';
    $pa[]=$fa;
}
$err='';
$days=[];
$tops=[];
$devs=[];
$any=false;
try{
    $devs=db()->query('SELECT id,name FROM servers WHERE is_services=0 ORDER BY name')->fetchAll();
    // The four top lists scan every row in the period, so the result is kept for a short time (a closed period for longer)
    $ck=sys_get_temp_dir().'/vmmon-fwsum-'.md5(__DIR__.'|'.$from.'|'.$to.'|'.$fd.'|'.$fa).'.json';
    $ttl=$to<date('Y-m-d')?3600:60;
    $hit=is_file($ck)&&filemtime($ck)>time()-$ttl?json_decode((string)@file_get_contents($ck),true):null;
    if(is_array($hit)&&isset($hit['days'],$hit['tops'])){
        $days=$hit['days'];
        $tops=$hit['tops'];
    } else {
        $q=db()->prepare('SELECT day,act,SUM(cnt) c FROM log_fw_daily'.$wh.' GROUP BY day,act ORDER BY day DESC');
        $q->execute($p);
        foreach($q->fetchAll() as $r){
            $days[$r['day']][$r['act']]=(int)$r['c'];
        }
        foreach(['src'=>'src','dst'=>'dst','dport'=>"CONCAT(proto,'/',dport)",'rule'=>'rule'] as $k=>$col){
            $g=$k==='dport'?'proto,dport':$k;
            $q=db()->prepare("SELECT $col AS v, SUM(cnt) c FROM log_fw_daily$wa AND ".($k==='rule'?"rule<>''":($k==='dport'?'dport>0':"$k<>''"))." GROUP BY $g ORDER BY c DESC LIMIT 15");
            $q->execute($pa);
            $tops[$k]=$q->fetchAll();
        }
        @file_put_contents($ck,json_encode(['days'=>$days,'tops'=>$tops]),LOCK_EX);
    }
    $any=(bool)db()->query('SELECT 1 FROM log_fw_daily LIMIT 1')->fetchColumn();
}catch(Throwable $e){
    $err=t('Tabellen log_fw_daily saknas – kör den senaste SQL-filen under fliken Uppdatera.','The table log_fw_daily is missing – run the latest SQL file on the Update tab.');
}
function ls_link($k,$v,$from,$to,$fd,$fa){
    $q=['from'=>$from.'T00:00','to'=>$to.'T23:59'];
    if($fd!=='') $q['dev']=$fd;
    if($fa!=='all') $q['act']=$fa;
    if($k==='dport'){
        [$pr,$po]=explode('/',$v,2)+['',''];
        if($pr!=='') $q['proto']=$pr;
        $q['dport']=$po;
    } else $q[$k]=$v;
    return 'syslog.php?'.http_build_query($q);
}
top(t('Historik','History'));
flash();
?>
<h2><?= t('Historik','History') ?></h2>
<?php hist_tabs('syslog'); ?>
<?php syslog_tabs('sum'); ?>
<?php if($err): ?><p class="card badt"><?= h($err) ?></p><?php else: ?>
<form method="get" class="card hf"><input type="hidden" name="v" value="sum">
 <label class="hl"><span><?= t('Från','From') ?></span><input type="date" name="from" value="<?= h($from) ?>"></label>
 <label class="hl"><span><?= t('Till','To') ?></span><input type="date" name="to" value="<?= h($to) ?>"></label>
 <label class="hl"><span><?= t('Enhet','Device') ?></span><select name="dev"><option value=""><?= t('Alla','All') ?></option><option value="u"<?= $fd==='u'?' selected':'' ?>><?= t('Okänd avsändare','Unknown sender') ?></option><?php foreach($devs as $d) echo '<option value="'.(int)$d['id'].'"'.($fd===(string)$d['id']?' selected':'').'>'.h($d['name']).'</option>'; ?></select></label>
 <label class="hl"><span><?= t('Topplistor för','Top lists for') ?></span><select name="act"><option value="block"<?= $fa==='block'?' selected':'' ?>>Block</option><option value="pass"<?= $fa==='pass'?' selected':'' ?>>Pass</option><option value="all"<?= $fa==='all'?' selected':'' ?>><?= t('Båda','Both') ?></option></select></label>
 <button class="btn sm"><?= t('Visa','Show') ?></button></form>
<?php if(!$days): ?><p class="card mut"><?= $any?t('Ingen trafik i valt tidsspann.','No traffic in the selected period.'):t('Ingen sammanställning ännu. Den fylls när mottagaren tar emot brandväggsloggar.','No summary yet. It fills as the receiver gets firewall logs.') ?></p><?php
else: $tp=0;
$tb=0;
foreach($days as $d) {
    $tp+=$d['pass']??0;
    $tb+=$d['block']??0;
}
?>
<div class="tw"><table class="card"><tr><th><?= t('Dag','Day') ?></th><th style="text-align:right">Pass</th><th style="text-align:right">Block</th></tr>
<?php foreach($days as $dy=>$d): ?><tr><td><a href="<?= h('syslog.php?'.http_build_query(array_filter(['from'=>$dy.'T00:00','to'=>$dy.'T23:59','dev'=>$fd]))) ?>"><?= h($dy) ?></a></td><td style="text-align:right"><?= number_format($d['pass']??0,0,',',' ') ?></td><td style="text-align:right"><?= number_format($d['block']??0,0,',',' ') ?></td></tr><?php endforeach; ?>
<tr><th><?= t('Summa','Total') ?></th><th style="text-align:right"><?= number_format($tp,0,',',' ') ?></th><th style="text-align:right"><?= number_format($tb,0,',',' ') ?></th></tr></table></div>
<?php foreach(['src'=>t('Vanligaste källor (från IP)','Top sources (from IP)'),'dst'=>t('Vanligaste mål (till IP)','Top destinations (to IP)'),'dport'=>t('Vanligaste målportar','Top destination ports'),'rule'=>t('Vanligaste regler','Top rules')] as $k=>$ttl): if(empty($tops[$k])) continue; ?>
<h3><?= h($ttl) ?></h3><div class="tw"><table class="card"><tr><th><?= h($ttl) ?></th><th style="text-align:right"><?= t('Antal','Count') ?></th></tr>
<?php foreach($tops[$k] as $r): ?><tr><td><a href="<?= h(ls_link($k,$r['v'],$from,$to,$fd,$fa)) ?>"><?= h($r['v']) ?></a></td><td style="text-align:right"><?= number_format((int)$r['c'],0,',',' ') ?></td></tr><?php endforeach; ?></table></div>
<?php
endforeach;
endif;
endif;
?>
<?php
if(function_exists('bottom')) bottom();
exit;
