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
$TY=st_types();
$RO=st_roles();
function nconn0($old){
    $c=['snmp'=>snmp_param_build($_POST['s_ver']??'2',$_POST,$old['snmp']??'')];
    if(($_POST['type']??'')==='truenas'){
        $t=$old['tn']??[];
        $k=trim($_POST['tn_key']??'');
        if($k!==''&&$k!=='********') $t['key']=secret_enc($k);
        $pt=(int)preg_replace('/\D/','',$_POST['tn_port']??'');
        $t['port']=$pt?:($t['port']??443);
        $t['verify']=!empty($_POST['tn_verify'])?1:0;
        if(!empty($t['key'])) $c['tn']=$t;
    }
    return $c;
}
function nconn($old){
    return nw_conn_iv(nconn0($old));
}
function nrole(){
    $r=$_POST['role']??'';
    return isset(st_roles()[$r])?$r:'nas';
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    $hid=(int)($_POST['id']??$_POST['cid']??0);
    $pdo=db();
    if(in_array($a,['add','edit'],true)&&($_POST['s_ver']??'')==='tn'){
        $_POST['s_ver']='none';
        $_POST['type']='truenas';
        $_POST['role']='nas';
    }
    if(in_array($a,['add','edit'],true)&&($_POST['type']??'')==='auto') nw_resolve_post('st');
    if($a==='edit') nw_reidentify('st',$hid);
    if($a==='add'&&isset($TY[$_POST['type']??''])&&trim($_POST['host']??'')!==''){
        $h=trim($_POST['host']);
        $pdo->prepare('INSERT INTO servers(name,host,nw_type,nw_role,nw_conn) VALUES(?,?,?,?,?)')->execute([trim($_POST['name']??'')?:$h,$h,$_POST['type'],nrole(),json_encode(nconn([]))]);
        $nid=$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO server_checks(server_id,source,kind,target,label,interval_sec) VALUES(?,'tcp','ping','','Ping',?)")->execute([$nid,iv_post('ping_iv')]);
        applog('info','config','Storage device added: '.$h);
        $_SESSION['flash']=t('Enhet tillagd – första SNMP-avläsningen sker inom en minut (klicka på Testa nu för att se felmeddelanden direkt).','Device added – the first SNMP reading happens within a minute (click Test now to see any error right away).');
    }
    if($a==='edit'&&isset($TY[$_POST['type']??''])&&trim($_POST['host']??'')!==''){
        if(array_key_exists('ping_iv',$_POST)) $pdo->prepare("UPDATE server_checks SET interval_sec=? WHERE server_id=? AND source='tcp' AND kind='ping'")->execute([iv_post('ping_iv'),$hid]);
        $q2=$pdo->prepare('SELECT nw_conn FROM servers WHERE id=?');
        $q2->execute([$hid]);
        $old=json_decode((string)$q2->fetchColumn(),true)?:[];
        $h=trim($_POST['host']);
        $pdo->prepare('UPDATE servers SET name=?,host=?,comment=?,nw_type=?,nw_role=?,nw_conn=?,nw_poll=NULL WHERE id=? AND nw_type IS NOT NULL')->execute([trim($_POST['name']??'')?:$h,$h,trim($_POST['comment']??''),$_POST['type'],nrole(),json_encode(nconn($old)),$hid]);
    }
    if($a==='test'){
        $q=$pdo->prepare('SELECT * FROM servers WHERE id=? AND nw_type IS NOT NULL');
        $q->execute([$hid]);
        if($s=$q->fetch()){
            $r=poll_network($s,true);
            $_SESSION['flash']=$r['ok']?('✔ '.$s['name'].': CPU '.($r['data']['cpu']!==null?$r['data']['cpu'].'%':'–').', '.t('minne','memory').' '.($r['data']['mem']!==null?$r['data']['mem'].'%':'–').', '.count($r['ifs']).' interface'):('✖ '.$s['name'].': '.$r['error']);
        }
    }
    if($a==='toggle'){
        $pdo->prepare('UPDATE servers SET enabled=1-enabled,nw_poll=NULL WHERE id=? AND nw_type IS NOT NULL')->execute([$hid]);
        $pdo->prepare('UPDATE server_checks SET last_check=NULL WHERE server_id=?')->execute([$hid]);
    }
    if($a==='toggle_dash') $pdo->prepare('UPDATE servers SET dash_hidden=1-dash_hidden WHERE id=? AND nw_type IS NOT NULL')->execute([$hid]);
    if($a==='del'){
        applog('warning','config','Storage device deleted, id '.$hid);
        $q=$pdo->prepare('SELECT id FROM server_checks WHERE server_id=?');
        $q->execute([$hid]);
        purge_targets([$hid],array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN)));
        $pdo->prepare('DELETE FROM servers WHERE id=? AND nw_type IS NOT NULL')->execute([$hid]);
    }
    header('Location: '.((($_POST['back']??'')==='detail'&&$a!=='del')?'netdev.php?id='.$hid:'storage.php'));
    exit;
}
$ed=null;
$ec=[];
if(isset($_GET['edit'])&&is_admin()){
    $q=db()->prepare('SELECT * FROM servers WHERE id=? AND nw_type IS NOT NULL');
    $q->execute([(int)$_GET['edit']]);
    $ed=$q->fetch()?:null;
    $ec=$ed?(json_decode((string)$ed['nw_conn'],true)?:[]):[];
}
$sp=snmp_param_parse($ec['snmp']??'');
top(t('Lagring','Storage'));
flash();
?>
<h2><?= t('Lagring','Storage') ?> <small><?= t('NAS och SAN','NAS and SAN') ?></small></h2>
<?php if(is_admin()): ?><form method="post" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="<?= $ed?'edit':'add' ?>"><?php if($ed) echo '<input type="hidden" name="id" value="'.$ed['id'].'">'; ?>
<?php if($ed): ?><input type="hidden" name="type" value="<?= h($ed['nw_type']) ?>"><input type="hidden" name="role" value="<?= h($ed['nw_role']??'nas') ?>"><?php else: ?><input type="hidden" name="type" value="auto"><input type="hidden" name="role" value="auto"><?php endif; ?>
<input name="name" value="<?= h($ed['name']??'') ?>" placeholder="<?= t('Namn','Name') ?>"><input name="host" value="<?= h($ed['host']??'') ?>" placeholder="<?= 'IP/Hostname' ?>" required>
<?= ping_iv_input($ed?ping_iv_of($ed['id']):0) ?><select name="s_ver" class="sver"><?php $tnSel=$sp['ver']==='none'&&!empty($ec['tn']); ?><option value="none"<?= $sp['ver']==='none'&&!$tnSel?' selected':'' ?>><?= t('Ingen SNMP','No SNMP') ?></option><option value="2"<?= $sp['ver']==='2'?' selected':'' ?>>SNMP v2c</option><option value="3"<?= $sp['ver']==='3'?' selected':'' ?>>SNMP v3</option><option value="tn"<?= $tnSel?' selected':'' ?>><?= t('TrueNAS API (ingen SNMP)','TrueNAS API (no SNMP)') ?></option></select><input class="s23" name="s_port" type="number" min="1" max="65535" style="width:110px" value="<?= h($sp["port"]??"") ?>" placeholder="<?= 'Port' ?>"><?= nw_iv_input($ec) ?><input class="s2f" name="s_comm" value="<?= h($sp['comm']) ?>" placeholder="<?= 'Community' ?>"><?= snmp_v3_fields($sp) ?>
<span id="tnf" style="display:<?= ($tnSel||($ed&&$ed['nw_type']==='truenas'))?'inline-flex':'none' ?>;gap:6px;align-items:center;flex-wrap:wrap"><input type="password" name="tn_key" size="22" autocomplete="new-password" value="<?= !empty($ec['tn']['key'])?'********':'' ?>" placeholder="<?= t('TrueNAS API-nyckel (valfri)','TrueNAS API key (optional)') ?>" title="<?= h(t('Skapa under användarikonen → API Keys i TrueNAS. Ger pool-/diskstatus, SMART och larm även på CORE. Port 443.','Create under the user icon → API Keys in TrueNAS. Gives pool/disk status, SMART and alerts, also on CORE. Port 443.')) ?>"><input name="tn_port" size="4" style="width:70px" value="<?= h($ec['tn']['port']??'') ?>" placeholder="443"><label class="f" style="flex-direction:row;gap:4px;align-items:center"><input type="checkbox" name="tn_verify" value="1"<?= !empty($ec['tn']['verify'])?' checked':'' ?>> <?= t('Verifiera cert','Verify cert') ?></label></span>
<script nonce="<?= CSPN ?>">
(function () {
    var s = document.getElementById('ntype'),
        f = document.getElementById('tnf'),
        v = document.querySelector('select[name=s_ver]');
    function up() {
        f.style.display = (s && s.value === 'truenas') || (v && v.value === 'tn') ? 'inline-flex' : 'none';
    }
    if (f) {
        if (s) s.addEventListener('change', up);
        if (v) v.addEventListener('change', up);
    }
})();
</script>
<?php if($ed): ?><label class="f" style="min-width:260px"><?= t('Kommentar','Comment') ?><textarea name="comment" rows="1" cols="30"><?= h($ed['comment']??'') ?></textarea></label><?php endif; ?>
<button class="btn"><?= $ed?t('Spara ändringar','Save changes'):t('Lägg till enhet','Add device') ?></button><?php if($ed) echo '<a class="btn danger" href="storage.php">'.t('Avbryt','Cancel').'</a>'; ?></form><?php if(!$ed) echo nw_remember_js('st'); ?>
<?php endif; ?>
<?php
$IFS=tc_ifs_by_server();
$UP=tc_ping_up();
?><table class="card"<?= tc_attr('storage') ?>><tr><th data-k="name" class="tx"><?= t('Namn','Name') ?></th><th data-k="type"><?= t('Typ','Type') ?></th><th data-k="model"><?= t('Modell','Model') ?></th><th data-k="addr"><?= t('Adress','Address') ?></th><th data-k="ping">Ping</th><th data-k="snmp">SNMP</th><th data-k="cap"><?= t('Kapacitet','Capacity') ?></th><th data-k="health"><?= t('Hälsa','Health') ?></th><th data-k="smart">SMART</th><th data-k="last"><?= t('Senaste kontroll','Last check') ?></th><?= tc_th('topif',t('Mest trafikerade interface','Top interface')) ?><?= tc_th('upt','Uptime') ?><?= tc_th('cpu','CPU') ?><?= tc_th('mem',t('Minne','Memory')) ?><?= tc_th('disk',t('Fullaste disk','Fullest disk')) ?><?= tc_th('temp',t('Temperatur','Temperature')) ?><?= tc_th('vols',t('Volymer','Volumes')) ?><?= tc_th('hdd',t('Diskar','Drives')) ?><?= tc_th('host','Hostname',false) ?><?= tc_th('ser',t('Serienummer','Serial number')) ?><?= tc_th('loc',t('Plats','Location')) ?><?= tc_th('cmt',t('Kommentar','Comment')) ?><?= tc_upths() ?><?= tc_th('grp',t('Grupper','Groups')) ?><?= dg_ths() ?><th></th></tr>
<?php
foreach(db()->query("SELECT s.*,TIMESTAMPDIFF(SECOND,nw_poll,NOW()) AS age,(SELECT last_status FROM server_checks c WHERE c.server_id=s.id AND c.kind='ping' LIMIT 1) ping,(SELECT COUNT(*) FROM net_if n WHERE n.server_id=s.id) nif,(SELECT COUNT(*) FROM net_if n WHERE n.server_id=s.id AND n.oper=1) nup FROM servers s WHERE s.nw_type IS NOT NULL AND s.nw_role IN ('nas','san') ORDER BY s.name") as $s): $d=json_decode((string)$s['nw_data'],true)?:[];
$en=(int)$s['enabled']===1;
?>
<tr class="<?= $en?'':'dim' ?>" data-href="netdev.php?id=<?= $s['id'] ?>"><td><b class="rn"><?= h($s['name']) ?></b><?= $en?'':' <small>('.t('inaktiverad','disabled').')</small>' ?><?= !empty($s['dash_hidden'])?' <small>('.t('dold på dash','hidden on dash').')</small>':'' ?><?= trim((string)$s['comment'])!==''?'<br><small class="mut">'.h($s['comment']).'</small>':'' ?></td><td><?= h(explode(' (',$TY[$s['nw_type']]??$s['nw_type'])[0]) ?></td><td class="det"><?= h(st_model($d['model']??'')?:'–') ?></td><td><?= h($s['host']) ?></td>
<td class="<?= $s['ping']==='up'?'okt':($s['ping']?'badt':'') ?>"><?= $s['ping']?:t('väntar','pending') ?></td><td class="det <?= $s['nw_status']==='up'?'okt':($s['nw_status']?'badt':'') ?>"><?= (json_decode((string)$s['nw_conn'],true)['snmp']??'')==='none'?'<span class="mut">'.t('av','off').'</span>':'' ?><?= $s['nw_status']?h($s['nw_status']).($s['nw_error']?' – '.h($s['nw_error']):''):t('väntar','pending') ?></td><td><?php
$tt=0;
$uu=0;
foreach($d['disks']??[] as $x){
    $tt+=$x['t'];
    $uu+=$x['t']-$x['f'];
}
echo $tt>0?gb($uu).' / '.gb($tt).' ('.round($uu/$tt*100).'%)':'–';
?></td><td><?php
$hl=$d['health']??[];
$hb=count(array_filter($hl,fn($x)=>$x['st']!=='ok'));
echo $hl?'<span class="'.($hb?'badt':'okt').'">'.($hb?$hb.' '.t('avviker','not OK'):count($hl).' OK').'</span>':'–';
?></td><td><?php
$sm=$d['smart']??[];
$bd=count(array_filter($sm,fn($x)=>in_array($x['st'],['warn','fail'],true)));
echo $sm?'<span class="'.($bd?'badt':'okt').'">'.($bd?$bd.' '.t('varnar/felar','warn/fail'):count($sm).' OK').'</span>':'–';
?></td><td><?= $s['age']===null?'–':($s['age']<60?$s['age'].' s':floor($s['age']/60).' min') ?></td>
<?php echo tc_topif($IFS[$s['id']]??[]),tc_td(!empty($d['uptime'])?tc_upt($d['uptime']):null,(int)($d['uptime']??0)),bar_cell($d['cpu']??null,'cpu'),bar_cell($d['mem']??null,'mem'),disk_bar_cell(array_filter($d['disks']??[],fn($x)=>!in_array('v:'.$x['n'],nw_hid($s),true))),tc_td(isset($d['temp'])?round($d['temp']).' °C':null,$d['temp']??null),tc_td(!empty($d['disks'])?(string)count($d['disks']):null),tc_td(!empty($d['smart'])?(string)count($d['smart']):null),tc_td(($d['hostname']??'')!==''?$d['hostname']:$s['name']),tc_td($d['serial']??null),tc_td($d['location']??null),tc_td($s['comment']??null); ?>
<?= tc_upcs($UP,$s['id']) ?><?= dg_td($s['id']) ?><?= dg_tds($s['id']) ?><td class="inline"><?php if(is_admin()): ?><a class="btn sm" href="storage.php?edit=<?= $s['id'] ?>"><?= t('Ändra','Edit') ?></a><?= fbtn('toggle',$s['id'],$en?t('Inaktivera','Disable'):t('Aktivera','Enable'),$en?'warn':'go') ?><?= fbtn('del',$s['id'],t('Ta bort','Delete'),'danger',t('Ta bort enheten och all dess data?','Delete the device and all its data?')) ?><?php endif; ?></td></tr>
<?php endforeach; ?></table>
<?php bottom();
