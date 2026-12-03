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
if($_SERVER['REQUEST_METHOD']==='POST'){
    $pdo=db();
    if(($_POST['a']??'')==='add'&&trim($_POST['host'])!==''){
        // A network, storage or BMC device added here by mistake is identified over SNMP and added on its own page instead.
        $sv0=$_POST['snmp']??'';
        if($sv0===''&&trim($_POST['community']??'')!=='') $sv0='2';
        if($sv0==='2'||$sv0==='3') $par0=$sv0==='3'?snmp_param_build('3',$_POST,''):snmp_param_build('2',['s_comm'=>$_POST['community']??''],'');
        else {
            $par0='default';
            $GLOBALS['snmp_fast']=1;
        }
        $g0=nw_autodetect(trim($_POST['host']),$par0);
        $pg0=$g0?dev_page_of((string)$g0['kind']):'';
        if($pg0==='nw'&&($g0['type']??'')==='generic'&&($g0['kind']??'')==='switch') $pg0='';
        if($pg0!==''&&$pg0!=='srv'){
            $i0=dev_page_info($pg0);
            dev_add_as($pg0,$g0,trim($_POST['host']),trim($_POST['name']),$par0,iv_post('ping_iv'));
            $_SESSION['flash']=t('Enheten ser ut att vara ','The device looks like ').$i0[0].' ('.$g0['descr'].t('), så den lades till under ','), so it was added under ').$i0[0].'.';
            header('Location: '.$i0[1]);
            exit;
        }
        unset($GLOBALS['snmp_fast']);
        $pdo->prepare('INSERT INTO servers(name,host) VALUES(?,?)')->execute([trim($_POST['name'])?:trim($_POST['host']),trim($_POST['host'])]);
        $id=$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO server_checks(server_id,source,kind,target,label,interval_sec) VALUES(?,'tcp','ping','','Ping',?)")->execute([$id,iv_post('ping_iv')]);
        $sv=$_POST['snmp']??'';
        if($sv===''&&trim($_POST['community']??'')!=='') $sv='2';
        if($sv==='2'||$sv==='3') $pdo->prepare("INSERT INTO server_checks(server_id,source,kind,target,param,label,interval_sec) VALUES(?,'snmp','all','',?,'SNMP',?)")->execute([$id,$sv==='3'?snmp_param_build('3',$_POST,''):snmp_param_build('2',['s_comm'=>$_POST['community']??'','s_port'=>$_POST['s_port']??''],''),iv_post('nw_iv')]);
        applog('info','config','Server added: '.trim($_POST['name']?:$_POST['host']).' ('.trim($_POST['host']).')');
        header('Location: servers.php?added=1');
        exit;
    }
    if(($_POST['a']??'')==='edit'){
        $h=trim($_POST['host']??'');
        if($h!==''){
            $pdo->prepare('UPDATE servers SET name=?,host=?,comment=? WHERE id=? AND is_services=0')->execute([trim($_POST['name']??'')?:$h,$h,trim($_POST['comment']??''),(int)$_POST['id']]);
            if(isset($_POST['zbx_mode'])){
                try{
                    $zh=trim((string)($_POST['zbx_host']??''));
                    $pdo->prepare('UPDATE servers SET zbx_active=?,zbx_host=? WHERE id=? AND is_services=0')->execute([$_POST['zbx_mode']==='active'?1:0,$zh===''?null:mb_substr($zh,0,120),(int)$_POST['id']]);
                    zbxa_map(true);
                }catch(Throwable $e){
                    $_SESSION['flash']=t('Kör SQL-migreringen (sql/3.17.sql) först.','Run the SQL migration (sql/3.17.sql) first.');
                }
            }
        }
        header('Location: servers.php');
        exit;
    }
    if(($_POST['a']??'')==='toggle_dash'){
        $pdo->prepare('UPDATE servers SET dash_hidden=1-dash_hidden WHERE id=? AND is_services=0 AND hv_type IS NULL AND nw_type IS NULL')->execute([(int)$_POST['id']]);
        header('Location: servers.php');
        exit;
    }
    if(($_POST['a']??'')==='toggle_enabled'){
        $sid=(int)$_POST['id'];
        $pdo->prepare('UPDATE servers SET enabled=1-enabled WHERE id=? AND is_services=0')->execute([$sid]);
        $pdo->prepare('UPDATE server_checks SET last_check=NULL WHERE server_id=? AND (SELECT enabled FROM servers WHERE id=?)=1')->execute([$sid,$sid]);
        header('Location: servers.php');
        exit;
    }
    if(($_POST['a']??'')==='del'){
        $did=(int)$_POST['id'];
        $q=$pdo->prepare('SELECT id FROM server_checks WHERE server_id=?');
        $q->execute([$did]);
        purge_targets([$did],array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN)));
        applog('warning','config','Server deleted, id '.$did);
        $pdo->prepare('DELETE FROM servers WHERE id=?')->execute([$did]);
        header('Location: servers.php');
        exit;
    }
}
$ed=null;
if(isset($_GET['edit'])&&is_admin()){
    $q=db()->prepare('SELECT * FROM servers WHERE id=? AND is_services=0');
    $q->execute([(int)$_GET['edit']]);
    $ed=$q->fetch()?:null;
}
top(t('Servrar','Servers'));
flash();
?>
<h2><?= t('Servrar','Servers') ?></h2>
<?php if(isset($_GET['added'])) echo '<p class="okt">'.t('Server tillagd med ping-kontroll (och SNMP-check om du angav community). Klicka på servern för att lägga till fler tjänster och kontroller.','Server added with a ping check (and an SNMP check if you entered a community). Click the server to add more services and checks.').'</p>'; ?>
<?php if($ed): ?><form method="post" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="edit"><input type="hidden" name="id" value="<?= $ed['id'] ?>">
<label class="f"><?= t('Namn','Name') ?><input name="name" value="<?= h($ed['name']) ?>"></label><label class="f"><?= t('IP-adress','IP address') ?><input name="host" value="<?= h($ed['host']) ?>" required></label>
<label class="f" style="min-width:320px"><?= t('Kommentar','Comment') ?><textarea name="comment" rows="2" cols="40"><?= h($ed['comment']??'') ?></textarea></label>
<?php if(array_key_exists('zbx_active',$ed)): ?><label class="f"><?= t('Zabbix-agentens läge','Zabbix agent mode') ?><select name="zbx_mode"><option value="passive"<?= empty($ed['zbx_active'])?' selected':'' ?>>Passive (VM Monitor → agent :10050)</option><option value="active"<?= !empty($ed['zbx_active'])?' selected':'' ?>>Active (agent → VM Monitor :<?= (int)setting('zbx_active_port',10051) ?>)</option></select></label><label class="f"><?= t('Agentens värdnamn (Hostname=)','Agent hostname (Hostname=)') ?><input name="zbx_host" value="<?= h($ed['zbx_host']??'') ?>" placeholder="<?= h($ed['name']) ?>"></label><?php endif; ?>
<button class="btn"><?= t('Spara ändringar','Save changes') ?></button><a class="btn danger" href="servers.php"><?= t('Avbryt','Cancel') ?></a></form><?php endif; ?>
<?php if(is_admin()): ?><form method="post" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="add">
<input name="name" placeholder="<?= t('Namn','Name') ?>"><input name="host" placeholder="<?= t('IP-adress','IP address') ?>" required>
<?= ping_iv_input(0) ?><select name="snmp" class="sver"><option value=""><?= t('Ingen SNMP','No SNMP') ?></option><option value="2">SNMP v2c</option><option value="3">SNMP v3</option></select><input class="s23" name="s_port" type="number" min="1" max="65535" style="width:110px" placeholder="<?= 'Port' ?>"><?= nw_iv_input([]) ?><input class="s2f" name="community" placeholder="Community" title="<?= h(t('Tomt = standardcommunity från Inställningar.','Empty = the default community from Settings.')) ?>"><?= snmp_v3_fields(snmp_param_parse('')) ?><button class="btn"><?= t('Lägg till server','Add server') ?></button></form><?php endif; ?>
<?php
$IFS=tc_ifs_by_server();
$UP=tc_ping_up();
?><table class="card"<?= tc_attr('servers') ?>><tr><th data-k="name" class="tx"><?= t('Namn','Name') ?></th><th data-k="ip">IP</th><th data-k="os">OS</th><th data-k="ping">Ping</th><th data-k="cpu">CPU</th><th data-k="mem"><?= t('Minne','Memory') ?></th><th data-k="svc" class="ctr"><?= t('Tjänster','Services') ?></th><?= tc_th('upt',t('Uptime','Uptime')) ?><?= tc_th('kern',t('Kernel / build','Kernel / build')) ?><?= tc_th('topif',t('Mest trafikerade interface','Top interface')) ?><?= tc_th('ifs',t('Interface upp','Interfaces up')) ?><?= tc_th('disk',t('Fullaste disk','Fullest disk')) ?><?= tc_th('chk',t('Kontroller med fel','Failing checks')) ?><?= tc_th('host','Hostname',false) ?><?= tc_th('ips',t('IP-adresser','IP addresses')) ?><?= tc_th('cmt',t('Kommentar','Comment')) ?><?= tc_upths() ?><?= tc_th('grp',t('Grupper','Groups')) ?><?= dg_ths() ?><th></th></tr>
<?php
$MM=[];
foreach(db()->query('SELECT c.* FROM server_checks c JOIN servers s ON s.id=c.server_id WHERE s.is_services=0 AND s.hv_type IS NULL AND s.nw_type IS NULL AND c.enabled=1 ORDER BY c.id') as $c) $MM[$c['server_id']][]=$c;
?>
<?php foreach(db()->query("SELECT s.*,(SELECT last_status FROM server_checks c WHERE c.server_id=s.id AND c.source='tcp' AND c.kind='ping' LIMIT 1) ping FROM servers s WHERE s.is_services=0 AND s.hv_type IS NULL AND s.nw_type IS NULL ORDER BY s.name") as $s): ?>
<tr class="<?= ($s['enabled']??1)?'':'dim' ?>" data-href="server.php?id=<?= $s['id'] ?>"><td><b class="rn"><?= h($s['name']) ?></b><?= ($s['enabled']??1)?'':' <small>('.t('inaktiverad','disabled').')</small>' ?><?= !empty($s['dash_hidden'])?' <small>('.t('dold på dash','hidden on dash').')</small>':'' ?><?= trim((string)($s['comment']??''))!==''?'<br><small class="mut">'.h(strlen($s['comment'])>90?substr($s['comment'],0,90).'…':$s['comment']).'</small>':'' ?></td><td><?= h($s['host']) ?></td><td><?= h($s['os_info']?:'–') ?></td><td class="<?= $s['ping']==='up'?'okt':($s['ping']?'badt':'') ?>"><?= $s['ping']?:t('väntar','pending') ?></td><?php
$mt=($s['ping']==='down'||!($s['enabled']??1))?['cpu'=>null,'mem'=>null]:srv_metrics($MM[$s['id']]??[]);
echo bar_cell($mt['cpu'],'cpu'),bar_cell($mt['mem'],'mem');
?><td class="ctr"><?= count($MM[$s['id']]??[]) ?></td><?php
$inf=json_decode((string)($s['info']??''),true)?:[];
$ifr=$IFS[$s['id']]??[];
$kv=trim((string)($inf['kernel']??''));
if($kv===''&&preg_match('/Build\s+(\d+)/i',(string)($inf['descr']??''),$bm)) $kv='Build '.$bm[1];
echo tc_td(!empty($inf['uptime'])?tc_upt($inf['uptime']):null,(int)($inf['uptime']??0)),tc_td($kv),tc_topif($ifr),tc_td($ifr?count(array_filter($ifr,fn($x)=>(int)$x['oper']===1)).' / '.count($ifr):null);
echo disk_bar_cell($mt['disks']??[]);
$cl=$MM[$s['id']]??[];
$cb=count(array_filter($cl,fn($x)=>$x['last_status']==='down'));
echo $cl?'<td class="'.($cb?'badt':'okt').'" data-sort="'.$cb.'">'.$cb.' / '.count($cl).'</td>':'<td class="mut">–</td>';
$ipl=array_values(array_filter((array)($inf['ips']??[]),fn($x)=>trim((string)$x)!==''&&trim((string)$x)!==trim((string)$s['host'])));
echo tc_td(($inf['hostname']??'')!==''?$inf['hostname']:$s['name']),tc_td($ipl?implode(', ',$ipl):null),tc_td($s['comment']??null);
?>
<?= tc_upcs($UP,$s['id']) ?><?= dg_td($s['id']) ?><?= dg_tds($s['id']) ?><td class="inline"><?php if(is_admin()): ?><a class="btn sm" href="servers.php?edit=<?= $s['id'] ?>"><?= t('Ändra','Edit') ?></a><form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="toggle_enabled"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button class="btn sm <?= ($s['enabled']??1)?'warn':'go' ?>"><?= ($s['enabled']??1)?t('Inaktivera','Disable'):t('Aktivera','Enable') ?></button></form><form method="post" onsubmit="return confirm('<?= t('Ta bort servern och all dess data?','Delete the server and all its data?') ?>')"><?= csrf_field() ?><input type="hidden" name="a" value="del"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button class="btn danger sm"><?= t('Ta bort','Delete') ?></button></form><?php endif; ?></td></tr>
<?php endforeach; ?></table>
<?php bottom();
