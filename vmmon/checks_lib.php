<?php
// Include-only file: not meant to be requested directly.
if(!defined('VMMON_VERSION')){
    http_response_code(404);
    exit;
}
// Shared "Services and checks" panel for the server, host and network pages
function parse_check($cat){
    $src=$_POST['source']??'';
    $kind=$t=$p='';
    if($src==='zabbix'){
        $kind=$_POST['z_kind']??'';
        $t=trim($_POST['z_target']??'');
        $p=$kind==='docker_containers'?($GLOBALS['old_param']??''):trim($_POST['z_param']??'');
    }
    elseif($src==='snmp'){
        $kind='all';
        $p=snmp_param_build($_POST['s_ver']??'2',$_POST,$GLOBALS['old_param']??'');
        $t='';
    }
    elseif($src==='tcp'){
        $kind=$_POST['t_kind']??'';
        $p=preg_replace('/\D/','',$_POST['t_port']??'');
    }
    elseif($src==='url'){
        $kind=$_POST['u_kind']??'';
        $t=trim($_POST['u_target']??'');
        $p=trim($_POST['u_param']??'');
    }
    elseif($src==='docker'){
        $kind='containers';
        $t=trim($_POST['d_target']??'');
        $p=$GLOBALS['old_param']??'';
    }
    elseif($src==='ha'){
        $kind='api';
        $t=trim($_POST['h_target']??'');
        $tk=trim($_POST['h_token']??'');
        $ot=($tk!==''&&$tk!=='********')?secret_enc($tk):ha_conn($GLOBALS['old_param']??'')['tok'];
        if($ot==='') return null;
        $p=ha_pack($ot,(array)($_POST['ha_o']??[]));
    }
    elseif($src==='pbs'){
        $kind='all';
        $t='';
        $p=preg_replace('/\D/','',$_POST['p_param']??'');
    }
    $e=$cat[$src][$kind]??null;
    if(!$e||($e[3]&&$t==='')||($kind==='contains'&&$p==='')||($kind==='custom'&&$p==='')) return null;
    $iv=iv_post();
    $mu=1;
    $mm=0;
    if($src==='tcp'||$src==='url'){
        $mu=isset($_POST['mon_up'])?1:0;
        $mm=isset($_POST['mon_ms'])?1:0;
        if(!$mu&&!$mm) $mu=1;
    }
    return [$src,$kind,$t,$p,trim($_POST['label']??'')?:($src==='snmp'?'SNMP':($e[3]&&$t!==''?$t:$e[0])),$iv,$mu,$mm,($ic=trim($_POST['icon']??''))!==''&&icon_spec_ok($ic)?$ic:''];
}
function checks_post($id){
    $a=$_POST['a']??'';
    if(!in_array($a,['add_check','edit_check','test_check','toggle_disk','toggle_enabled','toggle_hide','del_check','del_tn','test_tn','toggle_tn','dk_hide','test_fw','toggle_fw','del_fw','test_nscp','toggle_nscp','del_nscp'],true)) return false;
    $cat=catalog(true);
    $cid=(int)($_POST['cid']??0);
    $self=basename($_SERVER['SCRIPT_NAME']);
    $id=(int)$id;
    $bad=t('Kunde inte spara – fyll i alla obligatoriska fält.','Could not save – fill in all required fields.');
    if($a==='dk_hide'){
        $q=db()->prepare('SELECT param FROM server_checks WHERE id=? AND server_id=?');
        $q->execute([$cid,$id]);
        $pr=$q->fetchColumn();
        if($pr!==false){
            $n=trim((string)($_POST['n']??''));
            $l=array_values(array_filter(array_map('trim',explode(',',(string)$pr))));
            $k=array_search($n,$l,true);
            if($k===false&&$n!=='') $l[]=$n;
            elseif($k!==false) unset($l[$k]);
            db()->prepare('UPDATE server_checks SET param=?,last_check=NULL WHERE id=? AND server_id=?')->execute([implode(',',$l),$cid,$id]);
        }
        header('Location: '.$self."?id=$id");
        exit;
    }
    if ($a === 'add_check' && ($_POST['source'] ?? '') === 'fwapi') {
        $q = db()->prepare('SELECT nw_type FROM servers WHERE id=?');
        $q->execute([$id]);
        $saved = fw_save_conn($id, (string)$q->fetchColumn());
        $_SESSION['flash'] = $saved
        ? t('API sparat – hämtas vid nästa avläsning.', 'API saved – fetched on the next poll.')
        : t('Fyll i alla API-uppgifter.', 'Fill in all the API credentials.');
        header('Location: ' . $self . "?id=$id");
        exit;
    }
    if ($a === 'test_fw') {
        $q = db()->prepare('SELECT * FROM servers WHERE id=?');
        $q->execute([$id]);
        $sv = $q->fetch();
        $cn = json_decode((string)($sv['nw_conn'] ?? ''), true) ?: [];
        if ($sv && fw_on($cn)) {
            $label = fw_def($sv['nw_type'])['label'] ?? 'API';
            $r = fw_probe($sv['nw_type'], $sv['host'], $cn);
            if ($r['ok']) {
                $_SESSION['flash'] = '✔ ' . $label . ': ' . trim($r['info']['version'] . ' ' . $r['info']['hostname']) . ' (' . count($r['health']) . ' ' . t('statusrader', 'status rows') . ')';
                try {
                    poll_network($sv,true);
                } catch (Throwable $e) {
                }
            } else {
                $_SESSION['flash'] = '✖ ' . $label . ': ' . $r['error'];
            }
        }
        header('Location: ' . $self . "?id=$id");
        exit;
    }
    if ($a === 'toggle_fw') {
        fw_toggle_conn($id);
        header('Location: ' . $self . "?id=$id");
        exit;
    }
    if ($a === 'del_fw') {
        fw_del_conn($id);
        $_SESSION['flash'] = t('API borttaget.', 'API removed.');
        header('Location: ' . $self . "?id=$id");
        exit;
    }
    if ($a === 'add_check' && ($_POST['source'] ?? '') === 'nscp') {
        $_SESSION['flash'] = nscp_save_conn($id)
            ? t('NSClient++ sparad. Lägg till vanliga Zabbix-agent-kontroller (CPU, minne, diskar, tjänster) så läses de via NSClient++.', 'NSClient++ saved. Add the usual Zabbix agent checks (CPU, memory, disks, services) and they are read through NSClient++.')
            : t('Fyll i NSClient++-lösenord.', 'Enter the NSClient++ password.');
        header('Location: ' . $self . "?id=$id");
        exit;
    }
    if ($a === 'test_nscp') {
        $q = db()->prepare('SELECT host FROM servers WHERE id=?');
        $q->execute([$id]);
        $host = (string)$q->fetchColumn();
        [$ok, $msg] = nscp_probe($id, $host);
        $_SESSION['flash'] = ($ok ? '✔ NSClient++: ' : '✖ NSClient++: ') . $msg;
        header('Location: ' . $self . "?id=$id");
        exit;
    }
    if ($a === 'toggle_nscp') {
        nscp_toggle_conn($id);
        header('Location: ' . $self . "?id=$id");
        exit;
    }
    if ($a === 'del_nscp') {
        nscp_del_conn($id);
        $_SESSION['flash'] = t('NSClient++ borttaget.', 'NSClient++ removed.');
        header('Location: ' . $self . "?id=$id");
        exit;
    }
    if($a==='add_check'&&($_POST['source']??'')==='tnapi'){
        $_SESSION['flash']=tn_save_conn($id)?t('TrueNAS API sparad – hämtas vid nästa avläsning.','TrueNAS API saved – fetched on the next poll.'):t('Fyll i API-nyckel.','Enter an API key.');
        header('Location: '.$self."?id=$id");
        exit;
    }
    if($a==='test_tn'){
        $q=db()->prepare('SELECT * FROM servers WHERE id=?');
        $q->execute([$id]);
        $sv=$q->fetch();
        $cn=json_decode((string)($sv['nw_conn']??''),true)?:[];
        if($sv&&tn_on($cn)){
            $r=tn_probe($sv['host'],$cn);
            if($r['ok']){
                $bad2=count(array_filter($r['health'],fn($x)=>$x['st']!=='ok'));
                $_SESSION['flash']='✔ TrueNAS API: '.count($r['pools']).' '.t('pooler','pools').', '.count($r['smart']).' '.t('diskar','disks').' ('.t('SMART-värden för','SMART values for').' '.(int)$r['attr'].'), '.($bad2?', '.$bad2.' '.t('avvikande','not OK'):', OK');
                try{
                    poll_network($sv,true);
                }catch(Throwable $e){}
            } else $_SESSION['flash']='✖ TrueNAS API: '.$r['error'];
        }
        header('Location: '.$self."?id=$id");
        exit;
    }
    if($a==='toggle_tn'){
        $q=db()->prepare('SELECT nw_conn FROM servers WHERE id=?');
        $q->execute([$id]);
        $cn=json_decode((string)$q->fetchColumn(),true)?:[];
        if(!empty($cn['tn'])){
            if(empty($cn['tn']['off'])) $cn['tn']['off']=1;
            else unset($cn['tn']['off']);
            db()->prepare('UPDATE servers SET nw_conn=?,nw_poll=NULL WHERE id=?')->execute([json_encode($cn),$id]);
        }
        header('Location: '.$self."?id=$id");
        exit;
    }
    if($a==='del_tn'){
        tn_del_conn($id);
        $_SESSION['flash']=t('TrueNAS API borttagen.','TrueNAS API removed.');
        header('Location: '.$self."?id=$id");
        exit;
    }
    if($a==='add_check'){
        if($x=parse_check($cat)){
            if($x[0]==='pbs') pbs_save_conn($id);
            db()->prepare('INSERT INTO server_checks(server_id,source,kind,target,param,label,interval_sec,mon_up,mon_ms,icon) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute(array_merge([$id],$x));
        } else $_SESSION['flash']=$bad;
    }
    if($a==='edit_check'){
        $oq=db()->prepare('SELECT param FROM server_checks WHERE id=? AND server_id=?');
        $oq->execute([$cid,$id]);
        $GLOBALS['old_param']=(string)$oq->fetchColumn();
        if($x=parse_check($cat)){
            $o=db()->prepare('SELECT source,target FROM server_checks WHERE id=? AND server_id=?');
            $o->execute([$cid,$id]);
            $o=$o->fetch();
            if($x[0]==='pbs') pbs_save_conn($id);
            if(in_array($x[0],['snmp','pbs'],true)) $x[2]=($o&&$o['source']===$x[0])?$o['target']:'';
            db()->prepare('UPDATE server_checks SET source=?,kind=?,target=?,param=?,label=?,interval_sec=?,mon_up=?,mon_ms=?,icon=?,last_status=NULL,last_detail=NULL,last_value=NULL,last_data=NULL,last_check=NULL WHERE id=? AND server_id=?')->execute(array_merge($x,[$cid,$id]));
            $_SESSION['flash']=t('Ändringarna sparades.','Changes saved.');
        } else {
            $_SESSION['flash']=$bad;
            header('Location: '.$self."?id=$id&edit=$cid");
            exit;
        }
    }
    if($a==='test_check'||$a==='toggle_disk'){
        $q=db()->prepare('SELECT c.*,s.host FROM server_checks c JOIN servers s ON s.id=c.server_id WHERE c.id=? AND c.server_id=?');
        $q->execute([$cid,$id]);
        $c=$q->fetch();
        if($c&&$a==='test_check'){
            $r=exec_check($c);
            store_result($c,$r);
            $_SESSION['flash']=($r[0]?'✔ ':'✖ ').$c['label'].': '.$r[1];
        }
        if($c&&$a==='toggle_disk'){
            $l=array_values(array_filter(array_map('trim',explode(',',$c['target'])),'strlen'));
            $n=trim($_POST['name']);
            $k=array_search(strtolower($n),array_map('strtolower',$l),true);
            if($k===false){
                $l[]=$n;
                $_SESSION['flash']=strpos($n,'job:')===0?t('Jobbet är nu dolt på dashboard.','The job is now hidden on the dashboard.'):t("Disken $n är nu dold på dashboard.","Disk $n is now hidden on the dashboard.");
            } else {
                array_splice($l,$k,1);
                $_SESSION['flash']=strpos($n,'job:')===0?t('Jobbet visas på dashboard igen.','The job is shown on the dashboard again.'):t("Disken $n visas på dashboard igen.","Disk $n is shown on the dashboard again.");
            }
            db()->prepare('UPDATE server_checks SET target=? WHERE id=?')->execute([implode(',',$l),$cid]);
        }
    }
    if($a==='toggle_enabled') db()->prepare('UPDATE server_checks SET enabled=1-enabled,last_check=IF(enabled=1,NULL,last_check) WHERE id=? AND server_id=?')->execute([$cid,$id]);
    if($a==='toggle_hide') db()->prepare('UPDATE server_checks SET hidden=1-hidden WHERE id=? AND server_id=?')->execute([$cid,$id]);
    if($a==='del_check'){
        purge_targets([],[$cid]);
    }
    if($a==='del_check') db()->prepare('DELETE FROM server_checks WHERE id=? AND server_id=?')->execute([$cid,$id]);
    header('Location: '.$self."?id=$id");
    exit;
}
function checks_panel($srv){
    $id=(int)$srv['id'];
    $cat=catalog(true);
    $self=basename($_SERVER['SCRIPT_NAME']);
    $ed=null;
    if(isset($_GET['edit'])&&is_admin()){
        $q=db()->prepare('SELECT * FROM server_checks WHERE id=? AND server_id=?');
        $q->execute([(int)$_GET['edit'],$id]);
        $ed=$q->fetch()?:null;
    }
    $cs=db()->query("SELECT * FROM server_checks WHERE server_id=$id ORDER BY ".chk_ord())->fetchAll();
    $up=[];
    foreach(db()->query("SELECT check_id,SUM(IF(hr>=NOW()-INTERVAL 1 DAY,up,0)) u1,SUM(IF(hr>=NOW()-INTERVAL 1 DAY,total,0)) t1,SUM(IF(hr>=NOW()-INTERVAL 7 DAY,up,0)) u7,SUM(IF(hr>=NOW()-INTERVAL 7 DAY,total,0)) t7,SUM(IF(hr>=NOW()-INTERVAL 30 DAY,up,0)) u30,SUM(IF(hr>=NOW()-INTERVAL 30 DAY,total,0)) t30,SUM(up) ua,SUM(total) ta FROM check_hist WHERE check_id IN (SELECT id FROM server_checks WHERE server_id=$id) GROUP BY check_id") as $r) $up[$r['check_id']]=$r;
    $istn=($srv['nw_type']??'')==='truenas';
    $fwd=fw_def($srv['nw_type']??'');
    $fwc=(json_decode((string)($srv['nw_conn']??''),true)?:[])['fw']??[];
    $tnc=(json_decode((string)($srv['nw_conn']??''),true)?:[])['tn']??[];
    $nsc = nscp_conn($id);
    $sel=$ed['source']??((($_GET['edit_api'] ?? '') === 'nscp')?'nscp':(isset($_GET['edit_api'])&&$istn?'tnapi':(isset($_GET['edit_api'])&&$fwd?'fwapi':'zabbix')));
    $lab=$ed?h($ed['label']):'';
    $sp=snmp_param_parse($ed&&$ed['source']==='snmp'?$ed['param']:'');
    $pc=pbs_conn($id);
    $sinf=json_decode((string)($srv['info']??''),true)?:[];
    $ispbs=(($sinf['hv']['type']??'')==='pbs')||stripos((string)($srv['os_info']??''),'Proxmox Backup')!==false||(bool)array_filter($cs,fn($x)=>$x['source']==='pbs');
    $defs=['tcp'=>(int)setting('int_tcp',30),'url'=>(int)setting('int_url',60),'snmp'=>(int)setting('int_snmp',60),'zabbix'=>(int)setting('int_zabbix',60),'docker'=>(int)setting('int_zabbix',60),'ha'=>(int)setting('int_zabbix',60)];
?>
<h3><?= $ed?t('Ändra kontroll: ','Edit check: ').h($ed['label']):t('Tjänster och kontroller','Services and checks') ?></h3>
<?php if(is_admin()): ?><form method="post" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="<?= $ed?'edit_check':'add_check' ?>"><?php if($ed) echo '<input type="hidden" name="cid" value="'.$ed['id'].'">'; ?>
<select name="source" id="src"><?php foreach(['zabbix'=>'Zabbix-agent','snmp'=>'SNMP','tcp'=>'TCP','docker'=>'Docker API','ha'=>'Home Assistant']+($ispbs?['pbs'=>'PBS API']:[])+($istn?['tnapi'=>'TrueNAS API']:[])+($fwd?['fwapi'=>$fwd['label']]:[])+['nscp'=>'NSClient++ (REST)']+($ed&&$ed['source']==='url'?['url'=>'URL']:[]) as $k=>$n) echo '<option value="'.$k.'"'.($k===$sel?' selected':'').'>'.$n.'</option>'; ?></select>
<span class="fg" data-s="zabbix"><?= ksel('z_kind','z_target',$cat['zabbix'],$ed&&$sel==='zabbix'?$ed['kind']:'') ?><input name="z_target" id="z_target" size="34" value="<?= ev($ed,'zabbix','target') ?>"><input name="z_param" size="30" value="<?= ev($ed,'zabbix','param') ?>" placeholder="<?= h(t('Villkor för OK (valfritt): >0  <90  =active  ~text','Condition for OK (optional): >0  <90  =active  ~text')) ?>" title="<?= h(t('Utan villkor används standard för kontrollen. Exempel: <90 (OK om värdet är under 90), >=1, =active, ~running (innehåller), !=0','Without a condition the default for the check is used. Examples: <90 (OK if the value is below 90), >=1, =active, ~running (contains), !=0')) ?>"><input name="label" value="<?= $lab ?>" placeholder="<?= t('Visningsnamn (valfritt)','Display name (optional)') ?>"></span>
<span class="fg" data-s="snmp"><select name="s_ver" id="s_ver"><option value="2"<?= $sp['ver']==='2'?' selected':'' ?>>SNMP v2c</option><option value="3"<?= $sp['ver']==='3'?' selected':'' ?>>SNMP v3</option></select><input name="s_port" type="number" min="1" max="65535" style="width:110px" value="<?= h($sp["port"]??"") ?>" placeholder="<?= 'Port' ?>">
<span id="sv2"><input name="s_comm" value="<?= h($sp['comm']) ?>" placeholder="<?= t('Community (tomt = default)','Community (empty = default)') ?>"></span>
<span id="sv3"><input name="s3_user" size="18" value="<?= h($sp['u']) ?>" placeholder="<?= t('v3-användare (tomt = default)','v3 user (empty = default)') ?>"><select name="s3_lvl"><option value="">level: default</option><?php foreach(['noAuthNoPriv','authNoPriv','authPriv'] as $o) echo '<option'.($sp['lvl']===$o?' selected':'').'>'.$o.'</option>'; ?></select><select name="s3_ap"><option value="">auth: default</option><?php foreach(['MD5','SHA','SHA224','SHA256','SHA384','SHA512'] as $o) echo '<option'.($sp['ap']===$o?' selected':'').'>'.$o.'</option>'; ?></select><input name="s3_apw" type="password" size="14" autocomplete="new-password" placeholder="auth password"><select name="s3_pp"><option value="">priv: default</option><?php foreach(['DES','AES','AES192','AES256'] as $o) echo '<option'.($sp['pp']===$o?' selected':'').'>'.$o.'</option>'; ?></select><input name="s3_ppw" type="password" size="14" autocomplete="new-password" placeholder="<?= t("priv-lösenord (tomt = samma som auth, t.ex. UniFi)","priv password (empty = same as auth, e.g. UniFi)") ?>"></span>
<input name="label" value="<?= $lab ?>" placeholder="<?= t('Namn på SNMP-check (valfritt)','SNMP check name (optional)') ?>"></span>
<span class="fg" data-s="docker"><input name="d_target" size="22" value="<?= ev($ed,'docker','target') ?>" placeholder="<?= h(t('Port (2375) eller https:2376','Port (2375) or https:2376')) ?>" title="<?= h(t('Docker Engine API på serverns adress. Använd helst en skrivskyddad socket-proxy (tecnativa/docker-socket-proxy med CONTAINERS=1 och INFO=1). Exponera aldrig 2375 öppet. Alla containrar måste köra – dölj de som får vara stoppade med Dölj-knappen i containertabellen.','Docker Engine API on the server address. Preferably use a read-only socket proxy (tecnativa/docker-socket-proxy with CONTAINERS=1 and INFO=1). Never expose 2375 unprotected. All containers must run – hide the ones allowed to be stopped with the Hide button in the container table.')) ?>"><input name="label" value="<?= $lab ?>" placeholder="<?= t('Visningsnamn (valfritt)','Display name (optional)') ?>"></span>
<span class="fg" data-s="ha"><input name="h_target" size="18" value="<?= ev($ed,'ha','target') ?>" placeholder="<?= h(t('Port (8123) eller https:8123','Port (8123) or https:8123')) ?>" title="<?= h(t('Home Assistants adress är serverns IP. Ange porten, eller https:port om HTTPS används.','Home Assistant uses the server IP. Enter the port, or https:port if HTTPS is used.')) ?>"><input name="h_token" type="password" size="30" autocomplete="new-password" value="<?= $ed&&$ed['source']==='ha'?'********':'' ?>" onfocus="this.select()" placeholder="<?= h(t('Långlivad åtkomsttoken (Profil → Säkerhet)','Long-lived access token (Profile → Security)')) ?>"><input name="label" value="<?= $lab ?>" placeholder="<?= t('Visningsnamn (valfritt)','Display name (optional)') ?>"></span>
<span class="fg" data-s="ha"><span class="hao"><?php
$hc0=$ed&&$ed['source']==='ha'?ha_conn($ed['param'])['o']:['sum','upd','un','att'];
foreach(ha_opts() as $hk=>$hl) echo '<label class="chk"><input type="checkbox" name="ha_o[]" value="'.$hk.'"'.(in_array($hk,$hc0,true)?' checked':'').'> '.h($hl).'</label>';
?></span></span>
<span class="fg" data-s="pbs"><input name="p_param" size="22" value="<?= ev($ed,'pbs','param') ?>" placeholder="<?= h(t('Max ålder senaste backup, timmar (48)','Max age of latest backup, hours (48)')) ?>" title="<?= h(t('Kontrollen blir röd om en datastore saknar backup nyare än så här, eller om senaste körning av ett jobb misslyckades. Hämtar CPU, minne, datastores och jobb i ett anrop.','The check turns red if a datastore has no backup newer than this, or if the latest run of a job failed. Fetches CPU, memory, datastores and jobs in one call.')) ?>"><input name="pbs_token" size="26" value="<?= h($pc['token']??'') ?>" placeholder="<?= h(t('API-token: användare@pbs!tokennamn','API token: user@pbs!tokenname')) ?>" title="<?= h(t('Token behöver rollen Audit (Datastore.Audit och Sys.Audit). Gäller alla PBS-kontroller på servern.','The token needs the Audit role (Datastore.Audit and Sys.Audit). Applies to all PBS checks on this server.')) ?>"><input name="pbs_secret" type="password" size="16" autocomplete="new-password" placeholder="<?= h(!empty($pc['secret'])?t('Secret (sparad – tomt = behåll)','Secret (saved – empty = keep)'):'Secret') ?>"><input name="pbs_port" size="6" value="<?= h($pc['port']??'') ?>" placeholder="8007"><label class="chk"><input type="checkbox" name="pbs_verify" value="1"<?= !empty($pc['verify'])?' checked':'' ?>> <?= t('Verifiera certifikat','Verify certificate') ?></label><input name="label" value="<?= $lab ?>" placeholder="<?= t('Visningsnamn (valfritt)','Display name (optional)') ?>"></span>
<span class="fg" data-s="tnapi"><input type="password" name="tn_key" size="30" autocomplete="new-password" value="<?= !empty($tnc['key'])?'********':'' ?>" placeholder="<?= h(t('TrueNAS API-nyckel','TrueNAS API key')) ?>" title="<?= h(t('Skapa under användarikonen → API Keys i TrueNAS. Hämtar pool-/diskstatus, SMART och larm via REST API (CORE och SCALE).','Create under the user icon → API Keys in TrueNAS. Fetches pool/disk status, SMART and alerts via the REST API (CORE and SCALE).')) ?>"><input name="tn_port" size="5" style="width:80px" value="<?= h($tnc['port']??'') ?>" placeholder="443"><span class="chk-g"><label class="chk"><input type="checkbox" name="tn_verify" value="1"<?= !empty($tnc['verify'])?' checked':'' ?>> <?= t('Verifiera cert','Verify cert') ?></label></span></span>
<span class="fg" data-s="fwapi"><input type="password" name="fw_key" size="26" autocomplete="new-password" value="<?= !empty($fwc['key']) ? '********' : '' ?>" placeholder="<?= h($fwd['key_ph'] ?? '') ?>" title="<?= h($fwd['help'] ?? '') ?>"><?php if (!empty($fwd['secret_ph'])): ?><input type="password" name="fw_secret" size="26" autocomplete="new-password" value="<?= !empty($fwc['secret']) ? '********' : '' ?>" placeholder="<?= h($fwd['secret_ph']) ?>"><?php endif; ?><input name="fw_port" size="8" style="width:90px" value="<?= h(!empty($fwc['port']) ? ((($fwc['https'] ?? 1) ? 'https:' : 'http:') . $fwc['port']) : '') ?>" placeholder="<?= h(($fwd['https'] ?? 1) ? 'https:' . ($fwd['port'] ?? 443) : (string)($fwd['port'] ?? 80)) ?>"><?php if (in_array($srv['nw_type'] ?? '', fwb_types(), true)): ?><input name="fw_wan" size="8" style="width:100px" value="<?= h($fwc['wan'] ?? '') ?>" placeholder="<?= ($srv['nw_type'] ?? '') === 'fortigate' ? 'wan1' : 'wan' ?>" title="<?= h(t('Namnet på WAN-gränssnittet där blockregeln skapas när VM Monitor blockerar en IP-adress (tomt = standard).', 'Name of the WAN interface where the block rule is created when VM Monitor blocks an IP address (empty = default).')) ?>"><?php endif; ?><span class="chk-g"><label class="chk"><input type="checkbox" name="fw_verify" value="1"<?= !empty($fwc['verify']) ? ' checked' : '' ?>> <?= t('Verifiera cert', 'Verify cert') ?></label></span></span>
<span class="fg" data-s="nscp">
    <input name="nscp_user" size="12" value="<?= h($nsc['user'] ?? '') ?>" placeholder="<?= h(t('Användare (admin)', 'User (admin)')) ?>">
    <input type="password" name="nscp_pw" size="22" autocomplete="new-password" value="<?= !empty($nsc['pw']) ? '********' : '' ?>" placeholder="<?= h(t('NSClient++-lösenord', 'NSClient++ password')) ?>" title="<?= h(t('Lösenordet för WEBServer-modulen i nsclient.ini (REST API, port 8443).', 'The password of the WEBServer module in nsclient.ini (REST API, port 8443).')) ?>">
    <input name="nscp_port" type="number" min="1" max="65535" style="width:90px" value="<?= h($nsc['port'] ?? '') ?>" placeholder="8443">
    <span class="chk-g"><label class="chk"><input type="checkbox" name="nscp_verify" value="1"<?= !empty($nsc['verify']) ? ' checked' : '' ?>> <?= t('Verifiera cert', 'Verify cert') ?></label></span>
</span>
<span class="fg" data-s="tcp"><?= ksel('t_kind','',$cat['tcp'],$ed&&$sel==='tcp'?$ed['kind']:'') ?><input name="t_port" size="16" value="<?= ev($ed,'tcp','param') ?>" placeholder="<?= t('Port (valfritt)','Port (optional)') ?>"><input name="label" value="<?= $lab ?>" placeholder="<?= t('Visningsnamn (valfritt)','Display name (optional)') ?>"><span class="chk-g"><label class="chk"><input type="checkbox" name="mon_up" value="1"<?= (!$ed||!empty($ed['mon_up']))?' checked':'' ?>> <?= t('Upp/ner','Up/down') ?></label><label class="chk"><input type="checkbox" name="mon_ms" value="1"<?= ($ed&&!empty($ed['mon_ms']))?' checked':'' ?>> <?= t('Svarstid (ms)','Response (ms)') ?></label><?php
$ms_n=(int)setting('thr_ms_n',200);
$ms_w=max((int)setting('thr_ms_w',500),$ms_n+1);
?><button type="button" class="ib" data-i="<?= h(t("Mäter hur lång tid kontrollen tar att svara och sparar svarstiden för grafen. Kortet blir gult (varning) om svarstiden överstiger $ms_n ms och rött (kritisk) över $ms_w ms – gränserna ställs in under Inställningar > Allmänt (reglaget Svarstid). Gäller bara när kontrollen är uppe.","Measures how long the check takes to respond and stores it for the graph. The card turns yellow (warning) when the response time exceeds $ms_n ms and red (critical) above $ms_w ms – set the limits under Settings > General (the Response time slider). Only applies while the check is up.")) ?>" aria-label="info">i</button></span></span>
<span class="fg" data-s="url"><?= ksel('u_kind','u_target',$cat['url'],$ed&&$sel==='url'?$ed['kind']:'') ?><input name="u_target" id="u_target" size="34" value="<?= ev($ed,'url','target') ?>"><input name="u_param" size="26" value="<?= ev($ed,'url','param') ?>" placeholder="<?= t('Sökt text (bara för ”innehåller text”)','Search text (only for “contains text”)') ?>"><input name="label" value="<?= $lab ?>" placeholder="<?= t('Visningsnamn (valfritt)','Display name (optional)') ?>"><span class="chk-g"><label class="chk"><input type="checkbox" name="mon_up" value="1"<?= (!$ed||!empty($ed['mon_up']))?' checked':'' ?>> <?= t('Upp/ner','Up/down') ?></label><label class="chk"><input type="checkbox" name="mon_ms" value="1"<?= ($ed&&!empty($ed['mon_ms']))?' checked':'' ?>> <?= t('Svarstid (ms)','Response (ms)') ?></label><?php
$ms_n=(int)setting('thr_ms_n',200);
$ms_w=max((int)setting('thr_ms_w',500),$ms_n+1);
?><button type="button" class="ib" data-i="<?= h(t("Mäter hur lång tid kontrollen tar att svara och sparar svarstiden för grafen. Kortet blir gult (varning) om svarstiden överstiger $ms_n ms och rött (kritisk) över $ms_w ms – gränserna ställs in under Inställningar > Allmänt (reglaget Svarstid). Gäller bara när kontrollen är uppe.","Measures how long the check takes to respond and stores it for the graph. The card turns yellow (warning) when the response time exceeds $ms_n ms and red (critical) above $ms_w ms – set the limits under Settings > General (the Response time slider). Only applies while the check is up.")) ?>" aria-label="info">i</button></span></span>
<?php
$icd=[];
foreach($cat as $isrc=>$iks) foreach($iks as $ik=>$_x) $icd[$isrc.':'.$ik]=icon_for($isrc,$ik,"");
$icd['docker']=icon_url('std:docker');
$icd['snmp']=icon_url('std:snmp');
$icd['pbs']=icon_for('pbs','all','');
?><span class="icp" data-def="<?= h(json_encode($icd)) ?>" data-cur="<?= h($ed['icon']??'') ?>" data-curu="<?= h(icon_url($ed['icon']??'')) ?>"><input type="hidden" name="icon" value="<?= h($ed['icon']??'') ?>"></span>
<?= iv_field($ed?$ed['interval_sec']:null) ?>
<button class="btn"><?= $ed?t('Spara ändringar','Save changes'):t('Lägg till','Add') ?></button><?php if($ed) echo '<a class="btn danger" href="'.$self.'?id='.$id.'">'.t('Avbryt','Cancel').'</a>'; ?></form>
<script src="assets/iconpick.js"></script>
<script nonce="<?= CSPN ?>">
(function () {
    var s = document.getElementById('src'),
        g = [].slice.call(document.querySelectorAll('.fg')),
        ks = [].slice.call(document.querySelectorAll('.ks'));
    function f() {
        g.forEach(function (x) {
            var on = x.getAttribute('data-s') === s.value;
            x.style.display = on ? 'contents' : 'none';
            [].forEach.call(x.querySelectorAll('input,select'), function (i) {
                i.disabled = !on;
            });
        });
    }
    function u(k) {
        var t = document.getElementById(k.getAttribute('data-for'));
        if (t) {
            var o = k.options[k.selectedIndex];
            t.placeholder = o.getAttribute('data-t') || (LANG === 'en' ? 'No target needed (optional)' : 'Inget mål behövs (valfritt)');
        }
    }
    s.onchange = f;
    ks.forEach(function (k) {
        k.onchange = function () {
            u(k);
        };
        u(k);
    });
    f();
})();
</script>
<script nonce="<?= CSPN ?>">
(function () {
    var s = document.getElementById('s_ver');
    if (!s) return;
    function f() {
        var t = s.value === '3';
        document.getElementById('sv2').style.display = t ? 'none' : 'contents';
        document.getElementById('sv3').style.display = t ? 'contents' : 'none';
    }
    s.onchange = f;
    f();
})();
</script><?php endif; ?>
<table class="card" id="chk-tbl" data-sid="<?= $id ?>" data-t="<?= h(csrf()) ?>"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Typ','Type') ?></th><th><?= t('Intervall','Interval') ?></th><th><?= t('Status / felmeddelande','Status / error') ?></th><th>Uptime 24h</th><th>7 <?= t('d','d') ?></th><th>30 <?= t('d','d') ?></th><th><?= t('Totalt','Total') ?></th><th></th></tr>
<?php ob_start(); ?><?php
if(!empty($srv['hv_type'])||!empty($srv['nw_type'])):
$isn=!empty($srv['nw_type']);
$st=$isn?($srv['nw_status']??null):($srv['hv_status']??null);
$er=$isn?($srv['nw_error']??''):($srv['hv_error']??'');
$pl=$isn?($srv['nw_poll']??null):($srv['hv_poll']??null);
$ht=['proxmox'=>['Proxmox API','Proxmox API'],'vmware'=>['VMware SNMP','SNMP'],'hyperv'=>['Hyper-V Zabbix-agent','Zabbix agent']];
$nm=$isn?'SNMP':($ht[$srv['hv_type']][0]??'API');
$ty=$isn?'SNMP':($ht[$srv['hv_type']][1]??'api');
$ivx=(int)setting($isn?'int_snmp':'int_hosts',60);
if($isn){
    $ivd=(int)((json_decode((string)($srv['nw_conn']??''),true)?:[])['iv']??0);
    if($ivd>=10) $ivx=$ivd;
}
?>
<tr data-cid="h" class="<?= ($srv['enabled']??1)==0?'dim':($st==='up'?'rs-ok':($st==='down'?'rs-bad':'')) ?>"><td><?= chk_grip() ?><?= h($nm) ?><?= ($srv['enabled']??1)==0?' <small>('.t('inaktiverad','disabled').')</small>':'' ?> <small>(<?= t('värd','host') ?>)</small></td><td><?= h($ty) ?></td><td><?= fmt_iv($ivx) ?></td>
<td class="det <?= $st==='up'?'okt':($st?'badt':'') ?>"><?= h($st?($st.($st==='down'&&$er?' – '.$er:'').($pl?' ('.$pl.')':'')):t('väntar på första kontrollen','waiting for first check')) ?></td>
<?php foreach(api_uptime($srv) as $ux) echo '<td>'.$ux.'</td>'; ?>
<td class="inline"><?php
if(is_admin()): $en=($srv['enabled']??1)!=0;
$hb=function($a,$txt,$cls,$conf='') use($id,$isn){
    return '<form method="post" action="'.($isn?nw_page($srv['nw_role']??''):'hosts.php').'"'.($conf?' onsubmit="return confirm(\''.$conf.'\')"':'').'>'.csrf_field().'<input type="hidden" name="a" value="'.$a.'"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="back" value="detail"><button class="btn sm '.$cls.'">'.$txt.'</button></form>';
};
?><?= fbtn('poll',0,t('Testa nu','Test now')) ?><?= $hb('toggle',$en?t('Inaktivera','Disable'):t('Aktivera','Enable'),$en?'warn':'go') ?><a class="btn sm" href="<?= $isn?nw_page($srv['nw_role']??''):'hosts.php' ?>?edit=<?= $id ?>"><?= t('Ändra','Edit') ?></a><?= $hb('toggle_dash',!empty($srv['dash_hidden'])?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),!empty($srv['dash_hidden'])?'':'danger') ?><?= $hb('del',t('Ta bort','Delete'),'danger',$isn?t('Ta bort enheten och all dess data?','Delete the device and all its data?'):t('Ta bort hosten och all dess data?','Delete the host and all its data?')) ?><?php endif; ?></td></tr>
<?php endif; ?>
<?php
if($istn&&!empty($tnc['key'])): $nd=json_decode((string)($srv['nw_data']??''),true)?:[];
$ae='';
foreach($nd['health']??[] as $x) if(($x['k']??'')==='api') $ae=$x['txt'];
$hasapi=!empty($nd['smart'])&&in_array('truenas-api',array_column($nd['smart'],'src'),true)||(!empty($nd['health'])&&!$ae&&(json_decode((string)$srv['nw_conn'],true)['snmp']??'')==='none');
$as=$ae?'down':($hasapi?'up':null);
?>
<?php $toff=!empty($tnc['off']); ?><tr data-cid="tn" class="<?= $toff?'dim':($as==='up'?'rs-ok':($as==='down'?'rs-bad':'')) ?>"><td><?= chk_grip() ?>TrueNAS API<?= $toff?' <small>('.t('inaktiverad','disabled').')</small>':'' ?> <small>(<?= t('värd','host') ?>)</small></td><td>TrueNAS API</td><td><?= fmt_iv((int)setting('int_snmp',60)) ?></td><td class="det <?= $as==='up'?'okt':($as?'badt':'') ?>"><?= h($toff?t('inaktiverad','disabled'):($as?($as==='down'?'down – '.$ae:'up'):t('väntar på första kontrollen','waiting for first check'))) ?></td><?php foreach(api_uptime($srv,'TrueNAS API') as $ux) echo '<td>'.$ux.'</td>'; ?>
<td class="inline"><?php if(is_admin()): ?><?= $toff?'':fbtn('test_tn',0,t('Testa nu','Test now')) ?><?= fbtn('toggle_tn',0,$toff?t('Aktivera','Enable'):t('Inaktivera','Disable'),$toff?'go':'warn') ?><a class="btn sm" href="<?= $self ?>?id=<?= $id ?>&edit_api=1"><?= t('Ändra','Edit') ?></a><?= fbtn('del_tn',0,t('Ta bort','Delete'),'danger',t('Ta bort TrueNAS API-nyckeln?','Remove the TrueNAS API key?')) ?><?php endif; ?></td></tr>
<?php endif; ?>
<?php
if ($fwd && !empty($fwc['key'])):
$fwData = json_decode((string)($srv['nw_data'] ?? ''), true) ?: [];
$fwErr = '';
foreach ($fwData['health'] ?? [] as $x) {
    if (($x['k'] ?? '') === 'api') {
        $fwErr = $x['txt'];
    }
}
$fwState = $fwErr ? 'down' : (!empty($fwData['fw']) || (!empty($fwData['health']) && (($srv['nw_conn'] ?? '') !== '') && (json_decode((string)$srv['nw_conn'], true)['snmp'] ?? '') === 'none') ? 'up' : null);
$fwOff = !empty($fwc['off']);
?>
<tr data-cid="fw" class="<?= $fwOff ? 'dim' : ($fwState === 'up' ? 'rs-ok' : ($fwState === 'down' ? 'rs-bad' : '')) ?>"><td><?= chk_grip() ?><?= h($fwd['label']) ?><?= $fwOff ? ' <small>(' . t('inaktiverad', 'disabled') . ')</small>' : '' ?> <small>(<?= t('värd', 'host') ?>)</small></td><td><?= h($fwd['label']) ?></td><td><?= fmt_iv((int)setting('int_snmp', 60)) ?></td><td class="det <?= $fwState === 'up' ? 'okt' : ($fwState ? 'badt' : '') ?>"><?= h($fwOff ? t('inaktiverad', 'disabled') : ($fwState ? ($fwState === 'down' ? 'down – ' . $fwErr : 'up' . (!empty($fwData['fw']['version']) ? ' – ' . $fwData['fw']['version'] : '')) : t('väntar på första kontrollen', 'waiting for first check'))) ?></td><?php foreach (api_uptime($srv, $fwd['label']) as $ux) echo '<td>' . $ux . '</td>'; ?>
<td class="inline"><?php if (is_admin()): ?><?= $fwOff ? '' : fbtn('test_fw', 0, t('Testa nu', 'Test now')) ?><?= fbtn('toggle_fw', 0, $fwOff ? t('Aktivera', 'Enable') : t('Inaktivera', 'Disable'), $fwOff ? 'go' : 'warn') ?><a class="btn sm" href="<?= $self ?>?id=<?= $id ?>&edit_api=1"><?= t('Ändra', 'Edit') ?></a><?= fbtn('del_fw', 0, t('Ta bort', 'Delete'), 'danger', t('Ta bort API-uppgifterna?', 'Remove the API credentials?')) ?><?php endif; ?></td></tr>
<?php endif; ?>
<?php if (nscp_on($nsc) || !empty($nsc['off'])): ?>
    <?php $nsOff = !empty($nsc['off']); ?>
    <tr data-cid="nscp" class="<?= $nsOff ? 'dim' : '' ?>">
        <td><?= chk_grip() ?>NSClient++ (REST)<?= $nsOff ? ' <small>(' . t('inaktiverad', 'disabled') . ')</small>' : '' ?></td>
        <td>–</td>
        <td class="det"><?= h(($nsc['user'] ?? 'admin') . ' @ :' . ($nsc['port'] ?? 8443)) ?></td>
        <td></td><td></td><td></td><td></td><td></td>
        <td class="inline"><?php if (is_admin()): ?><?= $nsOff ? '' : fbtn('test_nscp', 0, t('Testa nu', 'Test now')) ?><?= fbtn('toggle_nscp', 0, $nsOff ? t('Aktivera', 'Enable') : t('Inaktivera', 'Disable'), $nsOff ? 'go' : 'warn') ?><a class="btn sm" href="<?= $self ?>?id=<?= $id ?>&edit_api=nscp"><?= t('Ändra', 'Edit') ?></a><?= fbtn('del_nscp', 0, t('Ta bort', 'Remove'), 'danger') ?><?php endif; ?></td>
    </tr>
<?php endif; ?>
<?php
foreach($cs as $c): $u=$up[$c['id']]??null;
$tg='';
$iv=$c['interval_sec']?:max(10,$defs[$c['source']]);
if($c['source']==='url'||($c['source']==='zabbix'&&!in_array($c['kind'],['disk','cpu','mem']))) $tg=$c['target'].($c['param']?" / {$c['param']}":'');
elseif($c['source']==='tcp'&&$c['param']!=='') $tg=t('port ','port ').$c['param'];
?>
<?php $gm=in_array($c['source'],['tcp','url'],true); ?><tr class="<?= chk_row_cls($c).($gm?' svr':'') ?>" data-cid="<?= (int)$c['id'] ?>"<?= $gm?' data-id="'.(int)$c['id'].'"':'' ?>><td><?= chk_grip() ?><?php if($iu=icon_for($c['source'],$c['kind'],$c['icon']??'')) echo '<i class="ico sm" style="-webkit-mask-image:url('.h($iu).');mask-image:url('.h($iu).')"></i> '; ?><?= h($c['label']) ?><?= !empty($c['hidden'])?' <small>('.t('dold','hidden').')</small>':'' ?><?= ($c['enabled']??1)==0?' <small>('.t('inaktiverad','disabled').')</small>':'' ?></td><td><?= in_array($c['source'],['snmp','pbs'],true)?($c['source']==='snmp'?'SNMP':'PBS API'):($c['source']==='docker'?'Docker API':($c['source']==='ha'?'Home Assistant API':h($c['source']))).' · '.h($cat[$c['source']][$c['kind']][0]??$c['kind']) ?><?= $tg?'<br><small>'.h($tg).'</small>':'' ?><?= in_array($c['source'],['tcp','url'])?'<br><small>'.(!empty($c['mon_up'])?t('upp/ner','up/down'):'').(!empty($c['mon_up'])&&!empty($c['mon_ms'])?' + ':'').(!empty($c['mon_ms'])?t('svarstid','response time'):'').'</small>':'' ?></td>
<td><?= fmt_iv($iv) ?><?= $c['interval_sec']?' <small>('.t('egen','custom').')</small>':'' ?></td>
<td class="det <?= $c['last_status']==='up'?'okt':($c['last_status']?'badt':'') ?>"><?= h($c['last_status']?($c['last_status'].' – '.$c['last_detail']):t('väntar på första kontrollen','waiting for first check')) ?></td>
<td><?= $u?pct($u['u1'],$u['t1']):'–' ?></td><td><?= $u?pct($u['u7'],$u['t7']):'–' ?></td><td><?= $u?pct($u['u30'],$u['t30']):'–' ?></td><td><?= $u?pct($u['ua'],$u['ta']):'–' ?></td>
<td class="inline"><?php if(is_admin()): ?><?= fbtn('test_check',$c['id'],t('Testa nu','Test now')) ?><?= fbtn('toggle_enabled',$c['id'],($c['enabled']??1)==0?t('Aktivera','Enable'):t('Inaktivera','Disable'),($c['enabled']??1)==0?'go':'warn') ?><a class="btn sm" href="<?= $self ?>?id=<?= $id ?>&edit=<?= $c['id'] ?>"><?= t('Ändra','Edit') ?></a><?= fbtn('toggle_hide',$c['id'],!empty($c['hidden'])?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),!empty($c['hidden'])?'':'danger') ?><?= fbtn('del_check',$c['id'],t('Ta bort','Delete'),'danger',t('Ta bort kontrollen?','Delete this check?')) ?><?php endif; ?></td></tr>
<?php
endforeach;
echo chk_sort_rows(ob_get_clean(),$cs,$srv);
?></table>
<p class="mut"><?= t('Klicka på en TCP- eller URL-kontroll för att visa svarstid (ms) över tid.','Click a TCP or URL check to show response time (ms) over time.') ?></p>
<script src="assets/msgraph.js"></script>
<?php if(is_admin()) echo '<script src="assets/chkorder.js"></script>'; ?>
<?php }
