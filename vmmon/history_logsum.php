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
$err='';
$days=[];
$tops=[];
$devs=[];
$any=false;
$FWK=['src'=>'src','dst'=>'dst','dport'=>"CONCAT(proto,'/',dport)",'rule'=>'rule'];
$FWC=['src'=>"src<>''",'dst'=>"dst<>''",'dport'=>'dport>0','rule'=>"rule<>''"];
$FWG=['src'=>'src','dst'=>'dst','dport'=>'proto,dport','rule'=>'rule'];
function fw_where($dates,$fd,$fa,$useAct)
{
    $w=['day IN ('.implode(',',array_fill(0,count($dates),'?')).')'];
    $p=$dates;
    if($fd==='u'){
        $w[]='server_id=0';
    } elseif($fd!==''&&ctype_digit($fd)){
        $w[]='server_id=?';
        $p[]=(int)$fd;
    }
    if($useAct&&$fa!=='all'){
        $w[]='act=?';
        $p[]=$fa;
    }
    return [' WHERE '.implode(' AND ',$w),$p];
}
// Days that are not summarised yet (or are still running): counted straight from the raw daily table
function fw_live($dates,$fd,$fa,&$days,&$acc)
{
    global $FWK,$FWC,$FWG;
    if(!$dates) return;
    [$wh,$p]=fw_where($dates,$fd,$fa,false);
    $q=db()->prepare('SELECT day,act,SUM(cnt) c FROM log_fw_daily'.$wh.' GROUP BY day,act');
    $q->execute($p);
    foreach($q->fetchAll() as $r){
        $days[$r['day']][$r['act']]=($days[$r['day']][$r['act']]??0)+(int)$r['c'];
    }
    [$wa,$pa]=fw_where($dates,$fd,$fa,true);
    foreach($FWK as $k=>$col){
        $q=db()->prepare("SELECT $col AS v, SUM(cnt) c FROM log_fw_daily$wa AND ".$FWC[$k]." GROUP BY ".$FWG[$k]." ORDER BY c DESC LIMIT 300");
        $q->execute($pa);
        foreach($q->fetchAll() as $r){
            $acc[$k][$r['v']]=($acc[$k][$r['v']]??0)+(int)$r['c'];
        }
    }
}
// Finished days are summarised once into log_fw_dtop (per day, device, action: totals and the 300 biggest values per list)
function fw_rollup($dates,$fd,$fa,&$days,&$acc)
{
    if(!$dates) return;
    [$wh,$p]=fw_where($dates,$fd,$fa,false);
    $q=db()->prepare("SELECT day,act,SUM(cnt) c FROM log_fw_dtop$wh AND k='tot' GROUP BY day,act");
    $q->execute($p);
    foreach($q->fetchAll() as $r){
        $days[$r['day']][$r['act']]=($days[$r['day']][$r['act']]??0)+(int)$r['c'];
    }
    [$wa,$pa]=fw_where($dates,$fd,$fa,true);
    foreach(['src','dst','dport','rule'] as $k){
        $q=db()->prepare("SELECT v,SUM(cnt) c FROM log_fw_dtop$wa AND k=? GROUP BY v ORDER BY c DESC LIMIT 300");
        $q->execute(array_merge($pa,[$k]));
        foreach($q->fetchAll() as $r){
            $acc[$k][$r['v']]=($acc[$k][$r['v']]??0)+(int)$r['c'];
        }
    }
}
function fw_build_day($day)
{
    global $FWK,$FWC,$FWG;
    $rows=[];
    $q=db()->prepare('SELECT server_id,act,SUM(cnt) c FROM log_fw_daily WHERE day=? GROUP BY server_id,act');
    $q->execute([$day]);
    foreach($q->fetchAll() as $r){
        $rows[]=[$day,(int)$r['server_id'],$r['act'],'tot','',(int)$r['c']];
    }
    foreach($FWK as $k=>$col){
        $q=db()->prepare("SELECT server_id,act,$col AS v,SUM(cnt) c FROM log_fw_daily WHERE day=? AND ".$FWC[$k]." GROUP BY server_id,act,".$FWG[$k]);
        $q->execute([$day]);
        $grp=[];
        foreach($q->fetchAll() as $r){
            $grp[$r['server_id'].'|'.$r['act']][]=[(int)$r['server_id'],$r['act'],(string)$r['v'],(int)$r['c']];
        }
        foreach($grp as $g){
            usort($g,fn($a,$b)=>$b[3]<=>$a[3]);
            foreach(array_slice($g,0,300) as $x){
                $rows[]=[$day,$x[0],$x[1],$k,mb_substr($x[2],0,60),$x[3]];
            }
        }
    }
    foreach(array_chunk($rows,300) as $ch){
        $ph=implode(',',array_fill(0,count($ch),'(?,?,?,?,?,?)'));
        $flat=[];
        foreach($ch as $r){
            foreach($r as $v) $flat[]=$v;
        }
        db()->prepare('INSERT INTO log_fw_dtop(day,server_id,act,k,v,cnt) VALUES '.$ph.' ON DUPLICATE KEY UPDATE cnt=VALUES(cnt)')->execute($flat);
    }
    db()->prepare('INSERT IGNORE INTO log_fw_dtop_done(day) VALUES(?)')->execute([$day]);
    db()->exec('DELETE FROM log_fw_dtop WHERE day<DATE_SUB(CURDATE(),INTERVAL 400 DAY)');
    db()->exec('DELETE FROM log_fw_dtop_done WHERE day<DATE_SUB(CURDATE(),INTERVAL 400 DAY)');
}
try{
    $devs=db()->query('SELECT id,name FROM servers WHERE is_services=0 ORDER BY name')->fetchAll();
    $all=[];
    for($t=strtotime($from);$t<=strtotime($to)&&count($all)<400;$t+=86400){
        $all[]=date('Y-m-d',$t);
    }
    $today=date('Y-m-d');
    $closed=array_values(array_filter($all,fn($d)=>$d<$today));
    $done=[];
    $roll=false;
    if($closed){
        try{
            $q=db()->prepare('SELECT day FROM log_fw_dtop_done WHERE day IN ('.implode(',',array_fill(0,count($closed),'?')).')');
            $q->execute($closed);
            $done=array_flip($q->fetchAll(PDO::FETCH_COLUMN));
            $roll=true;
        }catch(Throwable $e){
            $roll=false;
        }
    }
    if($roll){
        // summarise up to 6 missing finished days per page load, newest first; the rest are counted live this time
        $miss=array_reverse(array_values(array_filter($closed,fn($d)=>!isset($done[$d]))));
        foreach(array_slice($miss,0,6) as $d){
            fw_build_day($d);
            $done[$d]=1;
        }
    }
    $rolled=$roll?array_values(array_filter($closed,fn($d)=>isset($done[$d]))):[];
    $live=array_values(array_diff($all,$rolled));
    $acc=[];
    fw_rollup($rolled,$fd,$fa,$days,$acc);
    fw_live($live,$fd,$fa,$days,$acc);
    krsort($days);
    foreach($acc as $k=>$m){
        arsort($m);
        foreach(array_slice($m,0,15,true) as $v=>$c){
            $tops[$k][]=['v'=>(string)$v,'c'=>$c];
        }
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
