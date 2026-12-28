<?php
require 'config.php';
require 'lib.php';
need_login();
track_user();
csrf_check();
if($_SERVER['REQUEST_METHOD']==='POST'&&!is_admin()){
    http_response_code(403);
    exit(t('Du har bara läsbehörighet.','You have read-only access.'));
}
function picker_of($m){
    if(strpos($m,'sys_')===0) return 'p_sys';
    if($m==='offline') return 'p_off';
    if(in_array($m,['swap','hw_temp','hw_fan'],true)) return 'p_hw';
    if(in_array($m,['cpu','mem','users'],true)) return 'p_cpu';
    if($m==='disk') return 'p_disk';
    if(in_array($m,['smart','smart_temp'],true)) return 'p_smart';
    if($m==='log_event') return 'p_log';
    if($m==='src_snmp') return 'p_snmp';
    if(in_array($m,['check','check_ms'],true)) return 'p_chk';
    if(strpos($m,'net_')===0) return 'p_net';
    if(strpos($m,'nw_')===0) return 'p_nw';
    if(strpos($m,'st_')===0) return 'p_st';
    if(strpos($m,'bmc_')===0) return 'p_bmc';
    if(strpos($m,'hv_vm_')===0) return 'p_vm';
    if(strpos($m,'hv_')===0) return 'p_hv';
    return 'p_srv';
}
$M=metric_labels();
$RG=[];
try{
    foreach(db()->query('SELECT id,name FROM alert_rule_groups ORDER BY sort_order,id')->fetchAll() as $g) $RG[(int)$g['id']]=$g['name'];
}catch(Throwable $e){}

$unit=['users'=>'','cpu'=>'%','mem'=>'%','disk'=>'%','net_util'=>'%','check_ms'=>'ms','net_err'=>'/min','net_drop'=>'/min','net_crc'=>'/min','swap'=>'%','hw_temp'=>'°C','hw_fan'=>'RPM','hv_cpu'=>'%','hv_mem'=>'%','hv_storage'=>'%','hv_vm_cpu'=>'%','hv_vm_mem'=>'%','nw_temp'=>'°C','st_temp'=>'°C','bmc_temp'=>'°C','smart_temp'=>'°C','log_event'=>'×'];
$grp=[t('Resurser','Resources')=>['cpu','mem','swap','disk','users'],t('Hårdvara (servrar och hostar)','Hardware (servers and hosts)')=>['hw_temp','hw_fan'],t('Tjänster','Services')=>['check','check_ms'],t('Servrar','Servers')=>['offline','smart','smart_temp','src_snmp','src_zabbix','zbx','src_pbs'],t('Loggar','Logs')=>['log_event'],t('Nätverk','Network')=>['nw_ping','nw_down','nw_temp','nw_psu','nw_fan','nw_hw'],t('Interface (alla enhetstyper)','Interfaces (all device types)')=>['net_down','net_err','net_crc','net_drop','net_util'],t('Virtualisering','Virtualization')=>['hv_ping','hv_down','hv_cpu','hv_mem','hv_storage','hv_vm_down','hv_vm_cpu','hv_vm_mem'],t('Lagringsenheter','Storage devices')=>['st_ping','st_down','st_temp','st_psu','st_fan','st_hw','st_health'],'BMC'=>['bmc_ping','bmc_down','bmc_temp','bmc_psu','bmc_fan','bmc_hw','bmc_health'],t('VM Monitor själv','VM Monitor itself')=>['sys_worker','sys_zbx','sys_recv']];

if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    $rid=(int)($_POST['rid']??0);
    if(in_array($a,['grp_add','grp_ren','grp_del','grp_up','grp_down','grp_move'],true)){
        $gid=(int)($_POST['gid']??0);
        $gn=mb_substr(trim((string)($_POST['name']??'')),0,80);
        $ok=true;
        try{
            $pdo=db();
            if($a==='grp_add'&&$gn!=='') $pdo->prepare('INSERT INTO alert_rule_groups(name,sort_order) VALUES(?,?)')->execute([$gn,(int)$pdo->query('SELECT COALESCE(MAX(sort_order),0)+1 FROM alert_rule_groups')->fetchColumn()]);
            elseif($a==='grp_ren'&&$gn!==''&&$gid>0) $pdo->prepare('UPDATE alert_rule_groups SET name=? WHERE id=?')->execute([$gn,$gid]);
            elseif($a==='grp_del'&&$gid>0){
                $pdo->prepare('UPDATE alert_rules SET group_id=NULL WHERE group_id=?')->execute([$gid]);
                $pdo->prepare('DELETE FROM alert_rule_groups WHERE id=?')->execute([$gid]);
            }
            elseif(($a==='grp_up'||$a==='grp_down')&&$gid>0){
                $ids=$pdo->query('SELECT id FROM alert_rule_groups ORDER BY sort_order,id')->fetchAll(PDO::FETCH_COLUMN);
                $i=array_search($gid,array_map('intval',$ids),true);
                $j=$a==='grp_up'?$i-1:$i+1;
                if($i!==false&&isset($ids[$j])){
                    $t=$ids[$i];
                    $ids[$i]=$ids[$j];
                    $ids[$j]=$t;
                }
                foreach($ids as $n=>$x) $pdo->prepare('UPDATE alert_rule_groups SET sort_order=? WHERE id=?')->execute([$n+1,$x]);
            }
            elseif($a==='grp_move'&&$rid>0){
                if($gid>0&&!$pdo->prepare('SELECT 1 FROM alert_rule_groups WHERE id=?')->execute([$gid])) $ok=false;
                else {
                    $q=$pdo->prepare('SELECT COUNT(*) FROM alert_rule_groups WHERE id=?');
                    $q->execute([$gid]);
                    if($gid>0&&!(int)$q->fetchColumn()) $ok=false;
                    else $pdo->prepare('UPDATE alert_rules SET group_id=? WHERE id=?')->execute([$gid>0?$gid:null,$rid]);
                }
            }
        }catch(Throwable $e){
            $ok=false;
            $_SESSION['flash']=t('Kunde inte spara gruppen – kör den senaste SQL-filen under fliken Uppdatera.','Could not save the group – run the latest SQL file on the Update tab.');
        }
        if($a==='grp_move'){
            header('Content-Type: application/json');
            echo json_encode(['ok'=>$ok]);
            exit;
        }
        header('Location: alerts.php');
        exit;
    }
    if($a==='pause_all'){
        $m=(int)($_POST['mins']??0);
        set_setting('alerts_paused_until',$m>0?db()->query('SELECT DATE_ADD(NOW(),INTERVAL '.$m.' MINUTE)')->fetchColumn():'9999-12-31 23:59:59');
    }
    if($a==='resume_all') set_setting('alerts_paused_until','');
    if($a==='save'){
        $m=$_POST['metric']??'';
        $ne=!empty($_POST['n_email'])?1:0;
        $nt=!empty($_POST['n_tg'])?1:0;
        $nw=!empty($_POST['n_wh'])?1:0;
        $ns=!empty($_POST['n_sms'])?1:0;
        $ng=!empty($_POST['n_signal'])?1:0;
        $nn=!empty($_POST['n_ntfy'])?1:0;
        $np=!empty($_POST['n_push'])?1:0;
        $nh=!empty($_POST['n_hd'])?1:0;
        $tg=[];
        $net=strpos($m,'net_')===0;
        $mode=$_POST['mode_'.picker_of($m)]??'all';
        if($mode==='grp'){
            foreach(array_unique(array_map('intval',(array)($_POST['tg']??[]))) as $x) if($x>0) $tg[]=['g'=>$x];
        }
        if($mode==='sel'){
            foreach((array)($_POST['ts']??[]) as $x) $tg[]=['s'=>(int)$x];
            if(in_array($m,['check','check_ms'],true)) foreach((array)($_POST['tc']??[]) as $x) $tg[]=['c'=>(int)$x];
            if($net){
                $ti=[];
                foreach((array)($_POST['ti']??[]) as $x) if(preg_match('/^(\d+):\d+$/',(string)$x,$mx)){
                    $tg[]=['i'=>(string)$x];
                    $ti[$mx[1]]=1;
                }
                $tg=array_values(array_filter($tg,fn($y)=>!isset($y['s'])||!isset($ti[$y['s']])));
            }
            if(strpos($m,'hv_vm_')===0) foreach((array)($_POST['tv']??[]) as $x) if(preg_match('/^\d+:.+$/',(string)$x)) $tg[]=['v'=>(string)$x];
        }
        if(!isset($M[$m])||(!$ne&&!$nt&&!$nw&&!$ns&&!$ng&&!$nn&&!$np)){
            $_SESSION['flash']=t('Ogiltig regel – välj minst en kanal (e-post, Telegram eller webhook).','Invalid rule – select at least one channel (email, Telegram or webhook).');
        }
        elseif(in_array($mode,['sel','grp'],true)&&!$tg){
            $_SESSION['flash']=t('Välj minst ett objekt, eller välj Alla.','Select at least one item, or choose All.');
        }
        else {
            $lg=null;
            if($m==='log_event'){
                $lg=json_encode(['src'=>in_array($_POST['lg_src']??'',['trap','syslog'],true)?$_POST['lg_src']:'any','sev'=>max(0,min(7,(int)($_POST['lg_sev']??7))),'pat'=>mb_substr(trim((string)($_POST['lg_pat']??'')),0,200),'win'=>max(1,min(1440,(int)($_POST['lg_win']??10))),'fa'=>implode(',',array_values(array_intersect(['block','reject','pass'],(array)($_POST['lg_fa']??[])))),'fi'=>mb_substr(trim((string)($_POST['lg_fi']??'')),0,120),'fp'=>mb_substr(trim((string)($_POST['lg_fp']??'')),0,60),'fs'=>mb_substr(trim((string)($_POST['lg_fs']??'')),0,120),'fd'=>mb_substr(trim((string)($_POST['lg_fd']??'')),0,120),'fdp'=>mb_substr(trim((string)($_POST['lg_fdp']??'')),0,120),'grp'=>in_array($_POST['lg_grp']??'',['src','dst'],true)?$_POST['lg_grp']:'','cnt'=>in_array($_POST['lg_cnt']??'',['dport','dst','src'],true)?$_POST['lg_cnt']:'ev','fwb'=>in_array($_POST['lg_fwb']??'',['confirm','auto'],true)?$_POST['lg_fwb']:'','fwb_ttl'=>in_array((int)($_POST['lg_fwbttl']??86400),[0,86400,604800],true)?(int)$_POST['lg_fwbttl']:86400],JSON_UNESCAPED_UNICODE);
            }
            $zk=[];
            if($m==='zbx'){
                $zc=catalog(true)['zabbix']??[];
                foreach((array)($_POST['kinds']??[]) as $x) if(isset($zc[$x])) $zk[]=$x;
            }
            $s247=!empty($_POST['s_247'])?1:0;
            $dy=array_unique(array_filter(str_split(preg_replace('/[^1-7]/','',implode('',(array)($_POST['days']??[]))))));
            sort($dy);
            $sd=implode('',$dy);
            $sf=preg_match('/^\d{2}:\d{2}$/',(string)($_POST['s_from']??''))?$_POST['s_from'].':00':'00:00:00';
            $st=preg_match('/^\d{2}:\d{2}$/',(string)($_POST['s_to']??''))?$_POST['s_to'].':00':'23:59:00';
            if(!$s247&&$sd===''){
                $_SESSION['flash']=t('Välj minst en dag för larmschemat, eller bocka i 24/7.','Select at least one day for the schedule, or tick 24/7.');
                header('Location: alerts.php'.($rid?'?edit='.$rid:''));
                exit;
            }
            $v=[$m,(float)($_POST['threshold']??0),($m==='log_event'?0:max(0,(int)($_POST['minutes']??0))),max(0,(int)($_POST['repeat_min']??0)),'',null,'',$ne,$nt,$nw,$ns,$ng,$nn,$np,$nh,$tg?json_encode($tg):null,$m==='log_event'?$lg:($zk?implode(',',$zk):null),$s247,$s247?'1234567':$sd,$s247?'00:00:00':$sf,$s247?'23:59:00':$st];
            if($rid) db()->prepare('UPDATE alert_rules SET metric=?,threshold=?,minutes=?,repeat_min=?,emails=?,server_id=?,iface=?,notify_email=?,notify_tg=?,notify_wh=?,notify_sms=?,notify_signal=?,notify_ntfy=?,notify_push=?,notify_hd=?,targets=?,kinds=?,s_247=?,s_days=?,s_from=?,s_to=? WHERE id=?')->execute(array_merge($v,[$rid]));
            else {
                db()->prepare('INSERT INTO alert_rules(metric,threshold,minutes,repeat_min,emails,server_id,iface,notify_email,notify_tg,notify_wh,notify_sms,notify_signal,notify_ntfy,notify_push,notify_hd,targets,kinds,s_247,s_days,s_from,s_to) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($v);
                $rid=(int)db()->lastInsertId();
            }
            if($rid){
                try{
                    $rn=mb_substr(trim((string)($_POST['rname']??'')),0,100);
                    db()->prepare('UPDATE alert_rules SET name=? WHERE id=?')->execute([$rn!==''?$rn:null,$rid]);
                }catch(Throwable $e){}
            }
            if($rid){
                try{
                    db()->prepare('UPDATE alert_rules SET template_id=? WHERE id=?')->execute([(int)($_POST['tpl']??0)>0?(int)$_POST['tpl']:null,$rid]);
                }catch(Throwable $e){}
            }
            if($rid&&isset($_POST['rgroup'])){
                try{
                    db()->prepare('UPDATE alert_rules SET group_id=? WHERE id=?')->execute([(int)$_POST['rgroup']>0?(int)$_POST['rgroup']:null,$rid]);
                }catch(Throwable $e){}
            }
        }
    }
    if($a==='del') db()->prepare('DELETE FROM alert_rules WHERE id=?')->execute([$rid]);
    if($a==='toggle') db()->prepare('UPDATE alert_rules SET enabled=1-enabled WHERE id=?')->execute([$rid]);
    header('Location: alerts.php');
    exit;
}
// ---- data for the lists
$servers=db()->query('SELECT * FROM servers ORDER BY is_services,name')->fetchAll();
$ST=[];
foreach($servers as $s){
    $inf=json_decode((string)$s['info'],true)?:[];
    $hn=trim((string)($inf['hostname']??''));
    if($hn!==''&&!preg_match('/^\d+\.\d+\.\d+\.\d+$/',$hn)) $hn=explode('.',$hn)[0];
    $ST[$s['id']]=$s['is_services']?t('Tjänster','Services'):(($s['hv_type']||$s['nw_type'])?($s['name']?:$s['host']):($hn!==''?$hn:($s['host']?:$s['name'])));
}
$cat=catalog(true);
$checks=db()->query('SELECT * FROM server_checks ORDER BY server_id,id')->fetchAll();
$CK=[];
$svcOf=[];
$SVCSET=[];
foreach($servers as $s){
    if($s['is_services']) $SVCSET[$s['id']]=true;
}
foreach($checks as $c){
    $isv=!empty($SVCSET[$c['server_id']]);
    $CK[$c['id']]=$isv?(($c['target']?:'?').' – '.($cat[$c['source']][$c['kind']][0]??$c['kind'])):(($ST[$c['server_id']]??'?').' – '.$c['label']);
}
$nifs=db()->query('SELECT server_id,if_index,name,speed_mbps,oper FROM net_if ORDER BY server_id,name')->fetchAll();
$IFN=[];
foreach($nifs as $i) $IFN[$i['server_id'].':'.$i['if_index']]=($ST[$i['server_id']]??'?').' – '.$i['name'];
$VMN=[];
foreach($servers as $s) if($s['hv_type']){
    foreach((json_decode((string)$s['hv_data'],true)['vms']??[]) as $v) $VMN[$s['id'].':'.$v['k']]=$ST[$s['id']].' – '.$v['n'];
}
$ed=null;
if(isset($_GET['edit'])&&is_admin()){
    $q=db()->prepare('SELECT * FROM alert_rules WHERE id=?');
    $q->execute([(int)$_GET['edit']]);
    $ed=$q->fetch()?:null;
}
$haIds=db()->query("SELECT DISTINCT server_id FROM server_checks WHERE source='ha'")->fetchAll(PDO::FETCH_COLUMN);
$hasHa=(bool)$haIds;
foreach($servers as $s){
    if(strpos((string)$s['info'],'"ha":{')!==false){
        $hasHa=true;
        break;
    }
}
if($hasHa||in_array($ed['metric']??'',['ha_state','ha_supported','ha_updates','ha_unavail'],true)){
    $gk=t('Servrar','Servers');
    $grp[$gk]=array_merge($grp[$gk],['ha_state','ha_supported','ha_updates','ha_unavail']);
}
$tg=$ed?rule_targets($ed,false):['all'=>true,'s'=>[],'c'=>[],'i'=>[],'v'=>[],'g'=>[]];
$emode=$ed&&!$tg['all']&&($tg['s']||$tg['c']||$tg['i']||$tg['v']);
$gmode=$ed&&!$tg['all']&&!$emode&&$tg['g'];
$DGL=dg_all();
function sched_txt($r){
    if(!array_key_exists('s_247',$r)||!empty($r['s_247'])) return '24/7';
    $dn=[1=>t('Mån','Mon'),2=>t('Tis','Tue'),3=>t('Ons','Wed'),4=>t('Tors','Thu'),5=>t('Fre','Fri'),6=>t('Lör','Sat'),7=>t('Sön','Sun')];
    $d=(string)$r['s_days'];
    $ds=$d==='1234567'?t('Alla dagar','Every day'):($d==='12345'?t('Mån–Fre','Mon–Fri'):($d==='67'?t('Lör–Sön','Sat–Sun'):implode(', ',array_map(fn($x)=>$dn[(int)$x]??'',str_split($d)))));
    $f=function($x){
        $x=substr((string)$x,0,5);
        return setting('use24h','1')==='0'?date('g:i A',strtotime($x)):$x;
    };
    return $ds.' '.$f($r['s_from']).'–'.$f($r['s_to']);
}
function rbtn($a,$id,$txt,$cls=''){
    return '<form method="post">'.csrf_field().'<input type="hidden" name="a" value="'.$a.'"><input type="hidden" name="rid" value="'.$id.'"><button class="btn sm '.$cls.'">'.$txt.'</button></form>';
}
function tsum($r,$ST,$CK,$IFN){
    global $VMN,$DGL;
    $tg=rule_targets($r,false);
    if($tg['all']) return [t('Alla (även nya)','All (including new)'),''];
    $p=[];
    $n=[];
    if($tg['g']){
        $gn=[];
        foreach($DGL as $g) if(in_array((int)$g['id'],$tg['g'],true)) $gn[]=$g['name'];
        $p[]=count($tg['g']).' '.t('grupper','groups');
        foreach($gn as $x) $n[]='['.$x.']';
    }
    if($tg['s']){
        $p[]=count($tg['s']).' '.(in_array($r['metric'],['check','check_ms'],true)?t('servrar (alla tjänster)','servers (all services)'):t('servrar','servers'));
        foreach($tg['s'] as $x) $n[]=$ST[$x]??$x;
    }
    if($tg['c']){
        $p[]=count($tg['c']).' '.t('tjänster','services');
        foreach($tg['c'] as $x) $n[]=$CK[$x]??$x;
    }
    if($tg['i']){
        $p[]=count($tg['i']).' interface';
        foreach($tg['i'] as $x) $n[]=$IFN[$x]??$x;
    }
    if($tg['v']){
        $p[]=count($tg['v']).' VM';
        foreach($tg['v'] as $x) $n[]=$VMN[$x]??$x;
    }
    return [implode(' + ',$p),implode(', ',$n)];
}
function pbox($id,$for,$name,$emode,$list){
    $name='mode_'.$id;
    $G=$GLOBALS['GHTML']??'';
    $gm=!empty($GLOBALS['gmode']);
    return '<div class="pickbox" id="'.$id.'" data-for="'.$for.'"><div class="modes"><label><input type="radio" name="'.$name.'" value="all"'.(($emode||$gm)?'':' checked').'> '.t('Alla (även nya)','All (including new)').'</label><label><input type="radio" name="'.$name.'" value="sel"'.($emode?' checked':'').'> '.t('Välj…','Select…').'</label>'.($G!==''?'<label><input type="radio" name="'.$name.'" value="grp"'.($gm?' checked':'').'> '.t('Enhetsgrupper','Device groups').'</label>':'').'</div><div class="pick"'.($emode?'':' style="display:none"').'>'.$list.'</div>'.($G!==''?'<div class="pickg"'.($gm?'':' style="display:none"').'>'.$G.'</div>':'').'</div>';
}
$gp=setting('alerts_paused_until','');
$gpaused=$gp!==''&&(bool)db()->query('SELECT '.db()->quote($gp).'>NOW()')->fetchColumn();
top(t('Larm','Alert'));
flash();
?>
<h2><?= t('Larm','Alert') ?></h2>
<?php alert_tabs('rules'); ?>
<?php if(is_admin()): ?><form method="post" class="card inline"><?= csrf_field() ?>
<?php if($gpaused): ?><input type="hidden" name="a" value="resume_all"><span class="badt">🔧 <?= substr($gp,0,4)==='9999'?t('Alla larm är pausade tills vidare','All alerts are paused indefinitely'):t('Alla larm är pausade till ','All alerts are paused until ').h($gp) ?></span><button class="btn sm go"><?= t('Återuppta larm','Resume alerts') ?></button>
<?php else: ?><input type="hidden" name="a" value="pause_all"><span class="mut"><?= t('Pausa alla larm (t.ex. vid patchning):','Pause all alerts (e.g. during patching):') ?></span>
<select name="mins"><?php foreach([30=>'30 min',60=>'1 h',120=>'2 h',240=>'4 h',480=>'8 h',1440=>'24 h',0=>t('Tills vidare','Indefinitely')] as $k=>$n) echo '<option value="'.$k.'">'.$n.'</option>'; ?></select><button class="btn sm warn"><?= t('Pausa alla larm','Pause all alerts') ?></button><?php endif; ?></form>
<?php elseif($gpaused): ?><p class="card badt">🔧 <?= substr($gp,0,4)==='9999'?t('Alla larm är pausade tills vidare','All alerts are paused indefinitely'):t('Alla larm är pausade till ','All alerts are paused until ').h($gp) ?></p><?php endif; ?>
<?php if(is_admin()): ?>
<p><button type="button" class="btn" id="addbtn">＋ <?= t('Lägg till larmregel','Add alert rule') ?></button> <button type="button" class="btn" id="newgrp">＋ <?= t('Ny grupp','New group') ?></button></p>
<form method="post" id="ngbar" class="card" style="display:none;flex-wrap:wrap;gap:10px;align-items:flex-end"><?= csrf_field() ?><input type="hidden" name="a" value="grp_add"><label class="f" style="margin:0"><?= t('Namn på ny grupp','New group name') ?><input name="name" maxlength="80" required style="width:260px" placeholder="<?= h(t('t.ex. Servrar, Nätverk, Brandvägg','e.g. Servers, Network, Firewall')) ?>"></label><button class="btn go"><?= t('Skapa grupp','Create group') ?></button><button type="button" class="btn" id="ngcancel"><?= t('Avbryt','Cancel') ?></button></form>
<div class="card" id="rpanel" style="display:<?= $ed?'block':'none' ?>"><h3 style="margin-top:0"><?= $ed?t('Ändra larmregel','Edit alert rule'):t('Ny larmregel','New alert rule') ?></h3>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save"><input type="hidden" name="rid" value="<?= $ed['id']??0 ?>">
<label class="f" style="max-width:420px;margin-bottom:12px"><?= t('Namn (valfritt – annars skapas det av regeln)','Name (optional – otherwise generated from the rule)') ?><input name="rname" maxlength="100" value="<?= h($ed['name']??'') ?>" placeholder="<?= h(t('t.ex. Brute force mot RDP','e.g. RDP brute force')) ?>"></label>
<div class="row2"><label class="f"><b>1.</b> <?= t('Vad ska larma?','What should trigger the alert?') ?><select name="metric" id="rtype"><?php
foreach($grp as $gl=>$ms){
    echo '<optgroup label="'.h($gl).'">';
    foreach($ms as $k) echo '<option value="'.$k.'"'.(($ed['metric']??'cpu')===$k?' selected':'').'>'.h($M[$k]).'</option>';
    echo '</optgroup>';
}
?></select></label>
<label class="f" data-for="log_event cpu mem swap hw_temp hw_fan disk check_ms ha_unavail nw_temp st_temp bmc_temp smart_temp net_err net_drop net_crc net_util hv_cpu hv_mem hv_storage hv_vm_cpu hv_vm_mem"><span id="thl"></span><input name="threshold" type="number" min="0" step="any" value="<?= h($ed['threshold']??85) ?>" style="width:140px"></label></div>
<div class="row2"><b>2.</b> <span class="mut"><?= t('Vad ska regeln gälla?','What should the rule apply to?') ?></span></div>
<?php
$GHTML='';
if($DGL){
    $GHTML='';
    foreach($DGL as $g) $GHTML.='<label class="pl"><input type="checkbox" name="tg[]" value="'.(int)$g['id'].'"'.(in_array((int)$g['id'],$tg['g'],true)?' checked':'').'> 🗂️ '.h($g['name']).'</label>';
}
$ICO=['srv'=>'💻','hv'=>'🖥️','nw'=>'🔌','st'=>'🗄️','bmc'=>'🎛️','svc'=>'🌐'];
$TYN=['srv'=>t('Servrar','Servers'),'hv'=>t('Virtualisering','Virtualization'),'nw'=>t('Nätverk','Network'),'st'=>t('Lagring','Storage'),'bmc'=>'BMC'];
$dlist=function($cats,$ha=false,$fw=false) use($servers,$ST,$tg,$haIds,$ICO,$TYN){
    $o='';
    foreach($cats as $cc){
        $b='';
        $arr=array_filter($servers,fn($s)=>dev_cat($s)===$cc&&!($fw&&$cc==='nw'&&!in_array($s['nw_role']??'',['firewall','cloudkey'],true)));
        usort($arr,fn($a,$c)=>strcasecmp((string)$ST[$a['id']],(string)$ST[$c['id']]));
        foreach($arr as $s){
            $b.='<label class="pl"'.($ha&&(strpos((string)$s['info'],'"ha":{')!==false||in_array($s['id'],$haIds??[]))?' data-ha="1"':'').'><input type="checkbox" name="ts[]" value="'.$s['id'].'"'.(in_array((int)$s['id'],$tg['s'],true)?' checked':'').'> '.$ICO[$cc].' '.h($ST[$s['id']]).' <small>'.h($s['host']).'</small></label>';
        }
        if($b!=='') $o.=(count($cats)>1?'<div class="zkh">'.$ICO[$cc].' '.h($TYN[$cc]).'</div>':'').$b;
    }
    return $o;
};
$none=fn($sv)=>'<span class="mut">'.t('Inga '.$sv[0].' ännu.','No '.$sv[1].' yet.').'</span>';
echo '<div class="pickbox" id="p_sys" data-for="sys_worker sys_zbx sys_recv"><span class="mut">'.t('Gäller VM Monitor själv, ingen enhet att välja. Ange ”hur länge” nedan: larmet skickas när tjänsten har varit borta så länge. Regeln kontrolleras av workern, av Zabbix-lyssnaren och av öppna webbläsare, så att en stoppad worker kan upptäckas av de andra.','Applies to VM Monitor itself, there is no device to choose. Set “for how long” below: the alert is sent once the service has been gone that long. The rule is checked by the worker, the Zabbix listener and open browsers, so a stopped worker can be noticed by the others.').'</span></div>';
echo pbox('p_log','log_event','',$emode,$dlist(['srv','hv','nw','st','bmc'])?:$none(['enheter','devices']));
echo pbox('p_off','offline','',$emode,$dlist(['srv'])?:$none(['servrar','servers']));
echo pbox('p_cpu','cpu mem users','',$emode,$dlist(['srv','hv','nw','st'])?:$none(['servrar eller enheter','servers or devices']));
echo pbox('p_hw','swap hw_temp hw_fan','',$emode,$dlist(['srv','hv'])?:$none(['servrar eller hosts','servers or hosts']));
echo pbox('p_disk','disk','',$emode,$dlist(['srv','hv','nw','st'],false,true)?:$none(['servrar, hosts eller lagringsenheter','servers, hosts or storage devices']));
echo pbox('p_smart','smart smart_temp','',$emode,$dlist(['srv','hv','st'])?:$none(['servrar, hosts eller lagringsenheter','servers, hosts or storage devices']));
echo pbox('p_snmp','src_snmp','',$emode,$dlist(['srv','hv','nw','st','bmc'])?:$none(['enheter','devices']));
echo pbox('p_srv','src_zabbix zbx src_pbs ha_state ha_supported ha_updates ha_unavail','',$emode,$dlist(['srv','hv'],true)?:$none(['servrar','servers']));
$cl='';
$srvs=$servers;
$ord=array_flip(['srv','hv','nw','st','bmc','svc']);
$CBYS=[];
foreach($checks as $c) $CBYS[$c['server_id']][]=$c;
usort($srvs,fn($a,$b)=>(($ord[dev_cat($a)]??9)<=>($ord[dev_cat($b)]??9))?:strcasecmp((string)$ST[$a['id']],(string)$ST[$b['id']]));
foreach($srvs as $s){
    $its=$CBYS[$s['id']]??[];
    if(!$its) continue;
    $svc=(int)$s['is_services']===1;
    $ic=$ICO[dev_cat($s)];
    $cl.='<label class="pl hd"><input type="checkbox" name="ts[]" value="'.$s['id'].'"'.(in_array((int)$s['id'],$tg['s'],true)?' checked':'').'> '.$ic.' '.h($svc?t('Fristående tjänster','Standalone services'):$ST[$s['id']]).' <small>('.t('alla tjänster, även nya','all services, including new ones').')</small></label>';
    foreach($its as $c) $cl.='<label class="pl in"><input type="checkbox" name="tc[]" value="'.$c['id'].'"'.(in_array((int)$c['id'],$tg['c'],true)?' checked':'').'> '.$ic.' '.h($CK[$c['id']]).'</label>';
}
echo pbox('p_chk','check check_ms','mode_chk',$emode,$cl?:'<span class="mut">'.t('Inga tjänster ännu.','No services yet.').'</span>');
$il='';
$by=[];
foreach($nifs as $i) $by[$i['server_id']][]=$i;
$NWI=[];
foreach($servers as $s) $NWI[$s['id']]=$ICO[dev_cat($s)];
$ord=array_flip(['srv','hv','nw','st','bmc']);
uksort($by,function($a,$b) use($servers,$ST,$ord){
    $ca=$cb=9;
        foreach($servers as $s){
            if($s['id']==$a)$ca=$ord[dev_cat($s)]??9;
            if($s['id']==$b)$cb=$ord[dev_cat($s)]??9;
        }
        return $ca<=>$cb?:strcasecmp((string)($ST[$a]??''),(string)($ST[$b]??''));
    });
foreach($by as $sid=>$arr){
    $ico=$NWI[$sid]??'💻';
    $open=false;
    foreach($arr as $i) if(in_array($i['server_id'].':'.$i['if_index'],$tg['i'],true)) $open=true;
    $il.='<div class="ifh"><label class="pl hd"><input type="checkbox" name="ts[]" value="'.$sid.'"'.(in_array((int)$sid,$tg['s'],true)?' checked':'').'> '.$ico.' '.h($ST[$sid]??$sid).' <small>('.t('alla interface','all interfaces').')</small></label><button type="button" class="btn sm ift">'.($open?'▾ ':'▸ ').t('Välj interface','Pick interfaces').' ('.count($arr).')</button></div><div class="ifg"'.($open?'':' style="display:none"').'>';
    foreach($arr as $i){
        $k=$i['server_id'].':'.$i['if_index'];
        $il.='<label class="pl in"><input type="checkbox" name="ti[]" value="'.$k.'"'.(in_array($k,$tg['i'],true)?' checked':'').'> '.h($i['name']).' <small>'.((int)$i['speed_mbps']>=1000?round($i['speed_mbps']/1000,1).' Gb/s':((int)$i['speed_mbps']>0?$i['speed_mbps'].' Mb/s':'')).' · '.((int)$i['oper']===1?'up':'down').'</small></label>';
    }
    $il.='</div>';
}
echo pbox('p_net','net_err net_drop net_crc net_down net_util','',$emode,($il?'<div class="mut" style="margin-bottom:4px">'.t('Bocka i enhet(er) – då visas deras interface. Inget interface valt = alla interface på enheten; välj enskilda interface för att begränsa.','Tick device(s) – their interfaces are then shown. No interface ticked = all interfaces on the device; tick individual interfaces to limit the rule.').'</div>':'').$il?:'<span class="mut">'.t('Inga interface hittade ännu (kräver en SNMP-check).','No interfaces found yet (requires an SNMP check).').'</span>');
$hl='';
foreach($servers as $s){
    if(!$s['hv_type']) continue;
    $hl.='<label class="pl"><input type="checkbox" name="ts[]" value="'.$s['id'].'"'.(in_array((int)$s['id'],$tg['s'],true)?' checked':'').'> 🖥️ '.h($ST[$s['id']]).' <small>'.h($s['host']).'</small></label>';
}
$dl=['nw'=>'','st'=>'','bmc'=>''];
foreach($servers as $s){
    $dc=dev_cat($s);
    if(!isset($dl[$dc])) continue;
    $dl[$dc].='<label class="pl"><input type="checkbox" name="ts[]" value="'.$s['id'].'"'.(in_array((int)$s['id'],$tg['s'],true)?' checked':'').'> '.($dc==='st'?'🗄️':($dc==='bmc'?'🎛️':'🔌')).' '.h($ST[$s['id']]).' <small>'.h($s['host']).'</small></label>';
}
echo pbox('p_nw','nw_ping nw_down nw_temp nw_psu nw_fan nw_hw nw_health','mode_nw',$emode,$dl['nw']?:'<span class="mut">'.t('Inga nätverksenheter ännu (Nätverk i menyn).','No network devices yet (Network in the menu).').'</span>');
echo pbox('p_st','st_ping st_down st_temp st_psu st_fan st_hw st_health','mode_st',$emode,$dl['st']?:'<span class="mut">'.t('Inga lagringsenheter ännu (Lagring i menyn).','No storage devices yet (Storage in the menu).').'</span>');
echo pbox('p_bmc','bmc_ping bmc_down bmc_temp bmc_psu bmc_fan bmc_hw bmc_health','mode_bmc',$emode,$dl['bmc']?:'<span class="mut">'.t('Inga BMC-enheter ännu (BMC i menyn).','No BMC devices yet (BMC in the menu).').'</span>');
echo pbox('p_hv','hv_ping hv_down hv_cpu hv_mem hv_storage','mode_hv',$emode,$hl?:'<span class="mut">'.t('Inga hosts ännu (Virtualisering i menyn).','No hosts yet (Virtualization in the menu).').'</span>');
$vl='';
foreach($servers as $s){
    if(!$s['hv_type']) continue;
    $vv=json_decode((string)$s['hv_data'],true)['vms']??[];
    if(!$vv) continue;
    $vl.='<label class="pl hd"><input type="checkbox" name="ts[]" value="'.$s['id'].'"'.(in_array((int)$s['id'],$tg['s'],true)?' checked':'').'> 🖥️ '.h($ST[$s['id']]).' <small>('.t('alla VM:ar, även nya','all VMs, including new ones').')</small></label>';
    foreach($vv as $v){
        $k=$s['id'].':'.$v['k'];
        $vl.='<label class="pl in"><input type="checkbox" name="tv[]" value="'.h($k).'"'.(in_array($k,$tg['v'],true)?' checked':'').'> '.h($v['n']).' <small>'.h($v['state']??'').'</small></label>';
    }
}
echo pbox('p_vm','hv_vm_down hv_vm_cpu hv_vm_mem','mode_vm',$emode,$vl?:'<span class="mut">'.t('Inga VM:ar hittade ännu.','No VMs found yet.').'</span>');
?>

<?php
$zsel=array_filter(array_map('trim',explode(',',(string)($ed['kinds']??''))));
$zg=[];
foreach((catalog(true)['zabbix']??[]) as $zk=>$zv) $zg[$zv[4]??''][$zk]=$zv[0];
echo '<div class="zkbox" data-for="zbx"><div class="mut" style="margin:6px 0 4px">'.t('Vilka Zabbix-kontroller ska larma? (inget valt = alla Zabbix-kontroller)','Which Zabbix checks should alert? (none selected = all Zabbix checks)').'</div><div class="zk">';
foreach($zg as $gn=>$its){
    echo '<div class="zkh">'.h($gn).'</div>';
    foreach($its as $k=>$n) echo '<label class="pl"><input type="checkbox" name="kinds[]" value="'.h($k).'"'.(in_array($k,$zsel,true)?' checked':'').'> '.h($n).'</label>';
}
echo '</div></div>';
?>
<?php
require_once __DIR__.'/recv_lib.php';
$lc=log_rule_cfg($ed?:[]);
$SV=sev_names();
?>
<div class="lgbox row2" data-for="log_event"><label class="f"><?= t('Färdig mall','Template') ?><select id="lg_tpl"><option value=""><?= t('– välj för att fylla i fälten –','– pick to fill in the fields –') ?></option><option value="blk"><?= t('Många blockeringar från samma IP','Many blocks from the same IP') ?></option><option value="scan"><?= t('Portscan (många olika portar från samma IP)','Port scan (many ports from the same IP)') ?></option><option value="brute"><?= t('Brute force mot SSH/RDP','Brute force on SSH/RDP') ?></option><option value="down"><?= t('Interface/länk nere','Interface/link down') ?></option><option value="auth"><?= t('Misslyckade inloggningar','Failed logins') ?></option><option value="cfg"><?= t('Konfigurationsändring på switch/router (trap eller syslog)','Configuration change on a switch/router (trap or syslog)') ?></option><option value="login"><?= t('Lyckad inloggning (t.ex. manager på HP-switch)','Successful login (e.g. manager on an HP switch)') ?></option><option value="wfail"><?= t('Windows: misslyckade inloggningar (4625)','Windows: failed logons (4625)') ?></option><option value="wadmin"><?= t('Windows: medlem tillagd i säkerhetsgrupp (4728/4732/4756)','Windows: member added to a security group (4728/4732/4756)') ?></option><option value="wuser"><?= t('Windows: användarkonto skapat (4720)','Windows: user account created (4720)') ?></option><option value="wclear"><?= t('Windows: granskningsloggen rensad (1102)','Windows: audit log cleared (1102)') ?></option><option value="wrdp"><?= t('Windows: RDP-inloggning (1149 / 4624 typ 10 / session logon)','Windows: RDP logon (1149 / 4624 type 10 / session logon)') ?></option><option value="wsvc"><?= t('Windows: tjänst stoppad (7036)','Windows: service stopped (7036)') ?></option></select></label>
<label class="f"><?= t('Inom (minuter)','Within (minutes)') ?><input name="lg_win" type="number" min="1" max="1440" value="<?= (int)$lc['win'] ?>" style="width:110px"></label>
<div class="f"><?= t('Åtgärd (ingen vald = alla)','Action (none selected = all)') ?><div class="chk"><?php $fav=array_filter(array_map('trim',explode(',',$lc['fa']))); foreach(['block'=>'Block / drop','reject'=>'Reject','pass'=>'Pass / allow'] as $k=>$n) echo '<label><input type="checkbox" name="lg_fa[]" value="'.$k.'"'.(in_array($k,$fav,true)?' checked':'').'> '.h($n).'</label>'; ?></div></div>
<label class="f"><?= t('Inkommande interface (t.ex. WAN-porten, tomt = alla)','Incoming interface (e.g. the WAN port, empty = all)') ?><input name="lg_fi" list="lg_fi_l" value="<?= h($lc['fi']) ?>" style="width:200px" placeholder="igb0"></label>
<datalist id="lg_fi_l"><?php foreach(fw_seen_ifs() as $x) echo '<option value="'.h($x).'">'; ?></datalist>
<div style="flex:1 0 100%" class="mut"><b><?= t('Räkna per avsändare (valfritt)','Count per sender (optional)') ?></b> <small><?= t('Gräns ovan gäller då per IP-adress i stället för alla händelser tillsammans. Kräver tolkade brandväggsrader. "Text innehåller" används inte i det läget.','The threshold above then applies per IP address instead of all events together. Requires parsed firewall lines. "Text contains" is not used in this mode.') ?></small></div>
<label class="f"><?= t('Gruppera på','Group by') ?><select name="lg_grp" id="lg_grp"><option value=""><?= t('Ingen (alla händelser tillsammans)','None (all events together)') ?></option><option value="src"<?= $lc['grp']==='src'?' selected':'' ?>><?= t('Samma käll-IP','Same source IP') ?></option><option value="dst"<?= $lc['grp']==='dst'?' selected':'' ?>><?= t('Samma mål-IP','Same destination IP') ?></option></select></label>
<label class="f"><?= t('Räkna','Count') ?><select name="lg_cnt" id="lg_cnt"><option value="ev"><?= t('Antal händelser','Number of events') ?></option><option value="dport"<?= $lc['cnt']==='dport'?' selected':'' ?>><?= t('Olika målportar (portscan)','Distinct destination ports (port scan)') ?></option><option value="dst"<?= $lc['cnt']==='dst'?' selected':'' ?>><?= t('Olika mål-IP (nätverksscan)','Distinct destination IPs (network scan)') ?></option><option value="src"<?= $lc['cnt']==='src'?' selected':'' ?>><?= t('Olika käll-IP (distribuerad attack)','Distinct source IPs (distributed attack)') ?></option></select></label>
<label class="f"><?= t('Blockera på brandväggen', 'Block on the firewall') ?>
    <select name="lg_fwb" id="lg_fwb">
        <option value=""><?= t('Nej, bara larma', 'No, only alert') ?></option>
        <option value="confirm"<?= $lc['fwb'] === 'confirm' ? ' selected' : '' ?>><?= t('Ja, men fråga först', 'Yes, but ask first') ?></option>
        <option value="auto"<?= $lc['fwb'] === 'auto' ? ' selected' : '' ?>><?= t('Ja, automatiskt', 'Yes, automatically') ?></option>
    </select></label>
<label class="f"><?= t('Blockeringstid', 'Block for') ?>
    <select name="lg_fwbttl"><?php foreach (fwb_ttl_options() as $sec => $nm) echo '<option value="' . $sec . '"' . ((int)$lc['fwb_ttl'] === $sec ? ' selected' : '') . '>' . h($nm) . '</option>'; ?></select></label>
<div style="flex:1 0 100%" class="mut"><small><?= t('Gäller bara när du grupperar på samma käll-IP och larmet kommer från en OPNsense-, pfSense-, FortiGate- eller UniFi-enhet med API och skrivrättigheter. Privata adresser, övervakade enheter och adresser i skyddslistan blockeras aldrig. Se fliken Blockeringar.', 'Only used when you group by the same source IP and the alert comes from an OPNsense, pfSense, FortiGate or UniFi device with an API that has write permission. Private addresses, monitored devices and addresses in the whitelist are never blocked. See the Blocks tab.') ?></small></div>
<details style="flex:1 0 100%"><summary class="mut"><b><?= t('Fler filter','More filters') ?></b> <small><?= t('Källa, allvarlighet, text, protokoll, IP och port. Flera värden med komma, "!" först = utom, * = jokertecken, IP kan vara 10.0.0.0/8, port 1024-2000.','Source, severity, text, protocol, IP and port. Several values separated by commas, leading "!" = except, * = wildcard, IP can be 10.0.0.0/8, port 1024-2000.') ?></small></summary><div class="row2" style="margin-top:8px"><label class="f"><?= t('Källa','Source') ?><select name="lg_src"><option value="any"<?= $lc['src']==='any'?' selected':'' ?>><?= t('Trap och syslog','Traps and syslog') ?></option><option value="trap"<?= $lc['src']==='trap'?' selected':'' ?>>SNMP trap</option><option value="syslog"<?= $lc['src']==='syslog'?' selected':'' ?>>Syslog</option></select></label>
<label class="f"><?= t('Minst så allvarlig som','At least as severe as') ?><select name="lg_sev"><?php foreach($SV as $k=>$n) echo '<option value="'.$k.'"'.($lc['sev']===$k?' selected':'').'>'.$k.' – '.h($n).'</option>'; ?></select></label>
<label class="f"><?= t('Text innehåller (valfri, eller /regex/)','Text contains (optional, or /regex/)') ?><input name="lg_pat" value="<?= h($lc['pat']) ?>" maxlength="200" style="width:260px" placeholder="<?= h(t('t.ex. linkDown eller /fail(ed|ure)/i','e.g. linkDown or /fail(ed|ure)/i')) ?>"></label>
<label class="f"><?= t('Protokoll','Protocol') ?><input name="lg_fp" value="<?= h($lc['fp']) ?>" style="width:110px" placeholder="tcp,udp"></label>
<label class="f"><?= t('Från IP','From IP') ?><input name="lg_fs" value="<?= h($lc['fs']) ?>" style="width:170px" placeholder="!10.0.0.0/8"></label>
<label class="f"><?= t('Till IP','To IP') ?><input name="lg_fd" value="<?= h($lc['fd']) ?>" style="width:170px"></label>
<label class="f"><?= t('Till port','To port') ?><input name="lg_fdp" value="<?= h($lc['fdp']) ?>" style="width:130px" placeholder="22,3389"></label>
</div></details>
<script nonce="<?= CSPN ?>">
(function () {
    var s = document.getElementById('lg_tpl');
    if (!s) return;
    var T = {
        blk: { src: 'syslog', fa: 'block', grp: 'src', cnt: 'ev', win: 5, thr: 50, pat: '', fdp: '' },
        scan: { src: 'syslog', fa: 'block', grp: 'src', cnt: 'dport', win: 5, thr: 20, pat: '', fdp: '' },
        brute: { src: 'syslog', fa: 'block', grp: 'src', cnt: 'ev', win: 10, thr: 20, pat: '', fdp: '22,3389' },
        down: { src: 'any', fa: '', grp: '', cnt: 'ev', win: 5, thr: 1, pat: '/linkDown|link.{0,12}down|interface.{0,30}down/i', fdp: '' },
        auth: {
            src: 'syslog',
            fa: '',
            grp: '',
            cnt: 'ev',
            win: 10,
            thr: 5,
            pat: '/(fail|invalid|incorrect|denied).{0,40}(login|password|auth|user)|authentication failure/i',
            fdp: ''
        },
        cfg: {
            src: 'any',
            fa: '',
            grp: '',
            cnt: 'ev',
            win: 5,
            thr: 1,
            pat: '/hpSwitchRunningConfigChange|hpSwitchStartupConfigChange|entConfigChange|ccmCLIRunningConfigChanged|CONFIG_I|configured from|config(uration)? (was )?(changed|saved|modified)|startup-config|running-config|write memory/i',
            fdp: ''
        },
        login: {
            src: 'any',
            fa: '',
            grp: '',
            cnt: 'ev',
            win: 5,
            thr: 1,
            pat: '/logged in|login (succeeded|successful)|accepted (password|publickey)|LOGIN_SUCCESS|session opened|mgr.{0,20}login/i',
            fdp: ''
        },
        wfail: {
            src: 'syslog',
            fa: '',
            grp: '',
            cnt: 'ev',
            win: 10,
            thr: 5,
            pat: '/\\b4625\\b|account failed to log on|logon failure/i',
            fdp: ''
        },
        wadmin: {
            src: 'syslog',
            fa: '',
            grp: '',
            cnt: 'ev',
            win: 5,
            thr: 1,
            pat: '/\\b(4728|4732|4756)\\b|member was added to a security-enabled/i',
            fdp: ''
        },
        wuser: { src: 'syslog', fa: '', grp: '', cnt: 'ev', win: 5, thr: 1, pat: '/\\b4720\\b|user account was created/i', fdp: '' },
        wclear: {
            src: 'syslog',
            fa: '',
            grp: '',
            cnt: 'ev',
            win: 5,
            thr: 1,
            pat: '/\\b1102\\b|audit log was cleared|log file was cleared/i',
            fdp: ''
        },
        wrdp: {
            src: 'syslog',
            fa: '',
            grp: '',
            cnt: 'ev',
            win: 5,
            thr: 1,
            pat: '/\\b1149\\b|Remote Desktop Services: Session (logon|reconnection)|Logon Type:?\\s*10|LogonType=10/i',
            fdp: ''
        },
        wsvc: {
            src: 'syslog',
            fa: '',
            grp: '',
            cnt: 'ev',
            win: 5,
            thr: 1,
            pat: '/\\b7036\\b.{0,80}stopped|entered the stopped state/i',
            fdp: ''
        }
    };
    s.onchange = function () {
        var x = T[s.value];
        if (!x) return;
        var f = s.form,
            set = function (n, v) {
                var e = f.elements[n];
                if (e) e.value = v;
            };
        set('lg_src', x.src);
        [].forEach.call(f.querySelectorAll('input[name="lg_fa[]"]'), function (cb) {
            cb.checked = x.fa.split(',').indexOf(cb.value) >= 0;
        });
        set('lg_grp', x.grp);
        set('lg_cnt', x.cnt);
        set('lg_win', x.win);
        set('threshold', x.thr);
        set('lg_pat', x.pat);
        set('lg_fdp', x.fdp);
        if (f.elements.lg_fs) f.elements.lg_fs.value = '';
        if (f.elements.lg_sev) f.elements.lg_sev.value = '7';
        s.value = '';
    };
})();
</script>
<p class="mut" style="flex:1 0 100%;margin:0"><?= t('Larmar när minst så många händelser (se Gräns ovan) som matchar kommit in för enheten inom tidsfönstret. Larmet återställs när inga matchande händelser finns kvar i fönstret. Händelser från okända avsändare (ingen enhet kopplad) kan inte larma.','Alerts when at least that many events (see Threshold above) matching the filter have arrived for the device within the time window. The alert clears when no matching events remain in the window. Events from unknown senders (no device linked) cannot alert.') ?></p></div>
<div class="row2"><b>3.</b>
<label class="f" id="minl"><?= t('Larmet ska ha pågått i (min) innan notis','Problem must last (min) before notifying') ?><input name="minutes" type="number" min="0" value="<?= h($ed['minutes']??5) ?>" style="width:130px"></label>
<label class="f"><?= t('Upprepa notis var (min, 0 = bara en gång)','Repeat every (min, 0 = once)') ?><input name="repeat_min" type="number" min="0" value="<?= h($ed['repeat_min']??0) ?>" style="width:130px"></label>
<div class="f"><?= t('Skicka via','Send via') ?><div class="chk"><?php
$NC=notify_cfg();
$any=false;
foreach(['email'=>['notify_email',t('E-post','Email'),1],'tg'=>['notify_tg','Telegram',0],'wh'=>['notify_wh','Webhook',0],'sms'=>['notify_sms','SMS',0],'signal'=>['notify_signal','Signal',0],'ntfy'=>['notify_ntfy','ntfy',0],'push'=>['notify_push','Web Push',0],'hd'=>['notify_hd','Helpdesk',0]] as $nk=>[$col,$lab,$def]){
    $on=(bool)($ed[$col]??$def);
    if(!$NC[$nk]) continue;
    $any=true;
    echo '<label><input type="checkbox" name="n_'.$nk.'" value="1"'.($on?' checked':'').'> '.h($lab).'</label>';
}
if(!$any) echo '<span class="mut">'.t('Inga notifieringskanaler är konfigurerade – ställ in dem under Konfiguration > Notifieringar.','No notification channels are configured – set them up under Configuration > Notifications.').'</span>';
?></div></div></div>
<?php
$s247=(int)($ed['s_247']??1);
$sdays=(string)($ed['s_days']??'12345');
if($s247) $sdays=(string)($ed['s_days']??'12345');
$sfrom=substr((string)($ed['s_from']??'08:00:00'),0,5);
$sto=substr((string)($ed['s_to']??'17:00:00'),0,5);
if($s247&&!$ed){
    $sdays='12345';
    $sfrom='08:00';
    $sto='17:00';
} elseif($s247){
    $sdays=($sdays==='1234567'?'12345':$sdays);
    if($sfrom==='00:00'&&$sto==='23:59'){
        $sfrom='08:00';
        $sto='17:00';
    }
}
$dn=[1=>t('Mån','Mon'),2=>t('Tis','Tue'),3=>t('Ons','Wed'),4=>t('Tors','Thu'),5=>t('Fre','Fri'),6=>t('Lör','Sat'),7=>t('Sön','Sun')];
?>
<div class="row2"><b>4.</b> <span class="mut"><?= t('När ska larmet gälla?','When should the alert be active?') ?></span></div>
<div class="sched"><label class="chk"><input type="checkbox" name="s_247" id="s247" value="1"<?= $s247?' checked':'' ?>> <b>24/7</b> <small class="mut"><?= t('– larma dygnet runt, alla dagar','– alert around the clock, every day') ?></small></label>
<div class="schg" id="schg"><div class="days"><?php foreach($dn as $k=>$n) echo '<label class="chk"><input type="checkbox" name="days[]" value="'.$k.'"'.(strpos($sdays,(string)$k)!==false?' checked':'').'> '.h($n).'</label>'; ?><button type="button" class="btn sm" id="wkd"><?= t('Mån–Fre','Mon–Fri') ?></button></div>
<div class="tms"><label class="f"><?= t('Från','From') ?><input type="time" name="s_from" value="<?= h($sfrom) ?>"></label><label class="f"><?= t('Till','To') ?><input type="time" name="s_to" value="<?= h($sto) ?>"></label><small class="mut"><?= t('Är "Till" tidigare än "Från" gäller intervallet över midnatt.','If "To" is earlier than "From" the window runs past midnight.') ?></small></div></div></div>
<?php
tpl_seed();
$TPL=[];
try{
    $TPL=db()->query('SELECT id,name FROM alert_templates ORDER BY name')->fetchAll();
}catch(Throwable $e){}
if($TPL):
?><label class="f" style="max-width:280px;margin:14px 0 6px"><?= t('Larmmall (utseende på notisen)','Alert template (how the notification looks)') ?><select name="tpl" style="width:100%"><option value="0"><?= t('Standard (inbyggd text)','Default (built-in text)') ?></option><?php foreach($TPL as $tp) echo '<option value="'.(int)$tp['id'].'"'.((int)($ed['template_id']??0)===(int)$tp['id']?' selected':'').'>'.h($tp['name']).'</option>'; ?></select></label><?php endif; ?>
<?php if($RG): ?><label class="f" style="max-width:280px;margin:14px 0 16px"><?= t('Grupp','Group') ?><select name="rgroup" style="width:100%"><option value="0"><?= t('Ingen grupp','No group') ?></option><?php foreach($RG as $gi=>$gn) echo '<option value="'.$gi.'"'.((int)($ed['group_id']??0)===$gi?' selected':'').'>'.h($gn).'</option>'; ?></select></label><?php endif; ?>
<button class="btn"><?= $ed?t('Spara ändringar','Save changes'):t('Skapa larmregel','Create alert rule') ?></button> <a class="btn danger" href="alerts.php" id="cancelr"><?= t('Avbryt','Cancel') ?></a></form></div>
<script nonce="<?= CSPN ?>">
(function () {
    var sel = document.getElementById('rtype'),
        TL = {
            cpu: '%',
            mem: '%',
            swap: '%',
            hw_temp: '°C',
            hw_fan: 'RPM',
            disk: '%',
            net_util: '%',
            net_err: '/min',
            net_drop: '/min',
            net_crc: '/min',
            hv_cpu: '%',
            hv_mem: '%',
            hv_storage: '%',
            hv_vm_cpu: '%',
            hv_vm_mem: '%',
            nw_temp: '°C',
            st_temp: '°C',
            bmc_temp: '°C',
            smart_temp: '°C',
            check_ms: 'ms',
            ha_unavail: 'st',
            log_event: '×'
        },
        sv = LANG === 'en';
    function show() {
        var t = sel.value;
        var isha = t.indexOf('ha_') === 0;
        document.querySelectorAll('#p_srv label.pl').forEach(function (l) {
            var hide = isha && !l.dataset.ha;
            l.style.display = hide ? 'none' : '';
            if (hide) {
                var c = l.querySelector('input');
                if (c) c.checked = false;
            }
        });
        document.querySelectorAll('#rpanel [data-for]').forEach(function (x) {
            var on = x.getAttribute('data-for').split(' ').indexOf(t) >= 0;
            x.style.display = on ? '' : 'none';
            [].forEach.call(x.querySelectorAll('input,select'), function (i) {
                i.disabled = !on;
            });
        });
        document.querySelectorAll('.pickbox').forEach(function (b) {
            if (b._u && b.style.display !== 'none') b._u();
        });
        var ml = document.getElementById('minl'),
            lgo = t === 'log_event';
        if (ml) {
            ml.style.display = lgo ? 'none' : '';
            [].forEach.call(ml.querySelectorAll('input'), function (i) {
                i.disabled = lgo;
            });
        }
        var thi = document.querySelector('input[name=threshold]');
        if (lgo && thi && thi.value === '85') thi.value = '1';
        document.getElementById('thl').textContent = (sv ? 'Threshold' : 'Gräns') + ' (' + (TL[t] || '') + ')';
    }
    document.querySelectorAll('.ift').forEach(function (b) {
        b.onclick = function () {
            var g = b.parentNode.nextElementSibling,
                o = g.style.display === 'none';
            g.style.display = o ? '' : 'none';
            b.textContent = (o ? '▾ ' : '▸ ') + b.textContent.slice(2);
        };
    });
    document.querySelectorAll('.ifh input[type=checkbox]').forEach(function (c) {
        c.onchange = function () {
            var b = c.closest('.ifh').querySelector('.ift'),
                g = c.closest('.ifh').nextElementSibling;
            if (c.checked && g.style.display === 'none') b.click();
        };
    });
    // A device box ("all services / VMs / interfaces, including new ones") ticks and unticks all of its items.
    // Unticking one item unticks the device box; when the form is sent, the items of a ticked device box are left out
    // (the device box already covers them, including new ones).
    function kids(h) {
        var out = [],
            w = h.closest('.ifh');
        if (w) {
            var g = w.nextElementSibling;
            return g ? [].slice.call(g.querySelectorAll('label.pl.in input')) : out;
        }
        for (var n = h.nextElementSibling; n && n.classList.contains('in'); n = n.nextElementSibling) {
            var i = n.querySelector('input');
            if (i) out.push(i);
        }
        return out;
    }
    var heads = [].slice.call(document.querySelectorAll('label.pl.hd input[type=checkbox]'));
    heads.forEach(function (hc) {
        var h = hc.closest('label'),
            ks = kids(h);
        if (hc.checked) ks.forEach(function (k) { k.checked = true; });
        hc.addEventListener('change', function () {
            ks.forEach(function (k) { k.checked = hc.checked; });
        });
        ks.forEach(function (k) {
            k.addEventListener('change', function () {
                if (!k.checked) hc.checked = false;
            });
        });
    });
    var rf = heads.length ? heads[0].closest('form') : null;
    if (rf) rf.addEventListener('submit', function () {
        heads.forEach(function (hc) {
            if (hc.checked && !hc.disabled) kids(hc.closest('label')).forEach(function (k) { k.disabled = true; });
        });
    });
    document.querySelectorAll('.pickbox').forEach(function (b) {
        var r = b.querySelectorAll('input[type=radio]'),
            l = b.querySelector('.pick'),
            g = b.querySelector('.pickg');
        function u() {
            l.style.display = r[1].checked ? '' : 'none';
            [].forEach.call(l.querySelectorAll('input'), function (i) {
                i.disabled = !r[1].checked;
            });
            if (g) {
                g.style.display = r[2].checked ? '' : 'none';
                [].forEach.call(g.querySelectorAll('input'), function (i) {
                    i.disabled = !r[2].checked;
                });
            }
        }
        [].forEach.call(r, function (x) {
            x.onchange = u;
        });
        b._u = u;
    });
    if (<?= setting('use24h','1')==='0'?'false':'true' ?>)
        document.querySelectorAll('.tms input[type=time]').forEach(function (ti) {
            var hid = document.createElement('input');
            hid.type = 'hidden';
            hid.name = ti.name;
            ti.removeAttribute('name');
            var v = (ti.value || '00:00').split(':'),
                hs = document.createElement('select'),
                ms = document.createElement('select');
            for (var i = 0; i < 24; i++) hs.add(new Option(('0' + i).slice(-2), ('0' + i).slice(-2)));
            for (var j = 0; j < 60; j++) ms.add(new Option(('0' + j).slice(-2), ('0' + j).slice(-2)));
            hs.value = v[0];
            ms.value = v[1];
            function up() {
                hid.value = hs.value + ':' + ms.value;
            }
            up();
            hs.onchange = ms.onchange = up;
            ti.style.display = 'none';
            ti.parentNode.insertBefore(hid, ti);
            ti.parentNode.insertBefore(hs, ti);
            ti.parentNode.insertBefore(ms, ti);
            hs.style.cssText = ms.style.cssText = 'width:auto;display:inline-block';
        });
    var c247 = document.getElementById('s247'),
        sg = document.getElementById('schg');
    function sch() {
        var on = c247.checked;
        sg.classList.toggle('off', on);
        [].forEach.call(sg.querySelectorAll('input,button,select'), function (i) {
            i.disabled = on;
        });
    }
    c247.onchange = sch;
    sch();
    document.getElementById('wkd').onclick = function () {
        sg.querySelectorAll('input[name="days[]"]').forEach(function (i) {
            i.checked = +i.value <= 5;
        });
    };
    sel.onchange = show;
    show();
    document.getElementById('addbtn').onclick = function () {
        var p = document.getElementById('rpanel');
        p.style.display = p.style.display === 'none' ? 'block' : 'none';
    };
    document.getElementById('cancelr').onclick = function (e) {
        if (!location.search) {
            e.preventDefault();
            document.getElementById('rpanel').style.display = 'none';
        }
    };
})();
</script>
<?php endif; ?>
<table class="card"<?= tc_attr('alert_rules') ?>><tr><th data-k="rule"><?= t('Regel','Rule') ?></th><th data-k="thr"><?= t('Tröskelvärde','Threshold') ?></th><th data-k="to"><?= t('Gäller','Applies to') ?></th><th data-k="after"><?= t('Efter (min)','After (min)') ?></th><th data-k="rep"><?= t('Upprepa','Repeat') ?></th><th data-k="sch"><?= t('Schema','Schedule') ?></th><th data-k="ch"><?= t('Kanaler','Channels') ?></th><th data-k="now"><?= t('Larmar nu','Firing now') ?></th><?= tc_th('tp',t('Larmmall','Alert template')) ?><?= tc_th('em',t('E-postmottagare','Email recipients')) ?><?= tc_th('st','Status') ?><?= tc_th('ls',t('Senast skickat larm','Last alert sent')) ?><th></th></tr>
<?php
$TN=[];
try{
    foreach(db()->query('SELECT id,name FROM alert_templates')->fetchAll() as $tx) $TN[(int)$tx['id']]=$tx['name'];
}catch(Throwable $e){}
$AC=trim((string)setting('alarm_contacts',''));
$RRows=db()->query('SELECT r.*,(SELECT COUNT(*) FROM alert_state a WHERE a.rule_id=r.id AND a.firing=1) n,(SELECT MAX(last_sent) FROM alert_state a WHERE a.rule_id=r.id) ls FROM alert_rules r ORDER BY r.id')->fetchAll();
$BG=[];
foreach($RRows as $r){
    $gk=(int)($r['group_id']??0);
    $BG[isset($RG[$gk])?$gk:0][]=$r;
}
$order=$RG?array_keys($RG):[];
if($RG) $order[]=0;
else $order=[0];
$adm=is_admin();
foreach($order as $gk): if($RG){
    $gn=$gk?$RG[$gk]:t('Ej grupperade','Ungrouped');
    $cn=count($BG[$gk]??[]);
?>
<tr class="grph" data-gid="<?= $gk ?>"><td colspan="99"><span class="gtg" title="<?= h(t('Visa/dölj','Show/hide')) ?>">▾</span> <b><?= h($gn) ?></b> <span class="mut">(<span class="gcn"><?= $cn ?></span>)</span><?php if($adm&&$gk): ?> <span class="gact"><a href="#" data-ga="up" title="<?= h(t('Flytta upp','Move up')) ?>">▲</a> <a href="#" data-ga="down" title="<?= h(t('Flytta ned','Move down')) ?>">▼</a> <a href="#" data-ga="ren"><?= t('Byt namn','Rename') ?></a> <a href="#" data-ga="del"><?= t('Ta bort grupp','Delete group') ?></a></span><?php endif; ?></td></tr>
<?php
}
foreach($BG[$gk]??[] as $r): [$ts,$tt]=tsum($r,$ST,$CK,$IFN);
$th=rtrim(rtrim(number_format((float)$r['threshold'],2,'.',''),'0'),'.');
?>
<tr class="<?= $r['enabled']?'':'dim' ?>" data-rid="<?= (int)$r['id'] ?>" data-gid="<?= $gk ?>"><td><?php if($adm&&$RG): ?><span class="argh" title="<?= h(t('Dra till en annan grupp','Drag to another group')) ?>">⠿</span><?php endif; ?><?php
$gl=preg_replace('/\s+(över|above)(\s*\(.*\))?$/u','',$M[$r['metric']]??$r['metric']);
if(trim((string)($r['name']??''))!==''):
?><b><?= h($r['name']) ?></b> <small class="mut"><?= h($gl) ?></small><?php else: ?><b><?= h($gl) ?></b><?php endif; ?><?= $r['enabled']?'':' <small>('.t('pausad','paused').')</small>' ?></td><td><?= isset($unit[$r['metric']])?h($th.' '.$unit[$r['metric']]):($r['metric']==='ha_unavail'?h($th):'–') ?></td><td title="<?= h($tt) ?>"><?= h($ts) ?><?= $tt?'<br><small class="mut">'.h(strlen($tt)>70?substr($tt,0,70).'…':$tt).'</small>':'' ?></td><td><?= $r['minutes'] ?></td><td><?= $r['repeat_min']?$r['repeat_min'].' min':t('en gång','once') ?></td>
<td class="det"><?= h(sched_txt($r)) ?></td><td><?= h(implode(' + ',array_filter([$r['notify_email']?t('E-post','Email'):'',$r['notify_tg']?'Telegram':'',($r['notify_wh']??0)?'Webhook':'',($r['notify_sms']??0)?'SMS':'',($r['notify_signal']??0)?'Signal':'',($r['notify_ntfy']??0)?'ntfy':'',($r['notify_push']??0)?'Web Push':'',($r['notify_hd']??0)?'Helpdesk':'']))) ?></td><td class="<?= $r['n']?'badt':'okt' ?>"><?= $r['n']?$r['n']:'–' ?></td><?= tc_td($TN[(int)($r['template_id']??0)]??t('Standard (inbyggd)','Default (built-in)')),tc_td(trim((string)($r['emails']??''))!==''?trim((string)$r['emails']):($r['notify_email']?$AC:'')),tc_td($r['enabled']?t('Aktiv','Active'):t('Pausad','Paused')),tc_td($r['ls']??null) ?>
<td class="inline"><?php if(is_admin()): ?><a class="btn sm" href="alerts.php?edit=<?= $r['id'] ?>"><?= t('Ändra','Edit') ?></a><?= rbtn('toggle',$r['id'],$r['enabled']?t('Pausa','Pause'):t('Återuppta','Resume'),$r['enabled']?'warn':'go') ?><?= rbtn('del',$r['id'],t('Ta bort','Delete'),'danger') ?><?php endif; ?></td></tr>
<?php
endforeach;
endforeach;
?></table>
<form id="gform" method="post" hidden><?= csrf_field() ?><input name="a"><input name="gid"><input name="name"></form>
<script nonce="<?= CSPN ?>">
(function () {
    var tb = document.querySelector('table[data-tc="alert_rules"]');
    if (!tb) return;
    var EN = typeof LANG !== 'undefined' && LANG === 'en',
        f = document.getElementById('gform'),
        TOK = <?= json_encode(csrf()) ?>;
    function post(a, gid, name) {
        f.elements.a.value = a;
        f.elements.gid.value = gid || 0;
        f.elements.name.value = name || '';
        f.submit();
    }
    var nb = document.getElementById('newgrp'),
        bar = document.getElementById('ngbar');
    if (nb && bar) {
        nb.onclick = function () {
            var o = bar.style.display === 'none';
            bar.style.display = o ? 'flex' : 'none';
            if (o) bar.elements.name.focus();
        };
        document.getElementById('ngcancel').onclick = function () {
            bar.style.display = 'none';
        };
    }
    function rowsOf(h) {
        var o = [],
            r = h.nextElementSibling;
        while (r && !r.classList.contains('grph')) {
            o.push(r);
            r = r.nextElementSibling;
        }
        return o;
    }
    function hdr(r) {
        while (r && !r.classList.contains('grph')) r = r.previousElementSibling;
        return r;
    }
    function cnt() {
        [].forEach.call(tb.querySelectorAll('tr.grph'), function (h) {
            var c = h.querySelector('.gcn');
            if (c) c.textContent = rowsOf(h).length;
        });
    }
    [].forEach.call(tb.querySelectorAll('tr.grph'), function (h) {
        var gid = h.dataset.gid,
            k = 'vm_agc_' + gid;
        function apply(c) {
            h.querySelector('.gtg').textContent = c ? '▸' : '▾';
            rowsOf(h).forEach(function (r) {
                r.hidden = c;
            });
            h.dataset.c = c ? '1' : '';
        }
        var c = false;
        try {
            c = localStorage.getItem(k) === '1';
        } catch (e) {}
        apply(c);
        h.addEventListener('click', function (e) {
            var ga = e.target.closest('[data-ga]');
            if (ga) {
                e.preventDefault();
                e.stopPropagation();
                var a = ga.dataset.ga;
                if (a === 'up') post('grp_up', gid);
                else if (a === 'down') post('grp_down', gid);
                else if (a === 'ren') {
                    var b = h.querySelector('b'),
                        old = b.textContent,
                        box = document.createElement('span');
                    box.innerHTML =
                        '<input maxlength="80" style="width:200px"> <button type="button" class="btn sm go">' +
                        (EN ? 'Save' : 'Spara') +
                        '</button> <button type="button" class="btn sm">' +
                        (EN ? 'Cancel' : 'Avbryt') +
                        '</button>';
                    var inp = box.querySelector('input');
                    inp.value = old;
                    b.style.display = 'none';
                    b.parentNode.insertBefore(box, b.nextSibling);
                    inp.focus();
                    inp.select();
                    function done() {
                        box.remove();
                        b.style.display = '';
                    }
                    function save() {
                        var n = inp.value.trim();
                        if (n && n !== old) post('grp_ren', gid, n);
                        else done();
                    }
                    box.querySelector('.go').onclick = function (ev) {
                        ev.stopPropagation();
                        save();
                    };
                    box.querySelectorAll('button')[1].onclick = function (ev) {
                        ev.stopPropagation();
                        done();
                    };
                    inp.onclick = function (ev) {
                        ev.stopPropagation();
                    };
                    inp.onkeydown = function (ev) {
                        ev.stopPropagation();
                        if (ev.key === 'Enter') {
                            ev.preventDefault();
                            save();
                        } else if (ev.key === 'Escape') done();
                    };
                } else if (a === 'del') {
                    var act = ga.parentNode,
                        orig = act.innerHTML,
                        q = document.createElement('span');
                    q.innerHTML =
                        (EN
                            ? 'Delete this group? The rules are kept and move to "Ungrouped". '
                            : 'Ta bort gruppen? Reglerna behålls och flyttas till "Ej grupperade". ') +
                        '<button type="button" class="btn sm danger">' +
                        (EN ? 'Delete' : 'Ta bort') +
                        '</button> <button type="button" class="btn sm">' +
                        (EN ? 'Cancel' : 'Avbryt') +
                        '</button>';
                    act.innerHTML = '';
                    act.appendChild(q);
                    q.querySelector('.danger').onclick = function (ev) {
                        ev.stopPropagation();
                        post('grp_del', gid);
                    };
                    q.querySelectorAll('button')[1].onclick = function (ev) {
                        ev.stopPropagation();
                        act.innerHTML = orig;
                    };
                }
                return;
            }
            var cl = h.dataset.c !== '1';
            apply(cl);
            try {
                localStorage.setItem(k, cl ? '1' : '0');
            } catch (e) {}
        });
    });
    var drag = null;
    function clear() {
        [].forEach.call(tb.querySelectorAll('.over'), function (x) {
            x.classList.remove('over');
        });
    }
    tb.addEventListener('mousedown', function (e) {
        var g = e.target.closest('.argh');
        if (g) g.closest('tr').draggable = true;
    });
    document.addEventListener('mouseup', function () {
        if (!drag)
            [].forEach.call(tb.querySelectorAll('tr[draggable=true]'), function (r) {
                r.draggable = false;
            });
    });
    tb.addEventListener('dragstart', function (e) {
        var r = e.target.closest && e.target.closest('tr[data-rid]');
        if (!r || !r.draggable) return;
        drag = r;
        r.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        try {
            e.dataTransfer.setData('text/plain', r.dataset.rid);
        } catch (x) {}
    });
    tb.addEventListener('dragend', function () {
        if (drag) {
            drag.classList.remove('dragging');
            drag.draggable = false;
        }
        drag = null;
        clear();
    });
    tb.addEventListener('dragover', function (e) {
        if (!drag) return;
        var r = e.target.closest('tr');
        if (!r || r === tb.rows[0]) return;
        e.preventDefault();
        clear();
        var h = hdr(r);
        if (h) h.classList.add('over');
    });
    tb.addEventListener('drop', function (e) {
        if (!drag) return;
        var r = e.target.closest('tr'),
            h = r && hdr(r);
        if (!h) return;
        e.preventDefault();
        clear();
        var gid = h.dataset.gid;
        if (drag.dataset.gid === gid) return;
        var rows = rowsOf(h),
            last = rows.length ? rows[rows.length - 1] : h;
        last.parentNode.insertBefore(drag, last.nextSibling);
        drag.dataset.gid = gid;
        drag.hidden = h.dataset.c === '1';
        cnt();
        var fd = new FormData();
        fd.append('a', 'grp_move');
        fd.append('rid', drag.dataset.rid);
        fd.append('gid', gid);
        fd.append('t', TOK);
        fetch('alerts.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) {
                return r.json();
            })
            .then(function (j) {
                if (!j.ok) location.reload();
            })
            .catch(function () {
                location.reload();
            });
    });
})();
</script>
<?php bottom();
