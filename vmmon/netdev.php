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
$id=(int)($_GET['id']??0);
$st=db()->prepare('SELECT * FROM servers WHERE id=? AND nw_type IS NOT NULL');
$st->execute([$id]);
$srv=$st->fetch();
if(!$srv){
    header('Location: network.php');
    exit;
}
$TY=nw_types(true);
$RO=nw_roles(true);
$isst=nw_is_st($srv['nw_role']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    if(server_box_post($id)){
        header('Location: '.$_SERVER['REQUEST_URI']);
        exit;
    }
    if_post($id);
    nw_post($id);
    checks_post($id);
    if($a==='poll'){
        $r=poll_network($srv,true);
        $_SESSION['flash']=$r['ok']?'✔ '.t('Uppdaterad.','Updated.'):'✖ '.$r['error'];
    }
    header("Location: netdev.php?id=$id");
    exit;
}
$d=json_decode((string)$srv['nw_data'],true)?:[];
function upt($s){
    $s=(int)$s;
    if($s<=0) return '–';
    $dd=floor($s/86400);
    return ($dd?$dd.'d ':'').floor($s%86400/3600).'h '.floor($s%3600/60).'m';
}
$pg=db()->prepare("SELECT last_status FROM server_checks WHERE server_id=? AND kind='ping' LIMIT 1");
$pg->execute([$id]);
$ping=$pg->fetchColumn();
$ptitle=srv_title($srv);
tc_auto_start('netdev');
top($ptitle);
flash();
?>
<h2><?= dev_icon_html($srv,[],$d['model']??'') ?><?= h($ptitle) ?></h2>
<?php server_box($srv); ?>
<?php
$tp=$d['temps']??[];
$rows=[[t('Typ','Type'),$isst?($TY[$srv['nw_type']]??''):(($RO[$srv['nw_role']]??'').' · '.($TY[$srv['nw_type']]??''))],[t('Modell','Model'),$d['model']??null],[t('Adress','Address'),$srv['host']],['Hostname',$d['hostname']??null],[t('Serienummer','Serial number'),$d['serial']??null],['Ping',$ping?:null],['SNMP',$srv['nw_status']?$srv['nw_status'].($srv['nw_error']?' – '.$srv['nw_error']:''):null],['CPU',isset($d['cpu'])?$d['cpu'].' %':null],[t('Minne','Memory'),isset($d['mem'])?$d['mem'].' %':null],[t('Temperatur','Temperature'),isset($d['temp'])?round($d['temp']).' °C':null],[t('Effekt','Power draw'),isset($d['watts'])?round($d['watts']).' W':null],['Uptime',!empty($d['uptime'])?upt($d['uptime']):null],['PoE',!empty($d['poe']['use'])?round($d['poe']['use']).(!empty($d['poe']['bud'])?' / '.round($d['poe']['bud']):'').' W':null],[t('Plats','Location'),$d['location']??null],[t('Kontakt','Contact'),$d['contact']??null],[t('Beskrivning','Description'),$d['descr']??null],[t('Kommentar','Comment'),$srv['comment']??null]];
foreach(($d['custom']??[]) as $cv) $rows[]=[($cv['name']?:$cv['oid']),$cv['value']??'–'];
$rows[]=[t('Enhetsgrupper','Device groups'),implode(', ',dg_map()[(int)$srv['id']]??[])?:'–'];
echo '<dl class="card info">';
foreach($rows as [$l,$x]) if($x!==null&&$x!=='') echo '<dt>'.h($l).'</dt><dd>'.h($x).'</dd>';
echo '</dl>';
?>
<?php
// Device alerts (for example TrueNAS alerts) get their own box above the checks.
$stack = $d['stack'] ?? null;
if (!empty($stack['members'])):
?>
    <h3><?= t('Stackmedlemmar', 'Stack members') ?> <small><?= count($stack['members']) ?></small></h3>
    <div class="sc5">
        <table class="card">
            <tr>
                <th><?= t('Medlem', 'Member') ?></th>
                <th><?= t('Roll', 'Role') ?></th>
                <th><?= t('Status', 'Status') ?></th>
                <th><?= t('Prioritet', 'Priority') ?></th>
                <th>MAC</th>
            </tr>
            <?php foreach ($stack['members'] as $m): ?>
                <tr>
                    <td><b><?= (int)$m['n'] ?></b></td>
                    <td><?= h($m['role']) ?></td>
                    <td class="<?= $m['ok'] ? 'okt' : 'badt' ?>"><?= h($m['state']) ?></td>
                    <td><?= (int)$m['prio'] ?></td>
                    <td><?= h($m['mac']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php if (!empty($stack['ports'])): ?>
        <h3><?= t('Stackportar', 'Stack ports') ?> <small><?= t('uppkopplade', 'up') ?> <?= count(array_filter($stack['ports'], fn($p) => $p['up'])) ?> / <?= count($stack['ports']) ?></small></h3>
        <div class="sc5">
            <table class="card">
                <tr>
                    <th><?= t('Stackport', 'Stack port') ?></th>
                    <th><?= t('Status', 'Status') ?></th>
                    <th><?= t('Granne', 'Neighbour') ?></th>
                </tr>
                <?php foreach ($stack['ports'] as $p): ?>
                    <tr>
                        <td><?= h($p['n']) ?></td>
                        <td class="<?= $p['up'] ? 'okt' : 'badt' ?>"><?= $p['up'] ? 'up' : 'down' ?></td>
                        <td><?= $p['nbr'] !== null ? t('Medlem ', 'Member ') . (int)$p['nbr'] : '–' ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>
<?php endif; ?>
<?php
$alerts = array_values(array_filter($d['health'] ?? [], fn($x) => ($x['k'] ?? '') === 'alert'));
$healthRows = array_values(array_filter($d['health'] ?? [], fn($x) => ($x['k'] ?? '') !== 'alert'));
if ($alerts):
?>
    <h3><?= t('Enhetslarm', 'Device alerts') ?> <small><?= count($alerts) ?></small></h3>
    <div class="sc5">
        <table class="card">
            <tr>
                <th><?= t('Larm', 'Alert') ?></th>
                <th><?= t('Meddelande', 'Message') ?></th>
                <th></th>
            </tr>
            <?php foreach ($alerts as $x): ?>
                <tr class="<?= in_array('h:' . $x['n'], nw_hid($srv), true) ? 'dim' : '' ?>">
                    <td><?= h($x['n']) ?></td>
                    <td class="<?= $x['st'] === 'ok' ? 'okt' : ($x['st'] === 'warn' ? 'warnt' : 'badt') ?>"><?= h($x['txt']) ?></td>
                    <td><?= nw_btn($id, $srv, 'h:' . $x['n']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>
<?php checks_panel($srv); ?>
<?php if(!$isst&&($srv['nw_role']??'')!=='ap'&&(json_decode((string)$srv['nw_conn'],true)['snmp']??'')!=='none'): ?>
<h3><?= t('Routingtabell','Routing table') ?></h3>
<div class="card" id="rtbox"><p class="mut" style="margin-top:0"><?= t('Hämtas direkt från enheten via SNMP (IP-FORWARD-MIB) när du klickar, och sparas inte. Stora tabeller kan ta en stund.','Fetched straight from the device over SNMP (IP-FORWARD-MIB) when you click, and not stored. Large tables can take a while.') ?></p>
<p><button type="button" class="btn" id="rtgo"><?= t('Hämta routingtabell','Fetch routing table') ?></button> <input id="rtq" placeholder="<?= h(t('Filtrera (adress, gateway, interface, protokoll)','Filter (address, gateway, interface, protocol)')) ?>" style="display:none;width:320px"> <span id="rtmsg" class="mut"></span></p>
<div class="sc5" id="rtt" style="max-height:420px"></div></div>
<script nonce="<?= CSPN ?>">(function(){var go=document.getElementById('rtgo'),msg=document.getElementById('rtmsg'),box=document.getElementById('rtt'),q=document.getElementById('rtq'),R=[],en=LANG==='en';
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function draw(){var f=q.value.toLowerCase(),rows=R.filter(function(r){return!f||(r.dst+'/'+r.len+' '+r.gw+' '+r['if']+' '+r.proto+' '+r.type).toLowerCase().indexOf(f)>=0});
 var h='<table class="card"><tr><th>'+(en?'Destination':'Destination')+'</th><th>Gateway</th><th>Interface</th><th>'+(en?'Protocol':'Protokoll')+'</th><th>'+(en?'Type':'Typ')+'</th><th>Metric</th></tr>';
 rows.forEach(function(r){h+='<tr><td style="white-space:nowrap">'+esc(r.dst)+'/'+r.len+'</td><td>'+esc(r.gw&&r.gw!=='0.0.0.0'?r.gw:'–')+'</td><td>'+esc(r['if']||'–')+'</td><td>'+esc(r.proto||'–')+'</td><td>'+esc(r.type||'–')+'</td><td>'+(r.metric===null?'–':r.metric)+'</td></tr>'});
 box.innerHTML=h+'</table>'}
go.onclick=function(){go.disabled=true;msg.className='mut';msg.textContent=en?'Fetching…':'Hämtar…';box.innerHTML='';
 fetch('api/routes.php?id=<?= $id ?>',{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(d){go.disabled=false;if(!d.ok){msg.className='badt';msg.textContent=d.error;return}
  R=d.routes;var def=R.filter(function(r){return r.dst==='0.0.0.0'&&r.len===0})[0];msg.className='mut';msg.textContent=d.n+(en?' routes':' rutter')+(d.truncated?(en?' (list cut off)':' (listan avkortad)'):'')+(def?' · '+(en?'default route via ':'default route via ')+(def.gw&&def.gw!=='0.0.0.0'?def.gw:(def['if']||'?')):(en?' · no default route':' · ingen default route'));q.style.display='';draw()}).catch(function(){go.disabled=false;msg.className='badt';msg.textContent=en?'Request failed':'Anropet misslyckades'})};
q.oninput=draw})();</script>
<?php endif; ?>
<?php
if(!empty($d['meraki']['devs'])): $mkd=$d['meraki']['devs'];
$mkoff=count(array_filter($mkd,fn($x)=>!$x['on']));
?><h3><?= t('Meraki-enheter','Meraki devices') ?> <small><?= h($d['meraki']['org']?:'') ?> · <?= count($mkd)-$mkoff ?>/<?= count($mkd) ?> online<?= $mkoff?' · '.$mkoff.' offline':'' ?></small></h3><div class="sc5"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Nätverk','Network') ?></th><th><?= t('Modell','Model') ?></th><th>Status</th><th><?= t('Klienter','Clients') ?></th><th><?= t('Publik IP','Public IP') ?></th><th><?= t('Serienummer','Serial') ?></th><th><?= t('Senast sedd','Last seen') ?></th><th></th></tr>
<?php foreach($mkd as $x): ?><tr class="<?= in_array('h:'.$x['n'],nw_hid($srv),true)?'dim':'' ?>"><td><?= h($x['n']) ?></td><td><?= h($x['net']) ?></td><td><?= h($x['pc']?:$x['ds']) ?></td><td class="<?= $x['on']?'okt':'badt' ?>"><?= $x['on']?'online':'offline' ?></td><td><?= $x['cl']!==null?(int)$x['cl']:'–' ?></td><td><?= h($x['ip']?:'–') ?></td><td><?= h($x['sn']?:'–') ?></td><td><?= h($x['ct']?:'–') ?></td><td><?= nw_btn($id,$srv,'h:'.$x['n']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php
if(!empty($d['wifi'])): $wf=$d['wifi'];
$bn=['ng'=>'2.4 GHz','na'=>'5 GHz','6e'=>'6 GHz'];
$wg=[];
foreach($wf['ssids']??[] as $x){
    $k=$x['n']!==''?$x['n']:'–';
    $wg[$k]=$wg[$k]??['c'=>0,'r'=>[],'ch'=>[]];
    $wg[$k]['c']+=(int)$x['c'];
    $rb=$bn[$x['r']]??$x['r'];
    if($rb!==''&&!in_array($rb,$wg[$k]['r'],true)) $wg[$k]['r'][]=$rb;
    if($x['ch']!==null&&!in_array((int)$x['ch'],$wg[$k]['ch'],true)) $wg[$k]['ch'][]=(int)$x['ch'];
}
uasort($wg,fn($a,$b)=>$b['c']<=>$a['c']);
?><h3>Wi-Fi <small><?= isset($wf['clients'])?(int)$wf['clients'].' '.t('klienter','clients'):'' ?></small></h3><div class="sc5"><table class="card"><tr><th>SSID</th><th><?= t('Radio','Radio') ?></th><th><?= t('Kanal','Channel') ?></th><th><?= t('Klienter','Clients') ?></th></tr>
<?php foreach($wg as $k=>$x): ?><tr><td><?= h($k) ?></td><td><?= h(implode(' + ',$x['r'])?:'–') ?></td><td><?= h(implode(', ',$x['ch'])?:'–') ?></td><td><?= (int)$x['c'] ?></td></tr><?php endforeach; ?></table></div>
<?php if(!empty($wf['radios'])): ?><div class="sc5"><table class="card"><tr><th><?= t('Radio','Radio') ?></th><th><?= t('Band','Band') ?></th><th><?= t('Kanalbelastning','Channel utilisation') ?></th></tr>
<?php foreach($wf['radios'] as $x): ?><tr><td><?= h($x['n']) ?></td><td><?= h($x['b']?:'–') ?></td><td class="<?= $x['cu']!==null&&$x['cu']>=85?'badt':($x['cu']!==null&&$x['cu']>=70?'warnt':'') ?>"><?= $x['cu']!==null?round($x['cu']).' %':'–' ?></td></tr><?php endforeach; ?></table></div><?php
endif;
endif;
?>
<?php if(nw_has_disks($srv['nw_role'])&&!empty($d['disks'])): ?><h3><?= t('Volymer','Volumes') ?></h3><div class="sc5"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Använt','Used') ?></th><th><?= t('Ledigt','Free') ?></th><th><?= t('Totalt','Total') ?></th><th>%</th><th></th></tr>
<?php foreach($d['disks'] as $x): $p=$x['t']>0?round(($x['t']-$x['f'])/$x['t']*100):0; ?><tr class="<?= in_array('v:'.$x['n'],nw_hid($srv),true)?'dim':'' ?>"><td><?= h($x['full']?:$x['n']) ?></td><td><?= gb($x['t']-$x['f']) ?></td><td><?= gb($x['f']) ?></td><td><?= gb($x['t']) ?></td><td class="<?= $p>=90?'badt':($p>=80?'warnt':'') ?>"><?= $p ?>%</td><td><?= nw_btn($id,$srv,'v:'.$x['n']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if($isst&&!empty($healthRows)): ?><h3><?= t('Lagringsstatus','Storage health') ?> <small>RAID / pool / <?= t('volym','volume') ?></small></h3><div class="sc5"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Typ','Type') ?></th><th>Status</th><th></th></tr>
<?php foreach($healthRows as $x): ?><tr class="<?= in_array('h:'.$x['n'],nw_hid($srv),true)?'dim':'' ?>"><td><?= h($x['n']) ?></td><td><?= h($x['k']) ?></td><td class="<?= $x['st']==='ok'?'okt':($x['st']==='warn'?'warnt':'badt') ?>"><?= h($x['txt']) ?></td><td><?= nw_btn($id,$srv,'h:'.$x['n']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if($isst&&!empty($d['smart'])): ?><h3>SMART <small><?= t('diskhälsa','disk health') ?></small></h3><div class="sc5"><table class="card"><tr><th><?= t('Disk','Drive') ?></th><th><?= t('Modell','Model') ?></th><th><?= t('Serienummer','Serial') ?></th><th><?= t('Hälsa','Health') ?></th><th><?= t('Temp','Temp') ?></th><th><?= t('Drifttimmar','Power-on h') ?></th><th>Reallocated</th><th>Pending</th><th></th></tr>
<?php foreach($d['smart'] as $x): $cl=$x['st']==='ok'?'okt':($x['st']==='unk'?'':'badt'); ?><tr class="<?= in_array('s:'.$x['n'],nw_hid($srv),true)?'dim':'' ?>"><td><?= h($x['n']) ?></td><td><?= h($x['model']?:'–') ?></td><td><?= h($x['serial']?:'–') ?></td><td class="<?= $cl ?>"><?= $x['st']==='ok'?'OK':($x['st']==='fail'?t('Fel','Failing'):($x['st']==='warn'?t('Varning','Warning'):'–')) ?></td><td><?= $x['temp']!==null?$x['temp'].' °C':'–' ?></td><td><?= $x['poh']!==null?number_format($x['poh'],0,'',' '):'–' ?></td><td><?= $x['realloc']??'–' ?></td><td><?= $x['pend']??'–' ?></td><td><?= nw_btn($id,$srv,'s:'.$x['n']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php
if(is_admin()&&($srv['nw_role']??'')==='bmc'){
    echo '<p class="mut" style="margin:10px 0">'.t('Felsökning – SNMP-walk (öppnas som text): ','Troubleshooting – SNMP walk (opens as text): ').'<a href="api/snmpwalk.php?id='.$id.'&oid=1.3.6.1.2.1.99.1.1.1" target="_blank">ENTITY-SENSOR</a> · <a href="api/snmpwalk.php?id='.$id.'&oid=1.3.6.1.4.1" target="_blank">Enterprise (1.3.6.1.4.1)</a> · <form method="get" action="api/snmpwalk.php" target="_blank" style="display:inline"><input type="hidden" name="id" value="'.$id.'"><input name="oid" size="26" placeholder="OID, t.ex. 1.3.6.1.4.1.2011"> <button class="btn sm">Walk</button></form></p>';
}
if($tp||!empty($d['fans'])||!empty($d['psu'])||!empty($d['pwr'])||!empty($d['volts'])){
    echo '<h3>'.t('Maskinvara','Hardware').'</h3><div class="sc5"><table class="card"><tr><th>'.t('Sensor','Sensor').'</th><th>'.t('Typ','Type').'</th><th>'.t('Värde / status','Value / status').'</th><th></th></tr>';
    foreach($tp as $x) echo '<tr><td>'.h($x['n']).'</td><td>'.t('Temperatur','Temperature').'</td><td class="'.($x['v']>=75?'badt':'').'">'.round($x['v']).' °C</td><td></td></tr>';
    foreach(($d['fans']??[]) as $x){
        $hd=in_array($x['n'],nw_hid($srv),true);
        echo '<tr class="'.($hd?'dim':'').'"><td>'.h($x['n']).'</td><td>'.t('Fläkt','Fan').'</td><td class="'.(!empty($x['ok'])?'okt':'badt').'">'.(!empty($x['ok'])?'OK':t('Fel','Fault')).(isset($x['rpm'])?' · '.(int)$x['rpm'].' rpm':'').(isset($x['pct'])?' · '.(int)$x['pct'].' %':'').'</td><td>'.(is_admin()?fbtn('toggle_sensor',$id,$hd?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),$hd?'':'danger','','<input type="hidden" name="key" value="'.h($x['n']).'">'):'').'</td></tr>';
    }
    foreach(($d['psu']??[]) as $x){
        $hd=in_array($x['n'],nw_hid($srv),true);
        echo '<tr class="'.($hd?'dim':'').'"><td>'.h($x['n']).'</td><td>'.t('Nätdel','Power supply').'</td><td class="'.(!empty($x['ok'])?'okt':'badt').'">'.(!empty($x['ok'])?'OK':t('Fel','Fault')).(!empty($x['w'])?' · '.round($x['w']).' W':'').'</td><td>'.(is_admin()?fbtn('toggle_sensor',$id,$hd?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),$hd?'':'danger','','<input type="hidden" name="key" value="'.h($x['n']).'">'):'').'</td></tr>';
    }
    foreach(($d['pwr']??[]) as $x) echo '<tr><td>'.h($x['n']).'</td><td>'.t('Effekt','Power').'</td><td>'.round($x['v'],1).' W</td><td></td></tr>';
    foreach(($d['volts']??[]) as $x) echo '<tr><td>'.h($x['n']).'</td><td>'.t('Spänning','Voltage').'</td><td>'.round($x['v'],2).' V</td><td></td></tr>';
    echo '</table></div>';
}
?>
<h3><?= t('CPU- och minnesbelastning över tid','CPU and memory load over time') ?></h3>
<div class="card"><div class="rng"><?php foreach(['24h'=>'24h','7d'=>t('7 dagar','7 days'),'30d'=>t('30 dagar','30 days'),'all'=>t('Allt','All time')] as $k=>$n) echo '<button type="button" class="btn sm'.($k==='24h'?' on':'').'" data-r="'.$k.'">'.$n.'</button>'; ?></div>
<div class="g2"><div><div class="sec">CPU</div><div id="ch-cpu"></div><div id="lg-cpu" class="sub"></div></div><div><div class="sec"><?= t('Minne','Memory') ?></div><div id="ch-mem"></div><div id="lg-mem" class="sub"></div></div></div></div>
<script src="assets/chart.js"></script>
<script nonce="<?= CSPN ?>">
(function () {
    var S = [
        ['cpu', '#60a5fa', 'CPU'],
        ['mem', '#c084fc', T('Minne', 'Memory')]
    ];
    function st(p, k) {
        var v = p
                .map(function (x) {
                    return x[k];
                })
                .filter(function (x) {
                    return x != null;
                }),
            m = p
                .map(function (x) {
                    return x[k + '_max'];
                })
                .filter(function (x) {
                    return x != null;
                });
        return v.length
            ? T('snitt', 'avg') +
                  ' ' +
                  (
                      v.reduce(function (a, b) {
                          return a + b;
                      }, 0) / v.length
                  ).toFixed(1) +
                  '% · max ' +
                  Math.max.apply(null, m).toFixed(1) +
                  '%'
            : '';
    }
    function go(r) {
        $.getJSON('api/load.php', { server: <?= $id ?>, range: r }, function (d) {
            S.forEach(function (x) {
                mountChart(document.getElementById('ch-' + x[0]), d.points, [{ k: x[0], c: x[1], n: x[2] }], {
                    fit: true,
                    h: 150,
                    interactive: true
                });
                $('#lg-' + x[0]).text(st(d.points, x[0]));
            });
        });
    }
    $('.rng .btn').on('click', function () {
        $('.rng .btn').removeClass('on');
        $(this).addClass('on');
        go($(this).data('r'));
    });
    go('24h');
})();
</script>
<?php
$poeP=$d['poe']['ports']??[];
$hasPoe=!empty($poeP);
$nq=db()->prepare('SELECT * FROM net_if WHERE server_id=? ORDER BY name');
$nq->execute([$id]);
$nifs=$nq->fetchAll();
usort($nifs,function($a,$b){
    return strnatcasecmp((string)($a['name']?:$a['descr']),(string)($b['name']?:$b['descr']))?:((int)$a['if_index']<=>(int)$b['if_index']);
    });
if($nifs):
?>
<h3><?= t('Interface','Interfaces') ?></h3>
<div class="sc5"><table class="card"><tr><th>Interface</th><th>Status</th><th><?= t('Hastighet','Speed') ?></th><th>MAC</th><th>IP</th><th><?= t('Trafik in','Traffic in') ?></th><th><?= t('Trafik ut','Traffic out') ?></th><th><?= t('Fel/min','Errors/min') ?></th><th><?= t('Tappade/min','Dropped/min') ?></th><th>CRC/min</th><?php if($hasPoe): ?><th>PoE</th><?php endif; ?><th></th></tr>
<?php
foreach($nifs as $nf): $isup=(int)$nf['oper']===1;
$dis=(int)$nf['admin']===2;
?>
<tr class="<?= $dis?'dim':'' ?>"><td><?= h($nf['name']) ?><?= $nf['alias']?' <small>('.h($nf['alias']).')</small>':'' ?></td><td class="<?= $isup?'okt':($dis?'':'badt') ?>"><?= $isup?'up':($dis?t('avstängd','disabled'):'down') ?></td><td><?= (int)$nf['speed_mbps']>=1000?round($nf['speed_mbps']/1000,1).' Gb/s':((int)$nf['speed_mbps']>0?$nf['speed_mbps'].' Mb/s':'–') ?></td><td><?= h($nf['mac']?:'–') ?></td><td><?= h(($nf['ips']??'')?:'–') ?></td><td><?= fmt_bps($nf['rate_in']) ?></td><td><?= fmt_bps($nf['rate_out']) ?></td><td><?= $nf['err_pm']===null?'–':round($nf['err_pm'],1) ?></td><td><?= $nf['disc_pm']===null?'–':round($nf['disc_pm'],1) ?></td><td><?= !isset($nf['crc_pm'])||$nf['crc_pm']===null?'–':round($nf['crc_pm'],1) ?></td><?php
if($hasPoe): $pp=$poeP[$nf['if_index']]??null;
$ps=$pp['s']??0;
?><td class="<?= $ps===3?'okt':(in_array($ps,[4,6],true)?'badt':'') ?>"><?= $pp===null?'–':($ps===3?t('levererar','delivering'):(in_array($ps,[4,6],true)?t('fel','fault'):($ps===2&&($pp['a']??1)?t('söker','searching'):t('av','off')))).(isset($pp['w'])&&$ps===3?' · '.rtrim(rtrim(number_format($pp['w'],1,'.',''),'0'),'.').' W':'') ?></td><?php endif; ?><td><?= if_btn($id,$srv,if_key($nf)) ?></td></tr>
<?php endforeach; ?></table></div>
<div class="card"><div class="rngn"><select id="nif"><?php foreach($nifs as $nf) echo '<option value="'.(int)$nf['if_index'].'">'.h($nf['name']).'</option>'; ?></select><?php foreach(['24h'=>'24h','7d'=>t('7 dagar','7 days'),'30d'=>t('30 dagar','30 days'),'all'=>t('Allt','All time')] as $rk=>$rn) echo '<button type="button" class="btn sm'.($rk==='24h'?' on':'').'" data-r="'.$rk.'">'.$rn.'</button>'; ?></div>
<div class="g2"><div><div class="sec"><?= t('Trafik','Traffic') ?> <span style="color:#60a5fa">■ <?= t('In','In') ?></span> <span style="color:#34d399">■ <?= t('Ut','Out') ?></span></div><div id="nt"></div></div>
<div><div class="sec"><?= t('Per minut','Per minute') ?> <span style="color:#f87171">■ <?= t('Fel','Errors') ?></span> <span style="color:#fbbf24">■ <?= t('Tappade paket','Dropped packets') ?></span></div><div id="ne"></div></div></div></div>
<script nonce="<?= CSPN ?>">
(function () {
    var R = '24h';
    function go() {
        $.getJSON('api/net.php', { server: <?= $id ?>, ifx: $('#nif').val(), range: R }, function (d) {
            mountChart(
                document.getElementById('nt'),
                d.points,
                [
                    { k: 'inb', c: '#60a5fa', n: T('In', 'In') },
                    { k: 'outb', c: '#34d399', n: T('Ut', 'Out') }
                ],
                { fit: true, h: 150, interactive: true, auto: true, fmt: fmtBps }
            );
            mountChart(
                document.getElementById('ne'),
                d.points,
                [
                    { k: 'err', c: '#f87171', n: T('Fel', 'Errors') },
                    { k: 'disc', c: '#fbbf24', n: T('Tappade', 'Dropped') }
                ],
                { fit: true, h: 150, interactive: true, auto: true, fmt: fmtPm }
            );
        });
    }
    $('#nif').on('change', go);
    $('.rngn .btn').on('click', function () {
        $('.rngn .btn').removeClass('on');
        $(this).addClass('on');
        R = $(this).data('r');
        go();
    });
    go();
})();
</script>
<?php endif; ?>
<?php bottom();
