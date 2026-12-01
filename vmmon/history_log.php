<?php
// History -> Trap / syslog: the global event list with filters. Included by history.php (v=log).
require_once __DIR__.'/config.php';
require_once __DIR__.'/lib.php';
require_once __DIR__.'/recv_lib.php';
$LM=(($LOGMODE??'trap')==='syslog')?'syslog':'trap';
$BASE=$LM==='syslog'?'syslog.php':'history.php';
if(!function_exists('top')||!isset($_SESSION['u'])){
    http_response_code(403);
    exit;
}
// Link an unknown sender IP to a device (admin)
if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['a']??'')==='map'){
    csrf_check();
    if(!is_admin()){
        http_response_code(403);
        exit(t('Du har bara läsbehörighet.','You have read-only access.'));
    }
    $ip=trim((string)($_POST['ip']??''));
    $sid=(int)($_POST['sid']??0);
    if(filter_var($ip,FILTER_VALIDATE_IP)){
        $m=json_decode((string)setting('log_map','{}'),true)?:[];
        if($sid>0){
            $m[$ip]=$sid;
            db()->prepare('UPDATE log_events SET server_id=? WHERE src_ip=? AND server_id IS NULL')->execute([$sid,$ip]);
        } else unset($m[$ip]);
        set_setting('log_map',json_encode($m));
        $_SESSION['flash']=$sid>0?sprintf(t('%s är nu kopplad till enheten. Mottagaren läser om kopplingen inom ~10 sekunder.','%s is now linked to the device. The receiver reloads the mapping within ~10 seconds.'),$ip):t('Koppling borttagen.','Link removed.');
    }
    $bk=(string)($_POST['back']??'');
    header('Location: '.(strpos($bk,$BASE)===0?$bk:($LM==='syslog'?'syslog.php':'history.php?v=log')));
    exit;
}
$SV=sev_names();
$err='';
function lg_dt($k){
    $s=trim((string)($_GET[$k]??''));
    if(!preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})$/',$s,$m)) return '';
    return strtotime($m[1].' '.$m[2].':00')?$m[1].'T'.$m[2]:'';
}
$from=lg_dt('from');
$to=lg_dt('to');
if(!isset($_GET['from'])&&!isset($_GET['to'])){
    $from=date('Y-m-d\TH:i',time()-86400);
    $to=date('Y-m-d\TH:i');
}
$fk=in_array($_GET['kind']??'',['trap','syslog'],true)?$_GET['kind']:'';
$fk=$LM==='syslog'?'syslog':'trap';
$fs=($_GET['sev']??'')!==''?max(0,min(7,(int)$_GET['sev'])):'';
$fd=trim((string)($_GET['dev']??''));
$fq=trim((string)($_GET['q']??''));
$lim=in_array((int)($_GET['n']??0),[200,500,1000,2000],true)?(int)$_GET['n']:500;
$w=[];
$p=[];
if($from){
    $w[]='e.ts>=?';
    $p[]=str_replace('T',' ',$from).':00';
}
if($to){
    $w[]='e.ts<=?';
    $p[]=str_replace('T',' ',$to).':59';
}
if($fk){
    $w[]='e.kind=?';
    $p[]=$fk;
}
if($fs!==''){
    $w[]='e.sev<=?';
    $p[]=$fs;
}
if($fd==='u') $w[]='e.server_id IS NULL';
elseif(ctype_digit($fd)&&$fd!==''){
    $w[]='e.server_id=?';
    $p[]=(int)$fd;
}
if($fq!==''){
    $w[]='(e.msg LIKE ? OR e.host LIKE ? OR e.prog LIKE ? OR e.oid LIKE ? OR e.src_ip LIKE ?)';
    for($i=0;$i<5;$i++) $p[]='%'.$fq.'%';
}
$FW=['act'=>'act','dir'=>'dir','proto'=>'proto','src'=>'src','sport'=>'sport','dst'=>'dst','dport'=>'dport','in'=>'fin','out'=>'fout','rule'=>'frule'];
$ff=[];
foreach($FW as $k=>$g) $ff[$k]=mb_substr(trim((string)($_GET[$g]??'')),0,120);
foreach(log_fw_where($ff,$p,'e.') as $x) $w[]=$x;
$fpg=mb_substr(trim((string)($_GET['prog']??'')),0,60);
if($fpg!==''){
    $w[]='e.prog LIKE ?';
    $p[]=addcslashes($fpg,'%_\\').'%';
}
$frt=in_array($_GET['rt']??'',['fw','other'],true)?$_GET['rt']:'';
if($frt==='fw') $w[]='(e.fw_act IS NOT NULL OR e.fw_proto IS NOT NULL)';
elseif($frt==='other') $w[]='(e.fw_act IS NULL AND e.fw_proto IS NULL)';
function lg_url($set){
    global $LM,$BASE;
    $q=$_GET;
    if($LM==='syslog') unset($q['v']);
    else $q['v']='log';
    foreach($set as $k=>$v){
        if($v===null) unset($q[$k]);
        else $q[$k]=$v;
    }
    return $BASE.'?'.http_build_query($q);
}
$wh=$w?' WHERE '.implode(' AND ',$w):'';
$rows=[];
$tot=0;
$devs=[];
$hasU=false;
$bef=ctype_digit((string)($_GET['before']??''))?(int)$_GET['before']:0;
$aft=ctype_digit((string)($_GET['after']??''))?(int)$_GET['after']:0;
$CAP=10000;
$more=false;
$newer=false;
try{
    $c=db()->prepare('SELECT COUNT(*) FROM (SELECT 1 FROM log_events e'.$wh.' LIMIT '.($CAP+1).') x');
    $c->execute($p);
    $tot=(int)$c->fetchColumn();
    $w2=$w;
    $p2=$p;
    $ord='DESC';
    if($bef){
        $w2[]='e.id<?';
        $p2[]=$bef;
    } elseif($aft){
        $w2[]='e.id>?';
        $p2[]=$aft;
        $ord='ASC';
    }
    $q=db()->prepare('SELECT e.*,s.name sname FROM log_events e LEFT JOIN servers s ON s.id=e.server_id'.($w2?' WHERE '.implode(' AND ',$w2):'').' ORDER BY e.id '.$ord.' LIMIT '.($lim+1));
    $q->execute($p2);
    $rows=$q->fetchAll();
    if(count($rows)>$lim){
        array_pop($rows);
        if($ord==='ASC') $newer=true;
        else $more=true;
    }
    if($ord==='ASC'){
        $rows=array_reverse($rows);
    }
    if($bef) $newer=true;
    if($aft) $more=true;
    $ld=log_devs_all();
    $lids=array_map('intval',$ld[$LM==='syslog'?'syslog':'trap']??[]);
    if(ctype_digit($fd)) $lids[]=(int)$fd;
    $lids=array_values(array_unique(array_filter($lids)));
    $devs=$lids?db()->query('SELECT id,name FROM servers WHERE is_services=0 AND id IN ('.implode(',',$lids).') ORDER BY name')->fetchAll():[];
    $hasU=in_array(0,array_map('intval',$ld[$LM==='syslog'?'syslog':'trap']??[]),true)||$fd==='u';
}
catch(Throwable $e){
    $err=t('Tabellen log_events saknas – kör den senaste SQL-filen (Uppdatera-fliken) först.','The log_events table is missing – run the latest SQL file (Update tab) first.');
}
foreach($rows as &$rr) foreach(['fw_act','fw_dir','fw_proto','fw_src','fw_dst','fw_sport','fw_dport','fw_in','fw_out','fw_rule'] as $kk) $rr[$kk]=$rr[$kk]??null;
unset($rr);
$beat=time()-(int)setting('recv_beat',0);
$ri=json_decode((string)setting('recv_info',''),true)?:[];
$run=$beat<40&&($LM==='trap'?(int)($ri['trap']??0):((int)($ri['syslog']??0)||(int)($ri['tcp']??0)));
top($LM==='syslog'?'Syslog':t('Historik','History'));
flash();
?>
<h2><?= $LM==='syslog'?'Syslog':t('Historik','History') ?></h2>
<?php if($LM==='syslog'): ?><div class="rngn"><a class="btn sm on" href="syslog.php"><?= t('Loggrader','Log lines') ?></a><a class="btn sm" href="syslog.php?v=sum"><?= t('Brandvägg, sammanställning','Firewall summary') ?></a></div>
<?php else: ?><?php hist_tabs('log'); ?><?php endif; ?>
<?php if(!$err): ?><p class="card <?= $run?'okt':'badt' ?>"><?php if($run): ?>● <?= t('Mottagaren körs','The receiver is running') ?> (<?= $LM==='trap'?'SNMP trap UDP '.(int)($ri['trap']??0):h(implode(', ',array_filter([($ri['syslog']??0)?'syslog UDP '.(int)$ri['syslog']:'',!empty($ri['tcp'])?'syslog TCP '.(int)$ri['tcp']:'']))) ?>)<?php if(!empty($ri['err'])) echo ' – '.h($ri['err']); ?>
<?php else: ?>○ <?= t('Mottagaren körs inte, så inga nya händelser tas emot.','The receiver is not running, so no new events are received.') ?> <a href="settings.php?v=syslog"><?= t('Se Konfiguration → Syslog','See Configuration → Syslog') ?></a><?php endif; ?></p><?php endif; ?>
<?php if(!empty($ri['cnt']['drop'])&&$run): ?><p class="card badt">⚠ <?= sprintf(t('%d rader har släppts sedan mottagaren startade (för många per minut från en avsändare). Höj eller stäng av gränsen under Konfiguration → Syslog.','%d lines were dropped since the receiver started (too many per minute from one sender). Raise or disable the limit under Configuration → Syslog.'),(int)$ri['cnt']['drop']) ?></p><?php endif; ?>
<form method="get" class="card hf"><?php if($LM==='trap'): ?><input type="hidden" name="v" value="log"><?php endif; ?>
 <label class="hl"><span><?= t('Från','From') ?></span><input type="datetime-local" name="from" value="<?= h($from) ?>"></label>
 <label class="hl"><span><?= t('Till','To') ?></span><input type="datetime-local" name="to" value="<?= h($to) ?>"></label>
 <label class="hl"><span><?= t('Allvarlighet (minst)','Severity (at least)') ?></span><select name="sev"><option value=""><?= t('Alla','All') ?></option><?php foreach($SV as $k=>$n) echo '<option value="'.$k.'"'.($fs!==''&&$fs===$k?' selected':'').'>'.$k.' – '.h($n).'</option>'; ?></select></label>
 <label class="hl"><span><?= t('Enhet','Device') ?></span><select name="dev"><option value=""><?= t('Alla','All') ?></option><?php if($hasU): ?><option value="u"<?= $fd==='u'?' selected':'' ?>><?= t('Okänd avsändare','Unknown sender') ?></option><?php endif; ?><?php foreach($devs as $d) echo '<option value="'.(int)$d['id'].'"'.($fd===(string)$d['id']?' selected':'').'>'.h($d['name']).'</option>'; ?></select></label>
 <label class="hl"><span><?= t('Sök','Search') ?></span><input name="q" value="<?= h($fq) ?>"></label>
<?php if($LM==='syslog'): ?>
 <label class="hl"><span><?= t('Rader','Rows') ?></span><select name="rt"><option value=""><?= t('Alla','All') ?></option><option value="fw"<?= $frt==='fw'?' selected':'' ?>><?= t('Bara brandväggstrafik','Firewall traffic only') ?></option><option value="other"<?= $frt==='other'?' selected':'' ?>><?= t('Övriga loggrader (DHCP, system …)','Other log lines (DHCP, system …)') ?></option></select></label>
 <label class="hl"><span><?= t('Program','Program') ?></span><input name="prog" value="<?= h($fpg) ?>" size="14" placeholder="kea-dhcp4"></label>
<?php endif; ?>
 <label class="hl"><span><?= t('Visa max','Show up to') ?></span><select name="n"><?php foreach([200,500,1000,2000] as $x) echo '<option'.($lim===$x?' selected':'').'>'.$x.'</option>'; ?></select></label>
<?php if($LM==='syslog'): ?>
<div style="flex:1 0 100%;margin:4px 0 0;border-top:1px solid var(--bd);padding-top:10px" class="mut"><b>Syslog</b> <small><?= t('Flera värden med komma, "!" först = utom, * = jokertecken, IP kan vara 10.0.0.0/8, port 1024-2000.','Several values separated by commas, leading "!" = except, * = wildcard, IP can be 10.0.0.0/8, port 1024-2000.') ?></small></div>
 <label class="hl"><span><?= t('Åtgärd','Action') ?></span><select name="act"><option value=""><?= t('Alla','All') ?></option><?php foreach(['pass'=>'Pass / allow','block'=>'Block / drop','reject'=>'Reject'] as $k=>$n) echo '<option value="'.$k.'"'.($ff['act']===$k?' selected':'').'>'.h($n).'</option>'; ?></select></label>
 <label class="hl"><span><?= t('Riktning','Direction') ?></span><select name="dir"><option value=""><?= t('Alla','All') ?></option><?php foreach(['in'=>'in','out'=>'out','fwd'=>'fwd'] as $k=>$n) echo '<option value="'.$k.'"'.($ff['dir']===$k?' selected':'').'>'.h($n).'</option>'; ?></select></label>
 <label class="hl"><span><?= t('Protokoll','Protocol') ?></span><select name="proto"><option value=""><?= t('Alla','All') ?></option><?php
$PR=['tcp','udp','icmp','icmp6','ipv6-icmp','igmp','gre','esp','ah','ospf','pim','carp','vrrp','sctp'];
if($ff['proto']!==''&&!in_array($ff['proto'],$PR,true)) array_unshift($PR,$ff['proto']);
foreach($PR as $x) echo '<option value="'.h($x).'"'.($ff['proto']===$x?' selected':'').'>'.h(strtoupper($x)).'</option>';
?></select></label>
 <label class="hl"><span><?= t('Från IP','From IP') ?></span><input name="src" value="<?= h($ff['src']) ?>" size="18" placeholder="10.0.0.0/8"></label>
 <label class="hl"><span><?= t('Från port','From port') ?></span><input name="sport" value="<?= h($ff['sport']) ?>" size="9"></label>
 <label class="hl"><span><?= t('Till IP','To IP') ?></span><input name="dst" value="<?= h($ff['dst']) ?>" size="18" placeholder="!192.168.1.*"></label>
 <label class="hl"><span><?= t('Till port','To port') ?></span><input name="dport" value="<?= h($ff['dport']) ?>" size="12" placeholder="22,80,443"></label>
 <label class="hl"><span><?= t('Interface in (från)','Interface in (from)') ?></span><input name="fin" value="<?= h($ff['in']) ?>" size="10" placeholder="em1"></label>
 <label class="hl"><span><?= t('Interface ut (till)','Interface out (to)') ?></span><input name="fout" value="<?= h($ff['out']) ?>" size="10" placeholder="em0*"></label>
 <label class="hl"><span><?= t('Regel','Rule') ?></span><input name="frule" value="<?= h($ff['rule']) ?>" size="10"></label>
<?php endif; ?>
 <div class="hbt"><button class="btn" type="submit"><?= t('Filtrera','Filter') ?></button><a class="btn sm gh" href="<?= $LM==='syslog'?'syslog.php':'history.php?v=log' ?>"><?= t('Återställ filter','Reset filters') ?></a><label class="chk" style="margin-left:8px"><input type="checkbox" id="lgauto"> <?= t('Uppdatera var 10:e sekund','Refresh every 10 s') ?></label></div></form>
<div id="lgres">
<p class="mut"><?= $err?h($err):(($tot>$CAP?'10 000+':$tot).' '.t('händelser i valt tidsspann','events in the selected period').($rows?' · '.t('visar','showing').' '.count($rows):'')) ?><?= ($fq!==''&&$from&&$to&&strtotime(str_replace('T',' ',$to))-strtotime(str_replace('T',' ',$from))>3*86400)?' · '.t('Textsökning är långsam över långa perioder – korta ner Från/Till eller filtrera på IP/port.','Text search is slow over long periods – narrow From/To or filter on IP/port.'):'' ?></p>
<?php if($rows&&($newer||$more)): ?><p><?php
if($newer) echo '<a class="btn sm" href="'.h(lg_url(['after'=>$rows[0]['id'],'before'=>null])).'">‹ '.t('Nyare','Newer').'</a> ';
if($more) echo '<a class="btn sm" href="'.h(lg_url(['before'=>$rows[count($rows)-1]['id'],'after'=>null])).'">'.t('Äldre','Older').' ›</a>';
?></p><?php endif; ?>
<div class="tw"><table class="card"><tr><th><?= t('Tid','Time') ?></th><th><?= t('Enhet','Device') ?></th><th><?= t('Typ','Type') ?></th><th><?= t('Nivå','Level') ?></th><th><?= t('Avsändare','Source') ?></th><th><?= t('Meddelande','Message') ?></th></tr>
<?php
foreach($rows as $r): $sv=(int)$r['sev'];
$cls=$sv<=3?'badt':($sv===4?'warnt':'');
?>
<tr><td style="white-space:nowrap"><?= h($r['ts']) ?></td><td><?php
if($r['sname']!==null) echo h($r['sname']);
else {
    echo '<span class="mut">'.h($r['src_ip']).'</span>';
    if(is_admin()){
?>
 <form method="post" class="inline" style="display:inline-flex;gap:4px;margin-left:6px"><?= csrf_field() ?><input type="hidden" name="a" value="map"><input type="hidden" name="ip" value="<?= h($r['src_ip']) ?>"><input type="hidden" name="back" value="<?= h($BASE.'?'.$_SERVER['QUERY_STRING']) ?>"><select name="sid" style="max-width:150px"><option value="0"><?= t('Koppla till…','Link to…') ?></option><?php foreach($devs as $d) echo '<option value="'.(int)$d['id'].'">'.h($d['name']).'</option>'; ?></select><button class="btn sm"><?= t('Spara','Save') ?></button></form><?php
}
}
?></td>
<td><?= $r['kind']==='trap'?'SNMP trap':'Syslog' ?></td><td class="<?= $cls ?>"><?= h($SV[$sv]??$sv) ?></td><td><?= h($r['src_ip']) ?><?php
if($r['prog']){
    $pb=preg_replace('/\[\d+\]$/','',(string)$r['prog']);
    echo ' · <a href="'.h(lg_url(['prog'=>$pb])).'" title="'.h(t('Visa bara program ','Show only program ').$pb).'">'.h($r['prog']).'</a>';
}
?></td><td class="det" style="white-space:normal;word-break:break-word"><?php
if($r['fw_src']!==null&&$r['fw_src']!==''): $ac=(string)$r['fw_act'];
$acc=$ac==='pass'?'okt':($ac===''?'':'badt');
$lk=fn($k,$v,$t)=>'<a href="'.h(lg_url([$k=>$v])).'" title="'.h(t('Filtrera på ','Filter on ').$v).'">'.h($t).'</a>';
?>
 <span title="<?= h($r['msg']) ?>"><?php if($ac!=='') echo '<b class="'.$acc.'">'.h(strtoupper($ac)).'</b> '; ?><?= $r['fw_dir']?'<small class="mut">'.h($r['fw_dir']).'</small> ':'' ?><?= $r['fw_proto']?$lk('proto',$r['fw_proto'],$r['fw_proto']).' ':'' ?><?= $lk('src',$r['fw_src'],$r['fw_src']) ?><?= $r['fw_sport']!==null?':'.$lk('sport',(string)$r['fw_sport'],(string)$r['fw_sport']):'' ?> → <?= $lk('dst',$r['fw_dst'],$r['fw_dst']) ?><?= $r['fw_dport']!==null?':'.$lk('dport',(string)$r['fw_dport'],(string)$r['fw_dport']):'' ?>
 <small class="mut"><?= $r['fw_in']?' '.t('in','in').' '.$lk('fin',$r['fw_in'],$r['fw_in']):'' ?><?= $r['fw_out']?' '.t('ut','out').' '.$lk('fout',$r['fw_out'],$r['fw_out']):'' ?><?= $r['fw_rule']?' · '.t('regel','rule').' '.$lk('frule',$r['fw_rule'],$r['fw_rule']):'' ?></small></span>
<?php
else: echo $r['kind']==='trap'?trap_msg_html($r['msg']):h($r['msg']);
endif;
?></td></tr>
<?php
endforeach;
if(!$rows&&!$err) echo '<tr><td colspan="6" class="mut">'.t('Inga händelser i valt tidsspann.','No events in the selected period.').'</td></tr>';
?></table></div></div>
<script nonce="<?= CSPN ?>">
(function () {
    var c = document.getElementById('lgauto'),
        k = 'vm_lgauto',
        t = null,
        busy = false;
    try {
        c.checked = localStorage.getItem(k) === '1';
    } catch (e) {}
    function r() {
        if (busy || !c.checked || /[?&](before|after)=/.test(location.search)) return;
        busy = true;
        var u = new URL(location.href);
        u.searchParams.set('to', '');
        fetch(u.toString(), { credentials: 'same-origin' })
            .then(function (x) {
                return x.text();
            })
            .then(function (h) {
                var d = new DOMParser().parseFromString(h, 'text/html'),
                    n = d.getElementById('lgres'),
                    o = document.getElementById('lgres');
                if (n && o) o.innerHTML = n.innerHTML;
            })
            .catch(function () {})
            .then(function () {
                busy = false;
            });
    }
    function s() {
        clearInterval(t);
        if (c.checked) t = setInterval(r, 10000);
    }
    c.onchange = function () {
        try {
            localStorage.setItem(k, c.checked ? '1' : '0');
        } catch (e) {}
        s();
    };
    s();
})();
</script>
<?php
if(function_exists('bottom')) bottom();
exit;
