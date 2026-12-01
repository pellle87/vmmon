<?php
require '../config.php';
require '../lib.php';
need_login();
track_user();
session_write_close();
header('Content-Type: application/json');
$pdo=db();
$cmpv=($_GET['view']??'')==='compact';
$ordraw='';
$lay=lay_n($_GET['lay']??null);
$VW=$cmpv?'compact':'normal';
try{
    $pdo->query('SELECT lay FROM dash_graphs LIMIT 0');
    $LF=' AND lay='.$lay;
}catch(Throwable $e){
    $LF=$lay>1?' AND 0':'';
}
try{
    $u=$pdo->prepare($cmpv?"SELECT COALESCE(NULLIF(card_order_compact,''),card_order) FROM users WHERE id=?":'SELECT card_order FROM users WHERE id=?');
    $u->execute([$_SESSION['u']['id']]);
    $ordraw=(string)$u->fetchColumn();
}
catch(Throwable $e){
    $u=$pdo->prepare('SELECT card_order FROM users WHERE id=?');
    $u->execute([$_SESSION['u']['id']]);
    $ordraw=(string)$u->fetchColumn();
}
if($lay>1){
    $o2=user_pref('ord:'.$lay.':'.$VW);
    if($o2!=='') $ordraw=$o2;
}
$ord=array_flip(array_filter(explode(',',$ordraw),fn($x)=>preg_match('/^(g\d+|h\d+|\d+(_\d+)?)$/',$x)===1));
$out=[];
$GH=[];
$cat=catalog();
$GM=guest_mem_map();
// All checks and interfaces are fetched with one query each (not one query per device) so the page copes with hundreds of devices.
$CKS=[];
foreach($pdo->query('SELECT *,TIMESTAMPDIFF(SECOND,last_check,NOW()) AS age FROM server_checks ORDER BY '.chk_ord()) as $r0) $CKS[(int)$r0['server_id']][]=$r0;
$NIF=[];
foreach($pdo->query('SELECT * FROM net_if') as $r0) $NIF[(int)$r0['server_id']][]=$r0;
foreach($pdo->query('SELECT *,(maint_until IS NOT NULL AND maint_until>NOW()) AS maint,TIMESTAMPDIFF(SECOND,hv_poll,NOW()) AS hv_age,TIMESTAMPDIFF(SECOND,nw_poll,NOW()) AS nw_age FROM servers ORDER BY name') as $s){
    $svc=(int)$s['is_services'];
    $hvt=$s['hv_type']??null;
    $gh2=!empty($s['dash_hidden']);
    if($gh2) $GH[(int)$s['id']]=1;
    $rows=$CKS[(int)$s['id']]??[];
    if($svc&&!$rows) continue;
    $mt=$svc?['cpu'=>null,'cores'=>null,'mem'=>null,'mem_t'=>null,'mem_u'=>null,'disks'=>[]]:srv_metrics($rows);
    $off=false;
    $chk=[];
    $dkc=null;
    foreach($rows as $c) if(!$svc&&(int)($c['enabled']??1)===1&&($c['source']==='docker'||($c['source']==='zabbix'&&strpos($c['kind'],'docker_containers')===0))&&!$dkc){
        $dkc=['run'=>null,'tot'=>null,'st'=>$c['last_status']];
        $dd=json_decode((string)$c['last_data'],true)['docker']??null;
        if($dd){
            $ig=dk_ign($c);
            $run=0;
            $tot=0;
            $lst=[];
            foreach($dd['containers']??[] as $x){
                if(in_array($x['n'],$ig,true)) continue;
                $tot++;
                $okc=$x['state']==='running'&&($x['health']??'')!=='unhealthy';
                if($okc) $run++;
                $lst[]=[$x['n'],$okc?1:0,$x['state']==='running'?'unhealthy':$x['state']];
            }
            $dkc['run']=$run;
            $dkc['tot']=$tot;
            usort($lst,fn($a,$b)=>$a[1]<=>$b[1]);
            $dkc['list']=array_slice($lst,0,80);
        }
    }
    foreach($rows as $c){
        $m=!$svc&&(in_array($c['source'],['snmp','pbs'],true)&&$c['kind']==='all'||($c['source']==='zabbix'&&in_array($c['kind'],['cpu','mem','disk'])));
        if(!$svc&&$c['kind']==='ping'&&in_array($c['source'],['tcp','zabbix'])&&$c['last_status']==='down'&&(int)($c['enabled']??1)===1&&(int)($c['mon_up']??1)===1) $off=true;
        $chk[]=['so'=>[(int)($c['sort']??0),(int)$c['id']],'id'=>(int)$c['id'],'label'=>$c['label'],'m'=>$m,'last_status'=>$c['last_status'],'last_detail'=>$c['last_detail'],'hidden'=>(int)($c['hidden']??0),'enabled'=>(int)($c['enabled']??1),'mon_up'=>(int)($c['mon_up']??1),'mon_ms'=>(int)($c['mon_ms']??0),'age'=>$c['age']===null?null:(int)$c['age'],'dk'=>(int)($c['source']==='docker'||($c['source']==='zabbix'&&strpos($c['kind'],'docker_containers')===0)),'type'=>chk_type($c,$cat),'ts'=>chk_short($c,$cat),'kind'=>$c['kind'],'src'=>$c['source'],'ico'=>icon_for($c['source'],$c['kind'],$c['icon']??''),'ver'=>$c['source']==='snmp'?(snmp_param_parse($c['param'])['ver']==='3'?'SNMP v3':'SNMP v2c'):'','target'=>$svc?($c['target'].($c['source']==='tcp'&&$c['param']!==''?':'.$c['param']:'')):''];
    }
    $pbs=null;
    foreach($rows as $c) if($c['source']==='pbs'&&$c['last_data']&&!$pbs){
        $pd=json_decode($c['last_data'],true);
        if(!empty($pd['pbs'])){
            $hx=array_map('trim',explode(',',(string)$c['target']));
            $pbs=$pd['pbs']+['st'=>$c['last_status']];
            $pbs['jobs']=array_values(array_filter($pbs['jobs']??[],fn($j)=>!in_array('job:'.$j['t'].'|'.$j['id'],$hx,true)));
            $pbs['stores']=array_values(array_filter($pbs['stores']??[],fn($x)=>!in_array('job:latest|'.$x['n'],$hx,true)));
        }
    }
    $inf=json_decode((string)$s['info'],true)?:[];
    $hn=trim((string)($inf['hostname']??''));
    if($hn!==''&&!preg_match('/^\d+\.\d+\.\d+\.\d+$/',$hn)) $hn=explode('.',$hn)[0];
    $hv=null;
    if(!empty($inf['hv']['vms'])){
        $run=0;
        foreach($inf['hv']['vms'] as $x) if(in_array($x['state']??'',['poweredon','running'],true)) $run++;
        $hv=['type'=>$inf['hv']['type']??'','run'=>$run,'tot'=>count($inf['hv']['vms'])];
    }
    $checked=false;
    foreach($rows as $c) if($c['last_check']!==null) $checked=true;
    $title=srv_title($s);
    $hvh=null;
    if($hvt){
        $hd=json_decode((string)$s['hv_data'],true)?:[];
        $hh=json_decode((string)($s['hv_hidden']??''),true)?:[];
        $vm=[];
        foreach($hd['vms']??[] as $v){
            if(in_array($v['k'],$hh['vms']??[],true)) continue;
            $vm[]=['nd'=>(string)($v['node']??''),'n'=>$v['n'],'s'=>$v['state']??'','c'=>$v['cpu']??null,'m'=>isset($GM[strtolower($v['n'])])?$GM[strtolower($v['n'])]:((($v['mem_t']??0)>0&&isset($v['mem']))?round($v['mem']/$v['mem_t']*100,1):null),'mg'=>isset($GM[strtolower($v['n'])])?1:0,'d'=>(($v['disk_t']??0)>0&&($v['disk']??0)>0)?round($v['disk']/$v['disk_t']*100,1):null];
        }
        usort($vm,fn($a,$b)=>[in_array($b['s'],['running','poweredon'],true)?1:0,$a['n']]<=>[in_array($a['s'],['running','poweredon'],true)?1:0,$b['n']]);
        $hl=['proxmox'=>['API','Proxmox API'],'vmware'=>['SNMP','VMware SNMP'],'hyperv'=>['Agent','Hyper-V Zabbix agent']][$hvt]??['API',$hvt];
        $chk[]=['so'=>[(int)($s['host_sort']??0),-2],'label'=>$hl[0],'m'=>false,'last_status'=>$s['hv_status'],'last_detail'=>$s['hv_status']==='up'?(($hd['version']??'').' – '.count($hd['vms']??[]).' VM, '.count($hd['storage']??[]).' storage'):(string)$s['hv_error'],'hidden'=>0,'enabled'=>(int)($s['enabled']??1),'age'=>$s['hv_age']===null?null:(int)$s['hv_age'],'type'=>$hl[1],'kind'=>'hv','src'=>'hv','ico'=>icon_pick([['proxmox'=>'si:proxmox','vmware'=>'si:vmware','hyperv'=>'mdi:microsoft-windows'][$hvt]??'std:api','std:api']),'target'=>''];
        $hvh=['type'=>$hvt,'ver'=>$hd['version']??'','status'=>$s['hv_status'],'err'=>$s['hv_error'],'vms'=>$vm];
        $mt=['cpu'=>$hd['cpu']??null,'cores'=>null,'mem'=>$hd['mem']??null,'mem_t'=>$hd['mem_t']??null,'mem_u'=>$hd['mem_u']??null,'disks'=>array_map(fn($x)=>['n'=>$x['n'],'t'=>$x['total'],'f'=>$x['total']-$x['used']],array_values(array_filter($hd['storage']??[],fn($x)=>!in_array($x['n'],$hh['st']??[],true))))];
        if($s['hv_status']==='down') $off=true;
    }
    $nwh=null;
    if(!empty($s['nw_type'])){
        $nd=json_decode((string)$s['nw_data'],true)?:[];
        $up=0;
        $tot=0;
        $busy=null;
        foreach($NIF[(int)$s['id']]??[] as $i){
            $tot++;
            if((int)$i['oper']===1) $up++;
            if((int)$i['oper']===1&&(int)$i['speed_mbps']>0){
                $u=max((float)$i['rate_in'],(float)$i['rate_out'])/((float)$i['speed_mbps']*1e6)*100;
                if($busy===null||$u>$busy['p']) $busy=['n'=>$i['name'],'p'=>round($u,1)];
            }
        }
        $tr=null;
        if(!nw_is_st($s['nw_role'])){
            $isap=$s['nw_role']==='ap';
            $ti=0;
            $to=0;
            $tn=0;
            $eth=[];
            foreach($NIF[(int)$s['id']]??[] as $i){
                if((int)$i['oper']!==1||$i['rate_in']===null) continue;
                $ty=(int)$i['type'];
                $nm=(string)$i['name'];
                if(in_array($ty,[1,24,53,131,135,136,142,150,161,209],true)) continue;
                if(preg_match('/^(lo|vlan|lagg|bridge|bond|tun|tap|gif|stf|enc|pflog|pfsync|wg|ovpn|ppp|veth|docker|vmbr|dummy|sit|br-|br\d|trk|lag|po\d|port-channel)|\.\d+$|vlan/i',$nm)) continue;
                if($isap&&($ty===71||!preg_match('/^(eth|lan|port|uplink|ge|gi)/i',$nm))) continue;
                $ti+=(float)$i['rate_in'];
                $to+=(float)$i['rate_out'];
                $tn++;
            }
            if($tn) $tr=[$ti,$to];
        }
        $fn=fn($l)=>[count(array_filter($l,fn($x)=>!empty($x['ok']))),count($l)];
        $fan=$fn(nw_vis($nd,$s,'fans'));
        $psu=$fn(nw_vis($nd,$s,'psu'));
        $tmp=$nd['temp']??null;
        $sev=(($fan[0]<$fan[1])||($psu[0]<$psu[1])||($tmp!==null&&$tmp>=75))?2:(($tmp!==null&&$tmp>=65)?1:0);
        $nwh=['nosnmp'=>(json_decode((string)$s['nw_conn'],true)['snmp']??'')==='none'?1:0,'v'=>$s['nw_type'],'role'=>$s['nw_role'],'model'=>nw_is_st($s['nw_role'])?st_model($nd['model']??''):($nd['model']??''),'up'=>$up,'tot'=>$tot,'temp'=>$tmp,'fan'=>$fan,'psu'=>$psu,'watts'=>$nd['watts']??null,'tr'=>$tr,'ct'=>(function($t){
            $c=array_values(array_filter($t,fn($x)=>preg_match('/cpu|proc/i',(string)($x['n']??''))));
                    $l=$c?:$t;
                    return $l?max(array_column($l,'v')):null;
                })($nd['temps']??[]),'cts'=>(function($t){
                $c=array_values(array_filter($t,fn($x)=>preg_match('/cpu|proc/i',(string)($x['n']??'')) && isset($x['v']) && is_numeric($x['v'])));
                    if(!$c) return [];
                    usort($c,fn($a,$b)=>$b['v']<=>$a['v']);
                    $c=array_slice($c,0,2);
                    usort($c,fn($a,$b)=>strnatcasecmp((string)$a['n'],(string)$b['n']));
                    return array_map(fn($x)=>[preg_match('/(?:cpu|proc\w*)\s*[-_ ]?(\d+)/i',(string)$x['n'],$m)?'CPU'.$m[1]:'CPU',round((float)$x['v'])],$c);
                })($nd['temps']??[]),'uptime'=>$nd['uptime']??null,'busy'=>$busy,'sev'=>$sev];
        if(!empty($nd['stack']['members'])){
            $nwh['stack']=['n'=>count(array_filter($nd['stack']['members'],fn($x)=>!empty($x['ok']))),'tot'=>count($nd['stack']['members'])];
        }
        if(!empty($nd['poe']['ports'])){
            $pp=$nd['poe']['ports'];
            $nwh['poe']=['n'=>count(array_filter($pp,fn($x)=>($x['s']??0)===3)),'tot'=>count($pp),'use'=>$nd['poe']['use']??null,'bud'=>$nd['poe']['bud']??null];
        }
        if(!empty($nd['meraki']['devs'])){
            $dv=$nd['meraki']['devs'];
            $hz=nw_hid($s);
            $off=array_values(array_filter($dv,fn($x)=>!$x['on']&&!in_array('h:'.$x['n'],$hz,true)));
            $nwh['mk']=['n'=>count($dv),'off'=>count($off),'cl'=>array_sum(array_map(fn($x)=>(int)($x['cl']??0),$dv)),'offn'=>array_slice(array_column($off,'n'),0,8)];
        }
        if(!empty($nd['wifi'])){
            $ws=[];
            foreach($nd['wifi']['ssids']??[] as $x){
                $k=$x['n']!==''?$x['n']:'(SSID)';
                if(!isset($ws[$k])) $ws[$k]=['n'=>$k,'c'=>0];
                $ws[$k]['c']+=(int)$x['c'];
            }
            $nwh['wifi']=['cl'=>$nd['wifi']['clients']??null,'ssid'=>array_values($ws),'rad'=>array_map(fn($x)=>['n'=>$x['n'],'b'=>$x['b'],'cu'=>$x['cu']],$nd['wifi']['radios']??[])];
        }
        $tnapi=$nwh['nosnmp']&&$s['nw_type']==='truenas'&&!empty((json_decode((string)$s['nw_conn'],true)['tn']['key']??''))&&empty((json_decode((string)$s['nw_conn'],true)['tn']['off']??''));
        if(!$nwh['nosnmp']||$tnapi) $chk[]=['so'=>[(int)($tnapi?($s['tn_sort']??0):($s['host_sort']??0)),-2],'label'=>$tnapi?'TrueNAS API':'SNMP','m'=>false,'last_status'=>$s['nw_status'],'last_detail'=>$s['nw_status']==='up'?(($nd['model']??'').' – '.$tot.' interface'):(string)$s['nw_error'],'hidden'=>0,'enabled'=>(int)($s['enabled']??1),'age'=>$s['nw_age']===null?null:(int)$s['nw_age'],'type'=>'SNMP','ver'=>$tnapi?'':((($pv=snmp_param_parse(json_decode((string)$s['nw_conn'],true)['snmp']??'default')['ver'])==='3')?'SNMP v3':($pv==='none'?'':'SNMP v2c')),'kind'=>'nw','src'=>'nw','ico'=>icon_pick($tnapi?['si:truenas','std:api']:['std:snmp']),'target'=>''];
        $mt=['cpu'=>$nd['cpu']??null,'cores'=>null,'mem'=>$nd['mem']??null,'mem_t'=>null,'mem_u'=>null,'disks'=>nw_has_disks($s['nw_role'])?array_values(array_filter($nd['disks']??[],fn($x)=>!in_array('v:'.$x['n'],nw_hid($s),true))):[]];
    }
    $ifl=[];
    $shn=json_decode((string)($s['if_show']??''),true);
    if(is_array($shn)&&$shn){
        foreach($NIF[(int)$s['id']]??[] as $i){
            if(!in_array(if_key($i),$shn,true)) continue;
            $ifl[]=['n'=>if_key($i),'u'=>(int)$i['oper']===1?1:((int)$i['admin']===2?2:0),'i'=>$i['rate_in']===null?null:(float)$i['rate_in'],'o'=>$i['rate_out']===null?null:(float)$i['rate_out'],'sp'=>(int)$i['speed_mbps']];
        }
        if($hvt){
            $hd2=json_decode((string)$s['hv_data'],true)?:[];
            $nn=count($hd2['nodes']??[]);
            foreach($hd2['ifs']??[] as $x){
                if(!in_array($x['k'],$shn,true)) continue;
                $ifl[]=['nd'=>(string)($x['node']??''),'n'=>$nn>1?$x['node'].'/'.$x['n']:$x['n'],'u'=>!empty($x['up'])?1:0,'a'=>$x['addr']??'','t'=>$x['type']??''];
            }
        }
        usort($ifl,fn($a,$b)=>strnatcasecmp($a['n'],$b['n']));
    }
    $sml=$svc?[]:srv_smart($inf,$rows);
    if($hvt&&isset($hd)) foreach($hd['smart']??[] as $x) $sml[]=$x;
    if(!empty($s['nw_type'])) foreach($nd['smart']??[] as $x) if(!in_array('s:'.$x['n'],nw_hid($s),true)) $sml[]=$x;
    $smsum=function($l){
        if(!$l) return null;
        $o=['tot'=>count($l),'ok'=>0,'warn'=>0,'fail'=>0,'bad'=>[]];
        foreach($l as $x){
            if($x['st']==='ok') $o['ok']++;
            elseif($x['st']==='warn') $o['warn']++;
            elseif($x['st']==='fail') $o['fail']++;
            if(in_array($x['st'],['warn','fail'],true)) $o['bad'][]=['n'=>$x['n'],'m'=>$x['model'],'s'=>$x['st'],'t'=>$x['temp'],'r'=>$x['realloc'],'p'=>$x['pend']];
        }
        return $o;
    };
    $smo=$smsum($sml);
    $hlo=(!empty($s['nw_type'])&&nw_is_st($s['nw_role']))?st_summary(array_values(array_filter($nd['health']??[],fn($x)=>!in_array('h:'.$x['n'],nw_hid($s),true)))):null;
    $ent=['id'=>(int)$s['id'],'smart'=>$smo,'health'=>$hlo,'ifs'=>$ifl,'nw'=>$nwh,'svc'=>(bool)$svc,'hvh'=>$hvh,'hv'=>$hv,'pbs'=>$pbs,'virt'=>srv_virt($s,$inf),'ignored'=>(int)($s['ignored']??0),'enabled'=>(int)($s['enabled']??1),'maint'=>(bool)$s['maint'],'name'=>$title,'host'=>$s['host'],'os'=>$s['os'],'os_info'=>$s['os_info'],'bi'=>dev_icon($s,$inf,(string)($nwh['model']??''))[0],'so'=>(bool)array_filter($rows,fn($c)=>(int)($c['sort']??0)>0),'dkc'=>$dkc,'offline'=>$off,'cpu'=>$mt['cpu'],'cores'=>$mt['cores'],'mem'=>$mt['mem'],'mem_t'=>$mt['mem_t'],'mem_u'=>$mt['mem_u'],
    'disks'=>array_map(fn($d)=>['n'=>$d['n'],'t'=>$d['t'],'f'=>$d['f']],$mt['disks']),'checks'=>chk_merge($chk)];
    if($hvt==='proxmox'&&!$svc&&isset($hd)&&count($hd['nodes']??[])>1){
        // one card per Proxmox node
        foreach($hd['nodes'] as $nd){
            if(in_array($nd['n'],$hh['nodes']??[],true)) continue;
            $e2=$ent;
            $nn=$nd['n'];
            $e2['id']=$s['id'].'_'.sprintf('%u',crc32($nn));
            $e2['sid']=(int)$s['id'];
            $e2['node']=$nn;
            $e2['name']=$nn;
            if(!empty($nd['ip'])) $e2['host']=$nd['ip'];
            $e2['hvh']['vms']=array_values(array_filter($ent['hvh']['vms'],fn($v)=>$v['nd']===$nn));
            $e2['ifs']=array_values(array_filter($ifl,fn($x)=>($x['nd']??'')===$nn||!isset($x['nd'])));
            $e2['cpu']=$nd['cpu']??null;
            $e2['mem']=($nd['mem_t']??0)>0?round($nd['mem']/$nd['mem_t']*100,1):null;
            $e2['mem_t']=$nd['mem_t']??null;
            $e2['mem_u']=$nd['mem']??null;
            $e2['disks']=array_values(array_map(fn($x)=>['n'=>$x['n'],'t'=>$x['total'],'f'=>$x['total']-$x['used']],array_filter($hd['storage']??[],fn($x)=>($x['node']??'')===$nn&&!in_array($x['n'],$hh['st']??[],true))));
            $e2['smart']=$smsum(array_values(array_filter($sml,fn($x)=>($x['nd']??$nn)===$nn)));
            $e2['offline']=$off||empty($nd['on']);
            $out[]=$e2;
        }
    }
    else $out[]=$ent;
}
try{
    try{
        $gq=$pdo->prepare('SELECT id,w,v,cw,ch,graphs FROM dash_graphs WHERE user_id=?'.$LF.' ORDER BY id');
        $gq->execute([(int)$_SESSION['u']['id']]);
    }
    catch(Throwable $e){
        try{
            $gq=$pdo->prepare('SELECT id,w,v,graphs FROM dash_graphs WHERE user_id=?'.$LF.' ORDER BY id');
            $gq->execute([(int)$_SESSION['u']['id']]);
        }catch(Throwable $e2){
            $gq=$pdo->prepare("SELECT id,w,'both' AS v,graphs FROM dash_graphs WHERE user_id=?".$LF." ORDER BY id");
            $gq->execute([(int)$_SESSION['u']['id']]);
        }
    }
    foreach($gq as $g){
        $gv=$g['v']?:'both';
        if($gv!=='both'&&$gv!==($cmpv?'compact':'normal')) continue;
        $out[]=['gc'=>1,'id'=>'g'.$g['id'],'gid'=>(int)$g['id'],'w'=>(int)$g['w'],'cw'=>(int)($g['cw']??0)?:((int)$g['w']===2?4:2),'ch'=>(int)($g['ch']??0)?:2,'v'=>$gv,'graphs'=>json_decode((string)$g['graphs'],true)?:[]];
    }
}catch(Throwable $e){}
$uid2=(int)$_SESSION['u']['id'];
$vk='hide:'.($lay>1?$lay.':':'').$VW;
$hraw=user_pref($vk);
if($hraw===''&&$lay>1){
    $hs=[];
} elseif($hraw===''){
    $hs=[];
    foreach($out as $e3){
        if(!empty($GH[(int)($e3['sid']??$e3['id'])])) $hs[]=(string)$e3['id'];
    }
    try{
        $pdo->prepare('INSERT INTO user_prefs(user_id,k,v) VALUES(?,?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([$uid2,$vk,json_encode($hs)]);
    }catch(Throwable $e){}
}
else $hs=json_decode($hraw,true)?:[];
$hs=array_map('strval',$hs);
$edit=!empty($_GET['edit']);
$out=array_values(array_filter(array_map(function($e3) use($hs,$edit){
    if(in_array((string)$e3['id'],$hs,true)){
                    if(!$edit) return null;
                    $e3['hdn']=1;
                }
                return $e3;
            },$out)));
if($cmpv){
    try{
        try{
            $hq=$pdo->query('SELECT id,w,color,text,tcol FROM dash_heads WHERE user_id='.(int)$_SESSION['u']['id'].$LF.' ORDER BY id');
        }catch(Throwable $e){
            $hq=$pdo->query("SELECT id,w,color,text,'auto' AS tcol FROM dash_heads WHERE user_id=".(int)$_SESSION['u']['id'].$LF.' ORDER BY id');
        }
        foreach($hq as $hh2) $out[]=['hd'=>1,'tcol'=>$hh2['tcol'],'id'=>'h'.$hh2['id'],'hid'=>(int)$hh2['id'],'w'=>(int)$hh2['w'],'color'=>$hh2['color'],'text'=>$hh2['text']];
    }catch(Throwable $e){}
}
usort($out,fn($a,$b)=>($ord[$a['id']]??9999)<=>($ord[$b['id']]??9999));
try{
    $pq=$pdo->prepare('SELECT card_pos FROM users WHERE id=?');
    $pq->execute([$_SESSION['u']['id']]);
    $pa=json_decode((string)$pq->fetchColumn(),true);
    $pv=$pa[$cmpv?'compact':'normal']??null;
    if($lay>1){
        $pj=json_decode(user_pref('pos:'.$lay.':'.$VW),true);
        $pv=is_array($pj)?$pj:null;
    }
    if(is_array($pv)) $out[]=['posmeta'=>1,'cols'=>(int)($pv['cols']??0),'u'=>(int)($pv['u']??1),'p'=>$pv['p']??new stdClass];
}catch(Throwable $e){}
$wdj=json_decode((string)setting('wd_last',''),true);
if(is_array($wdj)){
    if(isset($wdj['t'])) $wdj=[(string)($wdj['ip']??'?')=>$wdj];
    $wl=[];
    foreach($wdj as $x){
        $ag=time()-(int)($x['t']??0);
        if(!is_array($x)||$ag>14*86400) continue;
        $wl[]=['age'=>max(0,$ag),'ip'=>(string)($x['ip']??''),'v'=>(string)($x['v']??''),'s'=>(string)($x['s']??'')];
    }
    usort($wl,fn($p,$q)=>strcmp($p['ip'],$q['ip']));
    if($wl) $out[]=['wdmeta'=>1,'list'=>$wl];
}
echo json_encode($out);
