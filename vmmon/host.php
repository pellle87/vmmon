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
$st=db()->prepare('SELECT * FROM servers WHERE id=? AND hv_type IS NOT NULL');
$st->execute([$id]);
$srv=$st->fetch();
if(!$srv){
    header('Location: hosts.php');
    exit;
}
$TY=['proxmox'=>'Proxmox VE','vmware'=>'VMware ESXi','hyperv'=>'Hyper-V'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    if(server_box_post($id)){
        header('Location: '.$_SERVER['REQUEST_URI']);
        exit;
    }
    if_post($id);
    checks_post($id);
    if($a==='toggle_vm'||$a==='toggle_st'||$a==='toggle_node'){
        $hh=json_decode((string)$srv['hv_hidden'],true)?:[];
        $f=$a==='toggle_vm'?'vms':($a==='toggle_node'?'nodes':'st');
        $k=(string)($_POST['key']??'');
        $l=$hh[$f]??[];
        $i=array_search($k,$l,true);
        if($i===false) $l[]=$k;
        else array_splice($l,$i,1);
        $hh[$f]=array_values($l);
        db()->prepare('UPDATE servers SET hv_hidden=? WHERE id=?')->execute([json_encode($hh),$id]);
    }
    if($a==='poll'){
        $r=poll_host($srv);
        $_SESSION['flash']=$r['ok']?'✔ '.t('Uppdaterad.','Updated.'):'✖ '.$r['error'];
    }
    header("Location: host.php?id=$id");
    exit;
}
$d=json_decode((string)$srv['hv_data'],true)?:[];
$hh=json_decode((string)($srv['hv_hidden']??''),true)?:[];
$GMM=guest_mem_map();
$vms=$d['vms']??[];
$run=count(array_filter($vms,fn($x)=>in_array($x['state']??'',['running','poweredon'],true)));
function upt($s){
    $s=(int)$s;
    if($s<=0) return '–';
    $dd=floor($s/86400);
    return ($dd?$dd.'d ':'').floor($s%86400/3600).'h '.floor($s%3600/60).'m';
}
$ptitle=srv_title($srv);
tc_auto_start('host');
top($ptitle);
flash();
?>
<h2><?= dev_icon_html($srv,[],'') ?><?= h($ptitle) ?></h2>
<?php server_box($srv); ?>
<?php
$rows=[[t('Typ','Type'),($TY[$srv['hv_type']]??'').(!empty($d['version'])?' '.$d['version']:'')],[t('Adress','Address'),$srv['host']],['Status',$srv['hv_status']?$srv['hv_status'].($srv['hv_error']?' – '.$srv['hv_error']:''):null],[t('Värdnamn','Hostname'),!empty($d['nodes'])?implode(', ',array_slice(array_column($d['nodes'],'n'),0,4)).(count($d['nodes'])>4?' +'.(count($d['nodes'])-4):''):null],[t('Kluster','Cluster'),!empty($d['cluster']['name'])?$d['cluster']['name'].(($d['cluster']['quorate']??null)===0?' ('.t('inget quorum','no quorum').')':''):null],[t('Noder','Nodes'),!empty($d['nodes'])?count($d['nodes']):null],[t('Virtuella maskiner','Virtual machines'),$vms?$run.' '.t('igång','running').' / '.count($vms).' '.t('totalt','total'):null],['CPU',isset($d['cpu'])?$d['cpu'].' %':null],[t('Minne','Memory'),isset($d['mem'])?$d['mem'].' % ('.gb($d['mem_u']??0).' / '.gb($d['mem_t']??0).')':null],[t('Kernel','Kernel'),(count($d['nodes']??[])===1)?($d['nodes'][0]['kernel']??null):null],[t('CPU-modell','CPU model'),(count($d['nodes']??[])===1&&!empty($d['nodes'][0]['model']))?$d['nodes'][0]['model'].(!empty($d['nodes'][0]['sockets'])?' – '.$d['nodes'][0]['sockets'].' '.t('socket','socket').($d['nodes'][0]['sockets']>1?'s':'').(!empty($d['nodes'][0]['cores'])?' × '.$d['nodes'][0]['cores'].' '.t('kärnor','cores'):'').(!empty($d['nodes'][0]['threads'])?' ('.$d['nodes'][0]['threads'].' '.t('trådar','threads').')':''):''):null],[t('Belastning','Load'),(count($d['nodes']??[])===1&&!empty($d['nodes'][0]['load']))?implode(' / ',array_map(function($x){
    return number_format($x,2,'.','');
                },$d['nodes'][0]['load'])):null],[t('Swap','Swap'),(count($d['nodes']??[])===1&&isset($d['nodes'][0]['swap_t']))?gb($d['nodes'][0]['swap']).' / '.gb($d['nodes'][0]['swap_t']):null],[t('Systemdisk','System disk'),(count($d['nodes']??[])===1&&isset($d['nodes'][0]['root_t']))?round($d['nodes'][0]['root']/$d['nodes'][0]['root_t']*100).' % ('.gb($d['nodes'][0]['root']).' / '.gb($d['nodes'][0]['root_t']).')':null],[t('Uptime','Uptime'),(count($d['nodes']??[])===1&&!empty($d['nodes'][0]['up']))?upt($d['nodes'][0]['up']):null],['Guest agent',isset($d['agent'])?$d['agent']['ok'].' / '.($d['agent']['ok']+$d['agent']['fail']).' VM'.($d['agent']['err']?' – '.$d['agent']['err']:''):null],[t('Kommentar','Comment'),$srv['comment']??null]];
foreach(($d['custom']??[]) as $cv) $rows[]=[($cv['name']?:$cv['oid']),$cv['value']??'–'];
$rows[]=[t('Enhetsgrupper','Device groups'),implode(', ',dg_map()[(int)$srv['id']]??[])?:'–'];
echo '<dl class="card info">';
foreach($rows as [$l,$x]) if($x!==null&&$x!=='') echo '<dt>'.h($l).'</dt><dd>'.h($x).'</dd>';
echo '</dl>';
?>
<?php checks_panel($srv); ?>
<?php hw_panel($srv); ?>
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
<?php if(!empty($d['nodes'])): ?><h3><?= t('Noder','Nodes') ?></h3><div class="sc5"><table class="card"><tr><th><?= t('Nod','Node') ?></th><th>IP</th><th>Status</th><th>CPU</th><th><?= t('Belastning','Load') ?></th><th><?= t('Minne','Memory') ?></th><th>Swap</th><th><?= t('Systemdisk','System disk') ?></th><th>Uptime</th><th>Kernel</th><th><?= t('CPU-modell','CPU model') ?></th><th><?= t('Trafik in/ut','Traffic in/out') ?></th><?php if(count($d['nodes'])>1): ?><th></th><?php endif; ?></tr>
<?php
foreach($d['nodes'] as $n): $pc=function($u,$t){
    return $t>0?gb($u).' / '.gb($t).' ('.round($u/$t*100).'%)':'–';
};
?><tr><td style="white-space:nowrap"><?= h($n['n']) ?></td><td style="white-space:nowrap"><?= h($n['ip']??'–') ?></td><td class="<?= !empty($n['on'])?'okt':'badt' ?>"><?= !empty($n['on'])?'online':'offline' ?></td><td data-sort="<?= isset($n['cpu'])?(float)$n['cpu']:'' ?>"><?= isset($n['cpu'])?round($n['cpu'],1).' %':'–' ?></td><td><?= !empty($n['load'])?h(implode(' / ',array_map(function($x){ return number_format($x,2,'.',''); },$n['load']))):'–' ?></td><td data-sort="<?= (float)($n['mem']??0) ?>"><?= $pc($n['mem']??0,$n['mem_t']??0) ?></td><td data-sort="<?= isset($n['swap_t'])?(float)$n['swap']:'' ?>"><?= isset($n['swap_t'])?$pc($n['swap'],$n['swap_t']):'–' ?></td><td data-sort="<?= isset($n['root_t'])?(float)$n['root']:'' ?>"><?= isset($n['root_t'])?$pc($n['root'],$n['root_t']):'–' ?></td><td style="white-space:nowrap" data-sort="<?= (int)($n['up']??0) ?>"><?= upt($n['up']??0) ?></td><td><?= h($n['kernel']??'–') ?></td><td><?= h($n['model']??'–') ?></td><td style="white-space:nowrap"><?= isset($n['bin'])?fmt_bps($n['bin']).' / '.fmt_bps($n['bout']):'–' ?></td><?php if(count($d['nodes'])>1): $nh=in_array($n['n'],$hh['nodes']??[],true); ?><td><?= is_admin()?fbtn('toggle_node',$id,$nh?t('Visa kort på dash','Show card on dash'):t('Dölj kort från dash','Hide card from dash'),$nh?'':'danger','','<input type="hidden" name="key" value="'.h($n['n']).'">'):'' ?></td><?php endif; ?></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php
$hifs=$d['ifs']??[];
if($hifs): $shn=if_shown($srv);
usort($hifs,fn($a,$b)=>strnatcasecmp($a['node'].'/'.$a['n'],$b['node'].'/'.$b['n']));
?><h3><?= t('Nätverksgränssnitt','Network interfaces') ?></h3>
<div class="sc5" style="max-height:360px"><table class="card"><tr><th><?= t('Nod','Node') ?></th><th>Interface</th><th><?= t('Typ','Type') ?></th><th>Status</th><th><?= t('Adress','Address') ?></th><th>Gateway</th><th><?= t('Portar','Ports') ?></th><th>VLAN</th><th>MTU</th><th><?= t('Kommentar','Comment') ?></th><th></th></tr>
<?php foreach($hifs as $x): ?><tr class="<?= in_array($x['k'],$shn,true)?'':'dim' ?>"><td><?= h($x['node']) ?></td><td><?= h($x['n']) ?></td><td><?= h($x['type']?:'–') ?></td><td class="<?= $x['up']?'okt':'badt' ?>"><?= $x['up']?'up':'down' ?></td><td><?= h($x['addr']?:'–') ?></td><td><?= h($x['gw']?:'–') ?></td><td><?= h($x['ports']?:'–') ?></td><td><?= h($x['vlan']?:'–') ?></td><td><?= h($x['mtu']?:'–') ?></td><td><?= h($x['note']?:'') ?></td><td><?= if_btn($id,$srv,$x['k']) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if(!$hifs&&!empty($d['ifs_err'])): ?><p class="card warnt"><?= t('Nätverksgränssnitt kunde inte hämtas: ','Network interfaces could not be fetched: ') ?><?= h(implode('; ',array_map(fn($k,$v)=>"$k: $v",array_keys($d['ifs_err']),$d['ifs_err']))) ?> <?= t('(API-token behöver Sys.Audit på /nodes)','(API token needs Sys.Audit on /nodes)') ?></p><?php endif; ?>
<?php
$nq=db()->prepare('SELECT * FROM net_if WHERE server_id=? ORDER BY name');
$nq->execute([$id]);
$nifs=array_values(array_filter($nq->fetchAll(),fn($x)=>$x['rate_in']!==null||$x['rate_out']!==null||$x['err_pm']!==null));
usort($nifs,function($a,$b){
    return strnatcasecmp((string)($a['name']?:$a['descr']),(string)($b['name']?:$b['descr']))?:((int)$a['if_index']<=>(int)$b['if_index']);
    });
if($nifs):
?>
<h3><?= t('Interface (SNMP)','Interfaces (SNMP)') ?></h3>
<div class="sc5"><table class="card"><tr><th>Interface</th><th>Status</th><th><?= t('Hastighet','Speed') ?></th><th>MAC</th><th>IP</th><th><?= t('Trafik in','Traffic in') ?></th><th><?= t('Trafik ut','Traffic out') ?></th><th><?= t('Fel/min','Errors/min') ?></th><th><?= t('Tappade/min','Dropped/min') ?></th><th>CRC/min</th></tr>
<?php
foreach($nifs as $nf): $isup=(int)$nf['oper']===1;
$dis=(int)$nf['admin']===2;
?>
<tr class="<?= $dis?'dim':'' ?>"><td><?= h($nf['name']) ?><?= $nf['alias']?' <small>('.h($nf['alias']).')</small>':'' ?></td><td class="<?= $isup?'okt':($dis?'':'badt') ?>"><?= $isup?'up':($dis?t('avstängd','disabled'):'down') ?></td><td><?= (int)$nf['speed_mbps']>=1000?round($nf['speed_mbps']/1000,1).' Gb/s':((int)$nf['speed_mbps']>0?$nf['speed_mbps'].' Mb/s':'–') ?></td><td><?= h($nf['mac']?:'–') ?></td><td><?= h(($nf['ips']??'')?:'–') ?></td><td><?= fmt_bps($nf['rate_in']) ?></td><td><?= fmt_bps($nf['rate_out']) ?></td><td><?= $nf['err_pm']===null?'–':round($nf['err_pm'],1) ?></td><td><?= $nf['disc_pm']===null?'–':round($nf['disc_pm'],1) ?></td><td><?= !isset($nf['crc_pm'])||$nf['crc_pm']===null?'–':round($nf['crc_pm'],1) ?></td></tr>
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
<?php
$sd=$d['sdn']??[];
if(!empty($sd['zones'])||!empty($sd['vnets'])):
?><h3>SDN</h3>
<?php if(!empty($sd['zones'])): ?><div class="sc5" style="max-height:300px"><table class="card"><tr><th><?= t('Zon','Zone') ?></th><th><?= t('Typ','Type') ?></th><th>Status</th><th><?= t('Noder','Nodes') ?></th><th>Bridge</th><th>VLAN</th><th>IPAM</th></tr>
<?php foreach($sd['zones'] as $z): ?><tr><td><?= h($z['n']) ?></td><td><?= h($z['type']?:'–') ?></td><td class="<?= $z['status']==='available'?'okt':($z['status']===''?'':'badt') ?>"><?= h($z['status']?:'–') ?></td><td><?= h($z['nodes']?:t('alla','all')) ?></td><td><?= h($z['bridge']?:'–') ?></td><td><?= h($z['tag']?:'–') ?></td><td><?= h($z['ipam']?:'–') ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if(!empty($sd['vnets'])): ?><div class="sc5" style="max-height:300px;margin-top:10px"><table class="card"><tr><th>VNet</th><th><?= t('Zon','Zone') ?></th><th>VLAN/VNI</th><th><?= t('Alias','Alias') ?></th><th>VLAN-aware</th><th><?= t('Subnät','Subnets') ?></th></tr>
<?php foreach($sd['vnets'] as $v): ?><tr><td><?= h($v['n']) ?></td><td><?= h($v['zone']?:'–') ?></td><td><?= h($v['tag']?:'–') ?></td><td><?= h($v['alias']?:'') ?></td><td><?= $v['vlanaware']?t('Ja','Yes'):'–' ?></td><td><?= h($v['subnets']?implode(', ',$v['subnets']):'–') ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php endif; ?>
<?php
$vn=[];
foreach($vms as $v) foreach($v['nics']??[] as $o) $vn[]=[$v,$o];
if($vn): usort($vn,fn($a,$b)=>strnatcasecmp($a[0]['n'],$b[0]['n'])?:strnatcasecmp($a[1]['n'],$b[1]['n']));
?><h3><?= t('VM-nätverkskort','VM network adapters') ?></h3>
<div class="sc5" style="max-height:360px"><table class="card"><tr><th>VM</th><th><?= t('Kort','Adapter') ?></th><th><?= t('Modell','Model') ?></th><th>MAC</th><th>Bridge</th><th>VLAN</th><th>IP</th><th><?= t('Gräns','Rate') ?></th></tr>
<?php foreach($vn as [$v,$o]): ?><tr><td><?= h($v['n']) ?></td><td><?= h($o['n'].(!empty($o['ifn'])?' ('.$o['ifn'].')':'')) ?></td><td><?= h($o['model']??'–') ?></td><td><?= h($o['mac']??'–') ?></td><td><?= h($o['bridge']??'–') ?></td><td><?= h($o['vlan']??'–') ?></td><td><?= h($o['ip']??'–') ?></td><td><?= h(isset($o['rate'])?$o['rate'].' MB/s':'–') ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php if(!empty($d['smart'])): ?><h3>SMART <small><?= t('diskhälsa','disk health') ?></small></h3>
<div class="sc5" style="max-height:360px"><table class="card"><tr><th><?= t('Disk','Drive') ?></th><th><?= t('Modell','Model') ?></th><th><?= t('Serienummer','Serial') ?></th><th><?= t('Hälsa','Health') ?></th><th><?= t('Temp','Temp') ?></th><th><?= t('Drifttimmar','Power-on h') ?></th><th>Reallocated</th><th>Pending</th></tr>
<?php foreach($d['smart'] as $x): $cl=$x['st']==='ok'?'okt':($x['st']==='unk'?'':'badt'); ?><tr><td><?= h($x['n']) ?></td><td><?= h($x['model']?:'–') ?></td><td><?= h($x['serial']?:'–') ?></td><td class="<?= $cl ?>"><?= $x['st']==='ok'?'OK':($x['st']==='fail'?t('Fel','Failing'):($x['st']==='warn'?t('Varning','Warning'):'–')) ?></td><td><?= $x['temp']!==null?$x['temp'].' °C':'–' ?></td><td><?= $x['poh']!==null?number_format($x['poh'],0,'',' '):'–' ?></td><td><?= $x['realloc']??'–' ?></td><td><?= $x['pend']??'–' ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<h3><?= t('Virtuella maskiner','Virtual machines') ?> <small><?= $run ?> <?= t('igång','running') ?> / <?= count($vms) ?></small></h3>
<div class="sc5" style="max-height:420px"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th>ID</th><th><?= t('Nod','Node') ?></th><th><?= t('Typ','Type') ?></th><th>Status</th><th>CPU</th><th><?= t('Minne','Memory') ?></th><th><?= t('Disk','Disk') ?></th><th>Uptime</th><th></th></tr>
<?php foreach($vms as $v): $on=in_array($v['state']??'',['running','poweredon'],true); ?><?php $vh=in_array($v['k'],$hh['vms']??[],true); ?><tr class="<?= ($on&&!$vh)?'':'dim' ?>"><td><?= h($v['n']) ?><?= $vh?' <small>('.t('dold','hidden').')</small>':'' ?></td><td><?= h($v['id']??'') ?></td><td><?= h($v['node']??'') ?></td><td><?= ($v['kind']??'vm')==='ct'?'CT':'VM' ?></td><td class="<?= $on?'okt':'' ?>"><?= h($v['state']??'–') ?></td><td><?= $on&&isset($v['cpu'])?round($v['cpu'],1).' %':'–' ?></td><td><?= $on&&($v['mem_t']??0)>0&&isset($v['mem'])?gb($v['mem']).' / '.gb($v['mem_t']).' ('.round($v['mem']/$v['mem_t']*100).'%)':(($v['mem_t']??0)>0?gb($v['mem_t']):'–') ?><?php
$gv=$GMM[strtolower($v['n'])]??null;
if($on&&$gv!==null) echo ' <small class="okt">'.t('gäst','guest').' '.round($gv).'%</small>';
?></td><td><?= ($v['disk']??0)>0&&($v['disk_t']??0)>0?gb($v['disk']).' / '.gb($v['disk_t']).' ('.round($v['disk']/$v['disk_t']*100).'%)':(($v['disk_t']??0)>0?gb($v['disk_t']).' <small class="mut">'.t('allokerat','allocated').'</small>':'–') ?></td><td><?= $on?upt($v['up']??0):'–' ?></td><td><?php if(is_admin()) echo fbtn('toggle_vm',$id,$vh?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),$vh?'':'danger','','<input type="hidden" name="key" value="'.h($v['k']).'">'); ?></td></tr><?php endforeach; ?></table></div>
<?php if(!empty($d['storage'])): ?><h3>Storage</h3><div class="sc5"><table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Nod','Node') ?></th><th><?= t('Typ','Type') ?></th><th><?= t('Använt','Used') ?></th><th></th></tr>
<?php foreach($d['storage'] as $x): $p=($x['total']??0)>0?round($x['used']/$x['total']*100):0; ?><?php $sh=in_array($x['n'],$hh['st']??[],true); ?><tr class="<?= use_cls($p,$sh) ?>"><td><?= h($x['n']) ?><?= $sh?' <small>('.t('dold','hidden').')</small>':'' ?></td><td><?= h($x['node']??'') ?></td><td><?= h($x['type']??'') ?></td><td><?= gb($x['used']) ?> / <?= gb($x['total']) ?> (<?= $p ?>%)</td><td><?php if(is_admin()) echo fbtn('toggle_st',$id,$sh?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),$sh?'':'danger','','<input type="hidden" name="key" value="'.h($x['n']).'">'); ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php bottom();
