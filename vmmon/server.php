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
$st=db()->prepare('SELECT * FROM servers WHERE id=?');
$st->execute([$id]);
$srv=$st->fetch();
if(!$srv) exit(t('Servern finns inte','Server not found'));
if($srv['is_services']){
    header('Location: services.php');
    exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    if(server_box_post($id)){
        header('Location: '.$_SERVER['REQUEST_URI']);
        exit;
    }
    if_post($id);
    checks_post($id);
    header("Location: server.php?id=$id");
    exit;
}
$cs=db()->query("SELECT * FROM server_checks WHERE server_id=$id ORDER BY ".chk_ord())->fetchAll();
$inf=$srv['info']?json_decode($srv['info'],true):[];
function fmt_up($s){
    $d=floor($s/86400);
    $hh=floor($s%86400/3600);
    $m=floor($s%3600/60);
    return ($d?"$d ".t('dagar','days').' ':'')."$hh h $m min";
}
$ptitle=srv_title($srv);
tc_auto_start('server');
top($ptitle);
flash();
?>
<h2><?= dev_icon_html($srv,$inf) ?><?= h($ptitle) ?></h2>
<?php server_box($srv); ?>
<?php
$mt=$inf['mem_total']??null;
$inferred=($inf['os_src']??'')==='inferred';
$rows=[[t('Adress','Address'),$srv['host']],[t('Hostname','Hostname'),$inf['hostname']??null],['OS',($inf['os']??$srv['os_info']).($inferred?' ≈':'')],[t('Virtuell maskin','Virtual machine'),($vz=srv_virt($srv,$inf))?trim(($vz['t']?:$vz['hv']?:t('Ja','Yes')).($vz['h']?' · '.t('på ','on ').$vz['h']:'')):null],[t('Kernel / build','Kernel / build'),$inf['kernel']??null],[t('CPU-modell','CPU model'),$inf['cpu_model']??null],[t('CPU-kärnor','CPU cores'),$inf['cores']??null],[t('Minne totalt','Total memory'),$mt?round($mt/1073741824,1).' GB':null],['Uptime',isset($inf['uptime'])?fmt_up($inf['uptime']):null],[t('IP-adresser','IP addresses'),($oip=array_values(array_filter((array)($inf['ips']??[]),fn($x)=>trim((string)$x)!==trim((string)$srv['host']))))?implode(', ',$oip):null],[t('Processer','Processes'),$inf['procs']??null],[t('Inloggade användare','Logged-in users'),$inf['users']??null],[t('Plats','Location'),$inf['location']??null],[t('Kontakt','Contact'),$inf['contact']??null],[t('Systembeskrivning','System description'),$srv['os_full']],['sysObjectID',$inf['oid']??null]];
if(!empty($inf['hv'])){
    $hvv=$inf['hv'];
    $run=count(array_filter($hvv['vms'],fn($x)=>in_array($x['state']??'',['poweredon','running'],true)));
    $rows[]=[t('Hypervisor','Hypervisor'),$hvv['product']];
    if(($hvv['type']??'')!=='pbs') $rows[]=[t('Virtuella maskiner','Virtual machines'),$run.' '.t('igång','running').(count($hvv['vms'])>$run?' / '.count($hvv['vms']).' '.t('totalt','total'):'')];
}
if(!empty($inf['ha'])) foreach(['state'=>t('Home Assistant: status','Home Assistant: state'),'supported'=>t('Home Assistant: supported','Home Assistant: supported'),'homeassistant_version'=>'Home Assistant Core','hassos_version'=>'Home Assistant OS','supervisor_version'=>'Supervisor','docker_version'=>'Docker'] as $hk=>$hl) if(isset($inf['ha'][$hk])) $rows[]=[$hl,$inf['ha'][$hk]];
if(!empty($inf['sessions'])) $rows[]=[t('Inloggade användare (namn)','Logged-on users (names)'),implode(', ',array_slice($inf['sessions'],0,30))];
foreach(($inf['custom']??[]) as $cv) $rows[]=[($cv['name']?:$cv['oid']),$cv['value']??'–'];
$rows[]=[t('Enhetsgrupper','Device groups'),implode(', ',dg_map()[(int)$srv['id']]??[])?:'–'];
$rows[]=[t('Kommentar','Comment'),$srv['comment']??null];
if($inf||$srv['os_full']){
    echo '<dl class="card info">';
    foreach($rows as [$l,$x]) if($x!==null&&$x!=='') echo '<dt>'.h($l).'</dt><dd>'.h($x).'</dd>';
    echo '</dl>';
}
else echo '<dl class="card info"><dt>'.t('Adress','Address').'</dt><dd>'.h($srv['host']).'</dd><dt>'.t('Enhetsgrupper','Device groups').'</dt><dd>'.h(implode(', ',dg_map()[(int)$srv['id']]??[])?:'–').'</dd>'.(trim((string)($srv['comment']??''))!==''?'<dt>'.t('Kommentar','Comment').'</dt><dd>'.h($srv['comment']).'</dd>':'').'</dl><p class="mut">'.t('Systeminfo visas när en SNMP-check har körts.','System info appears once an SNMP check has run.').'</p>';
?>
<?php checks_panel($srv); ?>
<?php hw_panel($srv); ?>
<?php
$smrows=db()->query('SELECT * FROM server_checks WHERE server_id='.(int)$id)->fetchAll();
$smt=srv_smart($inf,$smrows,(int)$id);
if(!$smt) foreach($smrows as $c) if($c['source']==='pbs'&&$c['last_data']){
    $pj=json_decode($c['last_data'],true);
    if(!empty($pj['pbs']['smart_err'])) echo '<p class="card mut">SMART: '.h($pj['pbs']['smart_err']).' – '.t('PBS kräver Sys.Audit på /system/disks för användaren och token.','PBS needs Sys.Audit on /system/disks for the user and token.').'</p>';
}
if($smt):
?><h3>SMART <small><?= t('diskhälsa','disk health') ?></small></h3>
<div class="sc5"><table class="card"><tr><th><?= t('Disk','Drive') ?></th><th><?= t('Modell','Model') ?></th><th><?= t('Serienummer','Serial') ?></th><th><?= t('Hälsa','Health') ?></th><th><?= t('Temp','Temp') ?></th><th><?= t('Drifttimmar','Power-on h') ?></th><th>Reallocated</th><th>Pending</th></tr>
<?php foreach($smt as $x): $cl=$x['st']==='ok'?'okt':($x['st']==='unk'?'':'badt'); ?><tr><td><?= h($x['n']) ?></td><td><?= h($x['model']?:'–') ?></td><td><?= h($x['serial']?:'–') ?></td><td class="<?= $cl ?>"><?= $x['st']==='ok'?'OK':($x['st']==='fail'?t('Fel','Failing'):($x['st']==='warn'?t('Varning','Warning'):'–')) ?></td><td><?= $x['temp']!==null?$x['temp'].' °C':'–' ?></td><td><?= $x['poh']!==null?number_format($x['poh'],0,'',' '):'–' ?></td><td class="<?= ($x['realloc']??0)>0?'badt':'' ?>"><?= $x['realloc']??'–' ?></td><td class="<?= ($x['pend']??0)>0?'badt':'' ?>"><?= $x['pend']??'–' ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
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
foreach($cs as $dc){
    if(!($dc['source']==='docker'||($dc['source']==='zabbix'&&$dc['kind']==='docker_containers'))||!$dc['last_data']) continue;
    $dkd=json_decode($dc['last_data'],true)['docker']??null;
    if(!$dkd||empty($dkd['containers'])) continue;
    $ign=dk_ign($dc);
    $rank=function($c){
        return ($c['state']!=='running'||($c['health']??'')==='unhealthy')?0:2;
    };
    $cl=$dkd['containers'];
    usort($cl,fn($a,$b)=>$rank($a)<=>$rank($b)?:strnatcasecmp($a['n'],$b['n']));
?>
<h3>Docker<?= count(array_filter($cs,fn($x)=>$x['source']==='docker'||($x['source']==='zabbix'&&$x['kind']==='docker_containers')))>1?' – '.h($dc['label']):'' ?></h3>
<p class="mut"><?= $dkd['ver']?'v'.h($dkd['ver']).' · ':'' ?><span class="okt"><?= (int)$dkd['run'] ?> <?= t('körs','running') ?></span> · <span class="<?= (int)$dkd['stop']?'badt':'' ?>"><?= (int)$dkd['stop'] ?> <?= t('stoppade','stopped') ?></span><?= !empty($dkd['paused'])?' · '.(int)$dkd['paused'].' '.t('pausade','paused'):'' ?><?= $dkd['images']!==null?' · '.(int)$dkd['images'].' images':'' ?><?= $dc['last_check']?' · '.t('uppdaterad','updated').' '.h($dc['last_check']):'' ?></p>
<div class="sc5" style="max-height:480px"><table class="card"><tr><th><?= t('Container','Container') ?></th><th>Image</th><th><?= t('Läge','State') ?></th><th>Status</th><th><?= t('Portar','Ports') ?></th><?php if(is_admin()) echo '<th></th>'; ?></tr>
<?php
foreach($cl as $c): $ig=in_array($c['n'],$ign,true);
$rk=$rank($c);
$rc=$ig?'dim':(($c['state']==='running'&&($c['health']??'')!=='unhealthy')?((($c['health']??'')==='starting')?'rs-warn':'rs-ok'):($c['state']==='paused'||$c['state']==='restarting'?'rs-warn':'rs-bad'));
?><tr class="<?= $rc ?>"><td><?= h($c['n']) ?><?= $ig?' <small>('.t('ignoreras','ignored').')</small>':'' ?></td><td><?= h($c['img']) ?></td><td class="<?= $c['state']==='running'?($c['health']==='unhealthy'?'badt':'okt'):($ig?'':($c['state']==='paused'?'warnt':'badt')) ?>"><?= h($c['state']?:'?') ?><?= $c['health']?' · '.h($c['health']):'' ?></td><td><?= h($c['status']) ?></td><td class="det"><?= h(implode(', ',$c['ports']??[])?:'–') ?></td><?php if(is_admin()): ?><td><?= fbtn('dk_hide',$dc['id'],$ig?t('Ta med på dash','Include on dash'):t('Undanta från dash','Exclude from dash'),$ig?'':'danger','','<input type="hidden" name="n" value="'.h($c['n']).'">') ?></td><?php endif; ?></tr><?php endforeach; ?></table></div>
<?php } ?>
<?php
foreach($cs as $hc){
    if($hc['source']!=='ha'||!$hc['last_data']) continue;
    $ha=json_decode($hc['last_data'],true)['ha']??null;
    if(!$ha) continue;
    $mx=fn($n,$t)=>'<div><b>'.h((string)$n).'</b>'.h($t).'</div>';
    $op=$ha['opt']??['sum','upd','un','att','per','svc','log','ent'];
    $ho=fn($k)=>in_array($k,$op,true);
    $hst=$ho('sum')||$ho('upd')||$ho('un')||$ho('att')||$ho('per')||$ho('ent');
?>
<h3>Home Assistant<?= count(array_filter($cs,fn($x)=>$x['source']==='ha'))>1?' – '.h($hc['label']):'' ?></h3>
<p class="mut"><?= $ha['ver']?'v'.h($ha['ver']).' · ':'' ?><span class="<?= strtoupper($ha['state'])==='RUNNING'?'okt':'badt' ?>"><?= h($ha['state']?:'–') ?></span><?= $ha['loc']?' · '.h($ha['loc']):'' ?><?= $ha['tz']?' · '.h($ha['tz']):'' ?> · <?= (int)$ha['comp'] ?> <?= t('integrationer/komponenter','integrations/components') ?><?= $ha['safe']?' · <span class="badt">'.t('säkert läge','safe mode').'</span>':'' ?><?= $hc['last_check']?' · '.t('uppdaterad','updated').' '.h($hc['last_check']):'' ?></p>
<div class="sum" style="margin-bottom:12px"><?= $mx($ha['comp'],' '.t('Komponenter','Components')) ?><?php
if($hst) echo $mx($ha['ent_total'],' '.t('Entiteter','Entities'));
if($ho('upd')) echo $mx($ha['upd_n']??count($ha['upd']),' '.t('Uppdateringar','Updates'));
if($ho('un')) echo $mx($ha['un_n'],' '.t('Otillgängliga','Unavailable'));
if($ho('sum')) echo $mx($ha['auto']['on'].'/'.$ha['auto']['t'],' '.t('Automationer på','Automations on')).$mx($ha['light']['on'].'/'.$ha['light']['t'],' '.t('Lampor tända','Lights on')).$mx($ha['sw']['on'].'/'.$ha['sw']['t'],' '.t('Brytare på','Switches on'));
if($ho('svc')) echo $mx($ha['svc_n'],' '.t('Tjänster','Services').' ('.$ha['svc_dom'].' '.t('domäner','domains').')').$mx($ha['ev_l'],' '.t('Händelselyssnare','Event listeners'));
if($ho('log')) echo $mx($ha['log_e'].' / '.$ha['log_w'],' '.t('Fel / varningar i loggen','Log errors / warnings'));
?></div>
<?php if($ha['url_i']||$ha['url_e']): ?><p class="mut"><?= $ha['url_i']?t('Intern URL','Internal URL').': '.h($ha['url_i']).' ':'' ?><?= $ha['url_e']?'· '.t('Extern URL','External URL').': '.h($ha['url_e']):'' ?></p><?php endif; ?>
<?php if($ha['upd']): ?><h4><?= t('Uppdateringar tillgängliga','Updates available') ?> (<?= count($ha['upd']) ?>)</h4><div class="tw"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Installerad','Installed') ?></th><th><?= t('Ny version','Latest') ?></th></tr><?php foreach($ha['upd'] as $x): ?><tr class="rs-warn"><td><?= h($x['n']) ?></td><td><?= h($x['a']) ?></td><td><?= h($x['b']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if($ho('un')&&$ha['un']): ?><h4><?= t('Otillgängliga entiteter','Unavailable entities') ?> (<?= (int)$ha['un_n'] ?>)</h4><div class="sc5" style="max-height:260px"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th>Entity ID</th></tr><?php foreach($ha['un'] as $x): ?><tr class="rs-bad"><td><?= h($x['n']) ?></td><td class="det"><?= h($x['i']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if($ho('att')&&$ha['bat']): ?><h4><?= t('Lågt batteri','Low battery') ?> (<?= count($ha['bat']) ?>)</h4><div class="tw"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Nivå','Level') ?></th></tr><?php foreach($ha['bat'] as $x): ?><tr class="<?= $x['v']!==null&&$x['v']<=10?'rs-bad':'rs-warn' ?>"><td><?= h($x['n']) ?></td><td><?= $x['v']===null?t('lågt','low'):h($x['v']).' %' ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if($ho('att')&&$ha['prob']): ?><h4><?= t('Aktiva problem-/säkerhetssensorer','Active problem/safety sensors') ?> (<?= count($ha['prob']) ?>)</h4><div class="tw"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Typ','Type') ?></th></tr><?php foreach($ha['prob'] as $x): ?><tr class="rs-bad"><td><?= h($x['n']) ?></td><td><?= h($x['k']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if($ha['per']): ?><h4><?= t('Personer','People') ?></h4><div class="tw"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Plats','Location') ?></th></tr><?php foreach($ha['per'] as $x): ?><tr><td><?= h($x['n']) ?></td><td class="<?= $x['s']==='home'?'okt':'' ?>"><?= h($x['s']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if($ha['log']): ?><h4><?= t('Felloggen (senaste fel och varningar)','Error log (latest errors and warnings)') ?></h4><pre class="card" style="max-height:260px;overflow:auto;white-space:pre-wrap;word-break:break-word;font-size:12px;padding:10px"><?= h(implode("\n",$ha['log'])) ?></pre><?php endif; ?>
<?php if($ho('ent')&&$ha['ents']): ?><h4><?= t('Alla entiteter','All entities') ?> (<?= (int)$ha['ent_total'] ?>)</h4>
<div class="inline" style="margin-bottom:8px"><input type="search" id="haq" placeholder="<?= h(t('Sök entitet, namn eller läge…','Search entity, name or state…')) ?>" style="min-width:260px"><select id="had"><option value=""><?= t('Alla domäner','All domains') ?></option><?php foreach($ha['dom'] as $dn=>$dc2) echo '<option value="'.h($dn).'">'.h($dn).' ('.(int)$dc2.')</option>'; ?></select><span class="mut" id="han"></span></div>
<div class="sc5" style="max-height:520px"><table class="card" id="hat"><tr><th><?= t('Entitet','Entity') ?></th><th><?= t('Namn','Name') ?></th><th><?= t('Läge','State') ?></th><th><?= t('Ändrad','Changed') ?></th></tr>
<?php foreach($ha['ents'] as $x): $bad=$x['s']==='unavailable'; ?><tr data-d="<?= h(strstr($x['i'],'.',true)) ?>" data-t="<?= h(strtolower($x['i'].' '.$x['n'].' '.$x['s'])) ?>"<?= $bad?' class="dim"':'' ?>><td class="det"><?= h($x['i']) ?></td><td><?= h($x['n']) ?></td><td class="<?= $bad?'badt':'' ?>"><?= h($x['s'].($x['u']&&$x['s']!=='unavailable'&&$x['s']!=='unknown'?' '.$x['u']:'')) ?></td><td><?= h($x['c']) ?></td></tr><?php endforeach; ?></table></div>
<script nonce="<?= CSPN ?>">
(function () {
    var q = document.getElementById('haq'),
        d = document.getElementById('had'),
        n = document.getElementById('han'),
        rs = [].slice.call(document.querySelectorAll('#hat tr[data-d]'));
    function f() {
        var s = q.value.toLowerCase().trim(),
            dm = d.value,
            c = 0;
        rs.forEach(function (r) {
            var on = (!dm || r.dataset.d === dm) && (!s || r.dataset.t.indexOf(s) >= 0);
            r.style.display = on ? '' : 'none';
            if (on) c++;
        });
        n.textContent = c + ' / ' + rs.length;
    }
    q.oninput = d.onchange = f;
    f();
})();
</script>
<?php
endif;
}
?>
<?php
$nq=db()->prepare('SELECT * FROM net_if WHERE server_id=? ORDER BY name');
$nq->execute([$id]);
$nifs=$nq->fetchAll();
usort($nifs,function($a,$b){
    return strnatcasecmp((string)($a['name']?:$a['descr']),(string)($b['name']?:$b['descr']))?:((int)$a['if_index']<=>(int)$b['if_index']);
    });
if($nifs):
?>
<h3><?= t('Nätverk','Network') ?></h3>
<div class="sc5"><table class="card"><tr><th>Interface</th><th>Status</th><th><?= t('Hastighet','Speed') ?></th><th>MAC</th><th>IP</th><th><?= t('Trafik in','Traffic in') ?></th><th><?= t('Trafik ut','Traffic out') ?></th><th><?= t('Fel/min','Errors/min') ?></th><th><?= t('Tappade/min','Dropped/min') ?></th><th>CRC/min</th><th></th></tr>
<?php
foreach($nifs as $nf): $isup=(int)$nf['oper']===1;
$dis=(int)$nf['admin']===2;
?>
<tr class="<?= $dis?'dim':'' ?>"><td><?= h($nf['name']) ?><?= $nf['alias']?' <small>('.h($nf['alias']).')</small>':'' ?></td><td class="<?= $isup?'okt':($dis?'':'badt') ?>"><?= $isup?'up':($dis?t('avstängd','disabled'):'down') ?></td><td><?= (int)$nf['speed_mbps']>=1000?round($nf['speed_mbps']/1000,1).' Gb/s':((int)$nf['speed_mbps']>0?$nf['speed_mbps'].' Mb/s':'–') ?></td><td><?= h($nf['mac']?:'–') ?></td><td><?= h(($nf['ips']??'')?:'–') ?></td><td><?= fmt_bps($nf['rate_in']) ?></td><td><?= fmt_bps($nf['rate_out']) ?></td><td><?= $nf['err_pm']===null?'–':round($nf['err_pm'],1) ?></td><td><?= $nf['disc_pm']===null?'–':round($nf['disc_pm'],1) ?></td><td><?= !isset($nf['crc_pm'])||$nf['crc_pm']===null?'–':round($nf['crc_pm'],1) ?></td><td><?= if_btn($id,$srv,if_key($nf)) ?></td></tr>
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
<?php if(!empty($inf['hv']['vms'])): $hvv=$inf['hv']; ?>
<h3><?= t('Virtuella maskiner','Virtual machines') ?> <small><?= h($hvv['product']) ?></small></h3>
<div class="sc5"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th>ID</th><th><?= t('Status','State') ?></th><th>CPU</th><th><?= t('Minne','Memory') ?></th><th><?= t('Gäst-OS','Guest OS') ?></th></tr>
<?php
foreach($hvv['vms'] as $vm): $stt=$vm['state']??'';
$on=in_array($stt,['poweredon','running'],true);
?>
<tr class="<?= $on?'':'dim' ?>"><td><?= h($vm['name']) ?></td><td><?= h($vm['id']??'–') ?></td><td class="<?= $on?'okt':'' ?>"><?= h($stt?:'–') ?></td><td><?= !empty($vm['cpus'])?(int)$vm['cpus']:'–' ?></td><td><?= !empty($vm['mem'])?round($vm['mem']/1024,1).' GB':'–' ?></td><td class="det"><?= h($vm['os']??'–') ?></td></tr>
<?php endforeach; ?></table></div>
<?php endif; ?>
<?php
foreach($cs as $c){
    $d=$c['last_data']?json_decode($c['last_data'],true):null;
    $dl=in_array($c['source'],['snmp','pbs'],true)?($d['disks']??[]):($c['source']==='zabbix'&&$c['kind']==='disk'&&is_array($d)?$d:[]);
    if(!$dl) continue;
    $hid=array_map('strtolower',array_map('trim',explode(',',$c['target'])));
?>
<h3><?= t('Diskar','Disks') ?> – <?= h($c['label']) ?></h3>
<div class="sc5"><table class="card"><tr><th><?= t('Disk','Disk') ?></th><th><?= t('Detaljer','Details') ?></th><th><?= t('Storlek','Size') ?></th><th><?= t('Ledigt','Free') ?></th><th><?= t('Använt','Used') ?></th><th></th></tr>
<?php foreach($dl as $k): $hd=in_array(strtolower($k['n']),$hid,true); ?><tr class="<?= use_cls($k['t']>0?100-$k['f']/$k['t']*100:0,$hd) ?>"><td class="det"><?= h($k['n']) ?><?= $hd?' <small>('.t('dold','hidden').')</small>':'' ?></td><td class="det"><?= h($k['full']??$k['n']) ?></td><td><?= round($k['t']/1073741824,1) ?> GB</td><td><?= round($k['f']/1073741824,1) ?> GB</td><td><?= $k['t']>0?round(100-$k['f']/$k['t']*100,1):0 ?>%</td>
<td><?php if(is_admin()): ?><?= fbtn('toggle_disk',$c['id'],$hd?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),$hd?'':'danger','','<input type="hidden" name="name" value="'.h($k['n']).'">') ?><?php endif; ?></td></tr><?php endforeach; ?></table></div>
<?php
}
foreach($cs as $c){
    if($c['source']!=='pbs'||!$c['last_data']) continue;
    $pd=(json_decode($c['last_data'],true)['pbs']??null);
    if(!$pd) continue;
    $hid=array_map('trim',explode(',',$c['target']));
    $TY=['backup'=>'Backup','prune'=>'Prune','prunejob'=>'Prune','verificationjob'=>'Verify','verify'=>'Verify','garbage_collection'=>t('Skräpsamling','Garbage collection'),'syncjob'=>'Sync','sync'=>'Sync'];
    $SL=['ok'=>['OK','okt'],'warn'=>[t('Varning','Warning'),''],'fail'=>[t('Misslyckades','Failed'),'badt'],'run'=>[t('Pågår','Running'),'']];
    $ago=function($ts){
        if(!$ts) return '–';
        $m=max(0,(int)round((time()-$ts)/60));
        return date('Y-m-d H:i',$ts).' <small>('.($m<60?$m.' min':($m<2880?round($m/60,1).' h':round($m/1440).' d')).' '.t('sedan','ago').')</small>';
    };
    $btn=function($key,$hd) use($c){
        return is_admin()?fbtn('toggle_disk',$c['id'],$hd?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),$hd?'':'danger','','<input type="hidden" name="name" value="'.h($key).'">'):'';
    };
?>
<h3><?= t('Backupjobb','Backup jobs') ?> – <?= h($c['label']) ?><?= !empty($pd['ver'])?' <small>PBS '.h($pd['ver']).'</small>':'' ?></h3>
<div class="sc5"><table class="card"><tr><th><?= t('Jobb','Job') ?></th><th>Datastore</th><th><?= t('Status senaste körning','Latest run status') ?></th><th><?= t('Senaste körning','Latest run') ?></th><th><?= t('Detaljer','Details') ?></th><th></th></tr>
<?php
foreach($pd['jobs']??[] as $j): $key='job:'.$j['t'].'|'.$j['id'];
$hd=in_array($key,$hid,true);
$sl=$SL[$j['c']]??[$j['c'],''];
?><tr class="<?= $hd?'dim':($j['c']==='fail'?'rs-bad':($j['c']==='warn'?'rs-warn':'rs-ok')) ?>"><td class="det"><?= h($TY[$j['t']]??$j['t']) ?><?= $hd?' <small>('.t('dold','hidden').')</small>':'' ?></td><td class="det"><?= h($j['id']) ?></td><td class="<?= $sl[1] ?>"><?= h($sl[0]) ?></td><td><?= $ago($j['e']) ?></td><td class="det"><?= h($j['m']??'') ?></td><td><?= $btn($key,$hd) ?></td></tr><?php endforeach; ?>
<?php
foreach($pd['stores']??[] as $x): $key='job:latest|'.$x['n'];
$hd=in_array($key,$hid,true);
$old=!$x['e']||(time()-$x['e'])/3600>($pd['hrs']??48);
?><tr class="<?= $hd?'dim':($old?'rs-bad':'rs-ok') ?>"><td class="det"><?= t('Senaste backup','Latest backup') ?><?= $hd?' <small>('.t('dold','hidden').')</small>':'' ?></td><td class="det"><?= h($x['n']) ?></td><td class="<?= $old?'badt':'okt' ?>"><?= $x['e']?($old?t('För gammal','Too old'):'OK'):t('Saknas','None') ?></td><td><?= $ago($x['e']) ?></td><td class="det"></td><td><?= $btn($key,$hd) ?></td></tr><?php endforeach; ?></table></div>
<?php
}
bottom();
