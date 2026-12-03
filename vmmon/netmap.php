<?php
require 'config.php';
require 'lib.php';
need_login();
track_user();
csrf_check();
$pdo=db();
$adm=is_admin();
function nm_norm($n){
    $n=strtolower(trim((string)$n,"\" \r\n"));
    if($n===''||filter_var($n,FILTER_VALIDATE_IP)) return $n;
    return explode('.',$n)[0];
}
function nm_jget($k){
    $j=json_decode((string)setting($k,''),true);
    return is_array($j)?$j:[];
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    if($a==='view'){
        $v=json_decode((string)($_POST['v']??''),true);
        if(is_array($v)&&count($v)===4){
            $v=array_map('floatval',$v);
            if($v[2]>0&&$v[3]>0){
                try{
                    $pdo->prepare('INSERT INTO user_prefs(user_id,k,v) VALUES(?,?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([(int)$_SESSION['u']['id'],'nmview',json_encode(array_map(fn($n)=>round($n,1),$v))]);
                }catch(Throwable $e){}
            }
        }
        echo '{}';
        exit;
    }
    if($a==='opt'){
        $o=json_decode((string)($_POST['o']??''),true);
        $c=[];
        foreach(['nmports','nmgrid','nmunk','nmiso'] as $k) if(is_array($o)&&isset($o[$k])) $c[$k]=$o[$k]?1:0;
        try{
            $pdo->prepare('INSERT INTO user_prefs(user_id,k,v) VALUES(?,?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([(int)$_SESSION['u']['id'],'nmopt',json_encode($c)]);
            echo '{"ok":true}';
        }catch(Throwable $e){
            http_response_code(500);
            echo '{"ok":false}';
        }
        exit;
    }
    if(!$adm){
        http_response_code(403);
        exit('{}');
    }
    if($a==='pos'){
        $in=json_decode((string)($_POST['pos']??''),true);
        $pos=nm_jget('netmap_pos');
        if(is_array($in)) foreach($in as $k=>$v){
            if(is_array($v)&&count($v)===2&&preg_match('/^[0-9a-z:\-_.]{1,80}$/i',(string)$k)) $pos[(string)$k]=[round((float)$v[0]),round((float)$v[1])];
        }
        if(count($pos)>1500) $pos=array_slice($pos,-1500,null,true);
        set_setting('netmap_pos',json_encode($pos));
        header('Content-Type: application/json');
        exit('{"ok":1}');
    }
    if($a==='isname'){
        $key=(string)($_POST['key']??'');
        $nm=mb_substr(trim((string)($_POST['name']??'')),0,60);
        $names=nm_jget('netmap_names');
        if(preg_match('/^[0-9a-z:\-_.]{1,80}$/i',$key)){
            if($nm==='') unset($names[$key]);
            else $names[$key]=$nm;
            if(count($names)>300) $names=array_slice($names,-300,null,true);
            set_setting('netmap_names',json_encode($names,JSON_UNESCAPED_UNICODE));
        }
        header('Content-Type: application/json');
        exit('{"ok":1}');
    }
    if($a==='resetpos'){
        set_setting('netmap_pos','');
        header('Location: netmap.php');
        exit;
    }
    if($a==='addlink'){
        $A=(int)($_POST['la']??0);
        $B=(int)($_POST['lb']??0);
        if($A>0&&$B>0&&$A!==$B){
            $L=nm_jget('netmap_links');
            $L[]=['id'=>bin2hex(random_bytes(4)),'a'=>$A,'ap'=>mb_substr(trim((string)($_POST['lap']??'')),0,60),'b'=>$B,'bp'=>mb_substr(trim((string)($_POST['lbp']??'')),0,60),'k'=>(($_POST['lk']??'')==='vm'?'vm':''),'l'=>mb_substr(trim((string)($_POST['ll']??'')),0,80)];
            set_setting('netmap_links',json_encode(array_slice($L,-500)));
            $_SESSION['flash']=t('Kopplingen lades till.','Link added.');
        }
        header('Location: netmap.php');
        exit;
    }
    if($a==='dellink'){
        $L=array_values(array_filter(nm_jget('netmap_links'),fn($x)=>($x['id']??'')!==($_POST['id']??'')));
        set_setting('netmap_links',json_encode($L));
        $_SESSION['flash']=t('Kopplingen togs bort.','Link removed.');
        header('Location: netmap.php');
        exit;
    }
    http_response_code(400);
    exit('{}');
}
// ---- build the graph ----
$rows=$pdo->query("SELECT id,name,host,os_info,info,".(has_col('servers','icon')?'icon,':'')."hv_data,nw_type,nw_role,hv_type,nw_data,nw_status,hv_status,enabled,dash_hidden,(maint_until IS NOT NULL AND maint_until>NOW()) maint FROM servers WHERE is_services=0 ORDER BY name")->fetchAll();
$png=[];
try{
    foreach($pdo->query("SELECT server_id,MAX(last_status='down') d FROM server_checks WHERE kind='ping' AND enabled=1 AND mon_up=1 GROUP BY server_id") as $r) $png[(int)$r['server_id']]=(int)$r['d'];
}catch(Throwable $e){}
$byName=[];
$byIp=[];
$byMac=[];
$nodes=[];
$nbrs=[];
$fdbs=[];
$vmhost=[];
$arpm=[];
$fdbn=[];
$macif=[];
$keys=[];
$vmmac=[];
foreach($rows as $r){
    $id=(int)$r['id'];
    $nd=json_decode((string)$r['nw_data'],true)?:[];
    $inf=json_decode((string)$r['info'],true)?:[];
    $role=$r['nw_type']?(string)($r['nw_role']?:'switch'):($r['hv_type']?'host':'server');
    $st='ok';
    if(!(int)$r['enabled']) $st='dis';
    elseif($r['nw_type']&&$r['nw_status']==='down') $st='bad';
    elseif($r['hv_type']&&$r['hv_status']==='down') $st='bad';
    elseif(!empty($png[$id])) $st='bad';
    $url=($r['nw_type']?'netdev.php?id=':($r['hv_type']?'host.php?id=':'server.php?id=')).$id;
    $hnm=trim((string)($nd['hostname']??($inf['hostname']??'')));
    $nodes[$id]=['id'=>(string)$id,'n'=>($hnm!==''?(filter_var($hnm,FILTER_VALIDATE_IP)?$hnm:explode('.',$hnm)[0]):$r['host']),'k'=>$role,'st'=>$st,'u'=>$url,'ip'=>filter_var($r['host'],FILTER_VALIDATE_IP)?$r['host']:'','ic'=>!empty($r['icon'])?icon_url((string)$r['icon']):''];
    $byName[nm_norm($r['name'])]=$id;
    if(!filter_var($r['host'],FILTER_VALIDATE_IP)) $byName[nm_norm($r['host'])]=$id;
    else $byIp[$r['host']]=$id;
    foreach([$nd['hostname']??'',$inf['hostname']??''] as $hn) if($hn!=='') $byName[nm_norm($hn)]=$id;
    $keys[$id]=array_values(array_filter(array_unique([nm_norm($hnm),nm_norm($r['name']),filter_var($r['host'],FILTER_VALIDATE_IP)?'':nm_norm($r['host'])])));
    foreach((array)($nd['nbr']??[]) as $x) $nbrs[$id][]=$x;
    foreach((array)($nd['fdb']??[]) as $x) $fdbs[$id][]=$x;
    if(!empty($nd['fdbn'])) $fdbn[$id]=$nd['fdbn'];
    foreach((array)($nd['arp']??[]) as $ai=>$am) if(!isset($arpm[$ai])) $arpm[$ai]=$am;
    if($r['hv_type']) foreach((array)(json_decode((string)$r['hv_data'],true)['vms']??[]) as $vv){
        $vk=nm_norm($vv['n']??'');
        if($vk!==''&&!isset($vmhost[$vk])) $vmhost[$vk]=$id;
        foreach((array)($vv['nics']??[]) as $vn) if(!empty($vn['mac'])) $vmmac[strtolower((string)$vn['mac'])]=$id;
    }
}
$mc=[];
try{
    foreach($pdo->query("SELECT server_id,LOWER(mac) mac,name FROM net_if WHERE mac<>'' AND mac<>'00:00:00:00:00:00'") as $r){
        $mc[$r['mac']][(int)$r['server_id']]=1;
        $macif[$r['mac']][(int)$r['server_id']]=(string)$r['name'];
    }
}catch(Throwable $e){}
foreach($mc as $m=>$s) if(count($s)===1) $byMac[$m]=array_key_first($s);
// All IP addresses on the devices' ports (as LibreNMS does): only if exactly one device owns the address; the device's own address takes precedence
$ipo=[];
try{
    foreach($pdo->query("SELECT server_id,ips FROM net_if WHERE ips IS NOT NULL AND ips<>''") as $r){
        foreach(preg_split('/[\s,;]+/',(string)$r['ips']) as $ip){
            $ip=preg_replace('#/\d+$#','',trim($ip));
            if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)&&strpos($ip,'127.')!==0&&strpos($ip,'169.254.')!==0) $ipo[$ip][(int)$r['server_id']]=1;
        }
    }
}catch(Throwable $e){}
$ipdup=[];
foreach($ipo as $ip=>$o){
    if(isset($byIp[$ip])) continue;
    if(count($o)===1) $byIp[$ip]=array_key_first($o);
    else $ipdup[$ip]=1;
}
$links=[];
$unk=[];
foreach($nbrs as $a=>$list) foreach($list as $x){
    $b=null;
    if(!empty($x['rm'])) $b=$byMac[strtolower($x['rm'])]??null;
    if($b===null&&!empty($x['rp'])&&preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/i',(string)$x['rp'])) $b=$byMac[strtolower($x['rp'])]??null;
    if($b===null&&!empty($x['ri'])&&!isset($ipdup[$x['ri']])) $b=$byIp[$x['ri']]??null;
    if($b===null) foreach((array)($x['ra']??[]) as $ra1){
        if(!isset($ipdup[$ra1])&&isset($byIp[$ra1])){
            $b=$byIp[$ra1];
            break;
        }
    }
    if($b===null&&($x['rn']??'')!=='') $b=$byName[nm_norm($x['rn'])]??null;
    if($b===$a) continue;
    if($b===null){
        $key='u:'.(($x['rn']??'')!==''?nm_norm($x['rn']):($x['rm']?:$x['ri']));
        if($key==='u:') continue;
        if(!isset($nodes[$key])) $nodes[$key]=['id'=>$key,'n'=>($x['rn']!==''?$x['rn']:($x['rm']?:$x['ri'])),'k'=>'unknown','st'=>'unk','u'=>'','ip'=>$x['ri']??''];
        $bk=$key;
    } else $bk=(string)$b;
    $ak=(string)$a;
    $ap=(string)$x['lp'];
    $bp=(string)($x['rp']??'');
    if(strcmp($ak,$bk)>0){
        [$ak,$bk]=[$bk,$ak];
        [$ap,$bp]=[$bp,$ap];
    }
    $dup=false;
    foreach($links as &$L){
        if($L['a']===$ak&&$L['b']===$bk&&((strcasecmp($L['ap'],$ap)===0&&$ap!=='')||(strcasecmp($L['bp'],$bp)===0&&$bp!==''))){
            if($L['ap']==='') $L['ap']=$ap;
            if($L['bp']==='') $L['bp']=$bp;
            $dup=true;
            break;
        }
    }
    unset($L);
    if(!$dup) $links[]=['a'=>$ak,'b'=>$bk,'ap'=>$ap,'bp'=>$bp,'m'=>0,'p'=>strtoupper((string)$x['pr'])];
}

// Physical machines without LLDP: the switch's MAC table shows which port the device's MAC was learned on (ports with an LLDP neighbour or over 40 MACs are skipped = links between switches)
$pn=[];
try{
    foreach($pdo->query("SELECT server_id,if_index,name FROM net_if") as $r) $pn[(int)$r['server_id']][(int)$r['if_index']]=(string)$r['name'];
}catch(Throwable $e){}
$isVm=[];
$manVm=[];
foreach($nodes as $id=>$nd){
    if(!is_int($id)||$nd['k']!=='server') continue;
    foreach($keys[$id]??[] as $kk) if(isset($vmhost[$kk])&&$vmhost[$kk]!==$id){
        $isVm[$id]=$vmhost[$kk];
        break;
    }
}
foreach(nm_jget('netmap_links') as $L) if(($L['k']??'')==='vm'&&isset($nodes[(int)$L['a']],$nodes[(int)$L['b']])) {
    $isVm[(int)$L['b']]=(int)$L['a'];
    $manVm[(int)$L['b']]=1;
}
$hasMac=array_flip(array_values($byMac));
foreach($nodes as $id=>$nd){
    // Switches and access points are included even though they have interface MACs: the MAC they use for their management address
    // (from the ARP table) is often none of the interface MACs, and it is the one that shows up in the neighbour's MAC table.
    if(!is_int($id)||$nd['ip']===''||empty($arpm[$nd['ip']])) continue;
    if(!in_array($nd['k'],['switch','ap'],true)&&(isset($hasMac[$id])||$nd['k']==='router')) continue;
    if(!isset($byMac[$arpm[$nd['ip']]])) $byMac[$arpm[$nd['ip']]]=$id;
}
// VM network card MACs (Proxmox API) -> the guest that owns the MAC (via its interface or ARP): safer than names
foreach($vmmac as $vm_m=>$vm_h){
    $vm_t=$byMac[$vm_m]??null;
    if($vm_t!==null&&is_int($vm_t)&&$vm_t!==$vm_h&&!isset($manVm[$vm_t])) $isVm[$vm_t]=$vm_h;
}
// A MAC is learned on every switch along the way. For each device the link goes to the edge port: ports with another switch or router behind them
// (than the device itself) are only used if the device is not seen anywhere else, and of the rest the port with the fewest MACs on each switch is used.
$portNet=[];
foreach($fdbs as $sw=>$list) foreach($list as $x){
    $o=$byMac[$x['m']]??null;
    if($o!==null&&$o!==$sw&&in_array($nodes[$o]['k']??'',['switch','router'],true)) $portNet[$sw][(int)$x['i']][$o]=1;
}
$cand=[];
foreach($fdbs as $sw=>$list){
    $lldpPorts=[];
    foreach($nbrs[$sw]??[] as $x) if(!empty($x['li'])) $lldpPorts[(int)$x['li']]=1;
    foreach($list as $x){
        if(isset($lldpPorts[(int)$x['i']])||(int)$x['c']>40||!isset($byMac[$x['m']])||$byMac[$x['m']]===$sw) continue;
        $t=$byMac[$x['m']];
        if(isset($isVm[$t])) $t=$isVm[$t];
        // the port is a trunk for this device if another switch or router than the device itself is behind it
        $others=array_diff_key($portNet[$sw][(int)$x['i']]??[],[$t=>1]);
        $cand[$t][]=['sw'=>$sw,'ix'=>(int)$x['i'],'c'=>(int)$x['c'],'m'=>$x['m'],'tr'=>count($others)>0];
    }
}
// A device (other than a switch or router) that already has a LLDP/CDP link is not linked again from the MAC table
$hasDisc=[];
foreach($links as $L) if($L['p']!=='MAC'){
    $hasDisc[$L['a']]=1;
    $hasDisc[$L['b']]=1;
}
$seen=[];
foreach($cand as $t=>$list){
    $tk=$nodes[$t]['k']??'';
    $tNet=in_array($tk,['switch','router','ap'],true);
    if(isset($hasDisc[(string)$t])&&!in_array($tk,['switch','router'],true)) continue;
    $edge=array_filter($list,fn($e)=>!$e['tr']);
    if($edge) $list=$edge;
    // per switch the port with the fewest MACs; a device connected to two switches (for example a host with a trunk to each) is linked to both
    $min=[];
    foreach($list as $e) if(!isset($min[$e['sw']])||$e['c']<$min[$e['sw']]) $min[$e['sw']]=$e['c'];
    foreach($list as $e){
        if($e['c']!==$min[$e['sw']]) continue;
        $sw=$e['sw'];
        $ix=$e['ix'];
        $m=$e['m'];
        if($t===$sw) continue;
        // Network devices are linked by MAC too (for example Meraki switches, which give no LLDP/CDP over SNMP), but only from a switch or router
        if($tNet&&!in_array($nodes[$sw]['k']??'',['switch','router'],true)) continue;
        $key=$sw.'-'.$ix.'-'.$t;
        if(isset($seen[$key])) continue;
        $seen[$key]=1;
        $dupe=false;
        foreach($links as $L) if($L['p']!=='MAC'&&(($L['a']===(string)$sw&&$L['b']===(string)$t)||($L['a']===(string)$t&&$L['b']===(string)$sw))){
            $dupe=true;
            break;
        }
        if($dupe) continue;
        $links[]=['a'=>(string)$sw,'b'=>(string)$t,'ap'=>$fdbn[$sw][$ix]??($pn[$sw][$ix]??('if '.$ix)),'bp'=>(string)($macif[$m][$t]??''),'m'=>0,'p'=>'MAC'];
    }
}
// A link learned only from the MAC table between two network devices that are already connected through a third device is a path
// through that device (for example a switch seen on the uplink port of another switch), not a cable: it is removed.
$netk=['switch','router','ap'];
$adj=[];
foreach($links as $L) if($L['p']!=='MAC'){
    $adj[$L['a']][$L['b']]=1;
    $adj[$L['b']][$L['a']]=1;
}
foreach($links as $L) if($L['p']==='MAC'){
    $adj[$L['a']][$L['b']]??=2;
    $adj[$L['b']][$L['a']]??=2;
}
$keep=[];
foreach($links as $L){
    if($L['p']==='MAC'&&in_array($nodes[$L['a']]['k']??'',$netk,true)&&in_array($nodes[$L['b']]['k']??'',$netk,true)){
        $via=false;
        foreach($adj[$L['a']]??[] as $c=>$x){
            if((string)$c!==(string)$L['b']&&isset($adj[$L['b']][$c])){
                $via=true;
                break;
            }
        }
        if($via){
            unset($adj[$L['a']][$L['b']],$adj[$L['b']][$L['a']]);
            continue;
        }
    }
    $keep[]=$L;
}
$links=$keep;
// Virtual machines: linked to their hypervisor (by name)
foreach($nodes as $id=>$nd){
    if(!is_int($id)||$nd['k']!=='server') continue;
    $hid=isset($manVm[$id])?null:($isVm[$id]??null);
    if($hid&&$hid!==$id&&isset($nodes[$hid])) $links[]=['a'=>(string)$hid,'b'=>(string)$id,'ap'=>'','bp'=>'','m'=>0,'p'=>'VM'];
}
$man=nm_jget('netmap_links');
foreach($man as $L){
    if(!isset($nodes[(string)$L['a']])||!isset($nodes[(string)$L['b']])) continue;
    $links[]=['a'=>(string)$L['a'],'b'=>(string)$L['b'],'ap'=>(string)($L['ap']??''),'bp'=>(string)($L['bp']??''),'m'=>1,'p'=>(($L['k']??'')==='vm'?'VM':''),'id'=>$L['id'],'l'=>(string)($L['l']??'')];
}
foreach($isVm as $vid=>$vh) if(isset($nodes[$vid])) $nodes[$vid]['vm']=1;
$data=['nodes'=>array_values($nodes),'links'=>$links,'pos'=>(object)nm_jget('netmap_pos')];
top(t('Nätverkskarta','Network map'));
$tot=0;
$ndev=0;
foreach($links as $L) if(!$L['m']) $tot++;
foreach($nbrs as $l) $ndev++;
?>
<h2><?= t('Nätverkskarta','Network map') ?></h2>
<div class="nmbar">
<label class="chk"><input type="checkbox" id="nmico" checked> <?= t('Visa ikoner','Show icons') ?></label>
<label class="chk"><input type="checkbox" id="nmports"> <?= t('Visa portnamn','Show port names') ?></label>
<label class="chk"><input type="checkbox" id="nmgrid" checked> <?= t('Visa rutnät','Show grid') ?></label>
<label class="chk"><input type="checkbox" id="nmunk" checked> <?= t('Visa okända grannar','Show unknown neighbours') ?></label>
<label class="chk"><input type="checkbox" id="nmiso" checked> <?= t('Visa enheter utan koppling','Show unlinked devices') ?></label>
<input type="search" id="nmq" placeholder="<?= h(t('Sök enhet…','Find device…')) ?>">
<button type="button" class="btn sm" id="nmfit"><?= t('Anpassa vy','Fit view') ?></button>
<select id="nmxf" title="<?= h(t('Filformat','File format')) ?>"><option value="drawio">draw.io</option><option value="pdf">PDF</option></select>
<button type="button" class="btn sm" id="nmxall"><?= t('Exportera alla nät (ZIP)','Export all networks (ZIP)') ?></button>
<?php if($adm): ?><form method="post" class="inline" onsubmit="return confirm('<?= h(t('Återställ alla placeringar?','Reset all positions?')) ?>')"><?= csrf_field() ?><input type="hidden" name="a" value="resetpos"><button class="btn sm"><?= t('Ordna om automatiskt','Re-arrange automatically') ?></button></form><?php endif; ?>
</div>
<div class="nmwrap"><svg id="nm" xmlns="http://www.w3.org/2000/svg"></svg><div id="nmtip" class="nmtip" hidden></div></div>
<?php if($adm): ?>
<h3><?= t('Egna kopplingar','Manual links') ?></h3>
<form method="post" class="card inline" style="align-items:flex-end;gap:10px"><?= csrf_field() ?><input type="hidden" name="a" value="addlink">
<?php
$opt='';
foreach($rows as $r) $opt.='<option value="'.(int)$r['id'].'">'.h($nodes[(int)$r['id']]['n']??$r['host']).'</option>';
?>
<label class="f"><?= t('Typ','Type') ?><select name="lk"><option value=""><?= t('Kabel','Cable') ?></option><option value="vm"><?= t('VM (A kör B)','VM (A runs B)') ?></option></select></label>
<label class="f"><?= t('Enhet A','Device A') ?><select name="la"><?= $opt ?></select></label>
<label class="f"><?= t('Port A','Port A') ?><input name="lap" maxlength="60" style="width:110px"></label>
<label class="f"><?= t('Enhet B','Device B') ?><select name="lb"><?= $opt ?></select></label>
<label class="f"><?= t('Port B','Port B') ?><input name="lbp" maxlength="60" style="width:110px"></label>
<label class="f"><?= t('Beskrivning (valfri)','Label (optional)') ?><input name="ll" maxlength="80" style="width:180px"></label>
<button class="btn go"><?= t('Lägg till','Add') ?></button></form>
<?php if($man): ?><div class="tw"><table><tr><th><?= t('Från','From') ?></th><th><?= t('Till','To') ?></th><th><?= t('Beskrivning','Label') ?></th><th></th></tr>
<?php
foreach($man as $L): $na=$nodes[(string)$L['a']]['n']??('#'.$L['a']);
$nb=$nodes[(string)$L['b']]['n']??('#'.$L['b']);
?>
<tr><td><?= h($na) ?><?= ($L['ap']??'')!==''?' <span class="mut">('.h($L['ap']).')</span>':'' ?></td><td><?= h($nb) ?><?= ($L['bp']??'')!==''?' <span class="mut">('.h($L['bp']).')</span>':'' ?></td><td><?= h($L['l']??'') ?></td>
<td><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="a" value="dellink"><input type="hidden" name="id" value="<?= h($L['id']) ?>"><button class="btn sm danger"><?= t('Ta bort','Remove') ?></button></form></td></tr>
<?php endforeach; ?></table></div><?php endif; ?>
<?php endif; ?>
<script nonce="<?= CSPN ?>">
window.NM = <?= json_encode($data,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP) ?>;
window.NMADM = <?= $adm?1:0 ?>;
window.NMT = <?= json_encode(csrf()) ?>;
window.NMV = <?= json_encode(json_decode(user_pref('nmview'),true)?:null) ?>;
window.NMO = <?= json_encode((object)(json_decode(user_pref('nmopt'),true)?:[])) ?>;
window.NMN = <?= json_encode((object)nm_jget('netmap_names'),JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP) ?>;
window.NMX = { nn: <?= json_encode(t('Namn på nätet','Network name')) ?>, sv: <?= json_encode(t('Spara','Save')) ?>, rs: <?= json_encode(t('Standardnamn','Default name')) ?>, ex: <?= json_encode(t('Exportera','Export')) ?>, is: <?= json_encode(t('Nät','Network')) ?>, iu: <?= json_encode(t('Utan koppling','Unlinked')) ?>, ln: <?= json_encode(t('Port','Port')) ?>, m: <?= json_encode(t('Egen koppling','Manual link')) ?> };
</script>
<?php
if($adm){
    echo dic_script();
?><p class="mut" id="nmhint"><?= t('Högerklicka på en enhet för att byta ikon. Klicka på ett näts namn för att döpa om eller exportera det.','Right-click a device to change its icon. Click a network name to rename or export it.') ?></p><?php } ?>
<script src="assets/netmap.js"></script>
<?php bottom();
