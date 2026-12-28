<?php
// Include-only file: not meant to be requested directly.
if(!defined('VMMON_VERSION')){
    http_response_code(404);
    exit;
}
// ===== Autodiscover: scans networks for devices that answer SNMP (v2c). Only runs manually, never in the background. =====
function disc_norm_net($s){
    $s=trim((string)$s);
    if(!preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?:\/(\d{1,2}))?$/',$s,$m)) return null;
    foreach([1,2,3,4] as $i) if((int)$m[$i]>255) return null;
    $b=isset($m[5])&&$m[5]!==''?(int)$m[5]:32;
    if($b<16||$b>32) return null;
    $ip=ip2long($m[1].'.'.$m[2].'.'.$m[3].'.'.$m[4]);
    $mask=$b===0?0:(~((1<<(32-$b))-1))&0xFFFFFFFF;
    $base=$ip&$mask;
    return long2ip($base).'/'.$b;
}
function disc_ips($net){
    $n=disc_norm_net($net);
    if(!$n) return [];
    [$ip,$b]=explode('/',$n);
    $b=(int)$b;
    $base=ip2long($ip);
    $cnt=1<<(32-$b);
    $o=[];
    if($b>=31){
        for($i=0;$i<$cnt;$i++) $o[]=long2ip($base+$i);
        return $o;
    }
    for($i=1;$i<$cnt-1;$i++) $o[]=long2ip($base+$i);
    return $o;
}
function disc_rows(){
    $r=json_decode(setting('snmp_discover','[]'),true);
    return is_array($r)?$r:[];
}
function disc_comm($row){
    $c=secret_dec((string)($row['comm']??''));
    return $c!==''?$c:(setting('snmp_community','public')?:'public');
}
function disc_save_from_post(){
    $old=[];
    foreach(disc_rows() as $r) if(!empty($r['id'])) $old[$r['id']]=$r;
    $out=[];
    $net=(array)($_POST['disc_net']??[]);
    $cm=(array)($_POST['disc_comm']??[]);
    $ids=(array)($_POST['disc_id']??[]);
    $bad=0;
    $map=[];
    foreach($net as $i=>$n){
        $n=trim((string)$n);
        if($n==='') continue;
        $nn=disc_norm_net($n);
        if(!$nn){
            $bad++;
            continue;
        }
        $id=preg_match('/^[a-f0-9]{8}$/',(string)($ids[$i]??''))?$ids[$i]:bin2hex(random_bytes(4));
        $c=trim((string)($cm[$i]??''));
        if($c==='********') $enc=$old[$id]['comm']??'';
        else $enc=$c===''?'':secret_enc($c);
        $out[]=['id'=>$id,'net'=>$nn,'comm'=>$enc];
        $map[$i]=$id;
    }
    set_setting('snmp_discover',json_encode($out));
    $GLOBALS['disc_map']=$map;
    return $bad;
}
// Guess the device type from sysObjectID / sysDescr. The user can change the suggestion before the device is added.
// Model / product patterns for the major network vendors. Returns firewall | ap | switch | router, or '' when nothing matches.
// $weak = also use general words (access point, wireless ...); not used for devices that otherwise look like a server.
function disc_role($d,$o,$nm,$weak=true){
    $t=strtolower(trim($d.' '.$nm));
    $en=function($n) use($o){
        return (bool)preg_match('/^1\.3\.6\.1\.4\.1\.'.$n.'(\.|$)/',$o);
    };
    $fw=[
        '\bfortigate|\bfortios|\bfgt?-?\d{2,4}[a-z]?\b|\bfwf-?\d',
        'palo alto|pan-os|\bpa-\d{3,4}\b',
        'sonicwall|sonicos|\bnsa\s?\d{3,4}|\bnssp|\btz\s?\d{3}',
        'watchguard|firebox|fireware',
        'check\s?point|\bgaia\b|\bquantum\b.*gateway|\bgw-?\d',
        '\bsophos\b.*(xg|sfos|firewall|utm)|\bsfos\b|cyberoam|\bxgs?\s?\d{3,4}\b',
        'barracuda.*(cloudgen|firewall|cgf)|\bcgf\d',
        '\bsrx\s?\d{2,4}|netscreen|screenos|\bssg\d',
        'stormshield|\bsns-|\bsn[sl]?\d{3,4}\b',
        'forcepoint|\bngfw\b',
        'zywall|\busg\s?(flex|\d)|\batp\s?\d{2,4}|zyxel.*\bvpn\d{2,4}',
        'cisco.*\b(asa|ftd|firepower|firepower threat)|\basa\s?5\d{3}|\bfpr-?\d{4}|\bfirepower\b|\bftd\b|adaptive security',
        '\bmx\d{2,3}\b.*meraki|meraki.*\bmx\d{2,3}\b|meraki.*\bz[134]\b',
        '\budm\b|\budm-|\bugw\b|\busg\b|\buxg\b|unifi (dream|security gateway)|\bdream (machine|router)',
        '\bdfl-\d|\bdsr-\d',
        '\bhisecengine|\busg\d{4}|firehunter',
        'secpath|\bh3c\b.*\bf\d{4}\b',
        'opnsense|pfsense|\bipfire\b|\bvyos\b.*firewall',
        '\bclavister|\bkerio\b|\bgajshield|\bfortinet\b.*gate',
        'dell.*sonicwall',
    ];
    foreach($fw as $r) if(preg_match('~'.$r.'~',$t)) return 'firewall';
    if($en(2620)||$en(25461)||$en(8741)||$en(3097)||$en(21067)||$en(12356)&&!preg_match('/fortiap|fortiswitch|\bfap|\bfsw/',$t)) return 'firewall';
    $sw=[
        '\bicx\s?-?\d{4}',
        'fortiswitch|\bfs-?\d{2,3}[a-z]?-|\bfsw',
        '\bms\d{2,3}[a-z]?\b.*meraki|meraki.*\bms\d{2,3}',
        '\busw\b|\busw-|unifi switch|\bus-\d{1,2}\b|\bflexhd|\busw[a-z]*\d',
        'catalyst|\bws-c\d|\bc9[2-6]\d{2}|\bc3[5-8]\d{2}|\bcbs\d{3}|\bnexus\b|\bn[3579]k\b|\bsg[1-5]\d{2}|\bsf[1-5]\d{2}|\bsx[1-5]\d{2}|\bce\d{3}\b|cisco.*\bsb\d',
        '\bex\d{4}|\bqfx\d|\bj-?ex\b|juniper.*switch',
        '\bcloudengine|\bs\d{4}\b.*huawei|huawei.*\bs\d{4}|\bs[1-9]\d{3}-',
        '\bh3c\b.*\bs\d{4}|\bs\d{4}[a-z]?-(ei|si|hi|ei-|pwr)',
        '\bpowerconnect|\bdell.*\b(n[1-4]\d{3}|s\d{4}|z9\d{3})\b|\bos10\b|force10',
        '\bgs\d{3,4}[a-z]?\b|\bxgs\d|\bes\d{4}|\bmgs\d|\bgs1\d{3}|zyxel.*switch',
        '\bdgs-|\bdes-\d|\bdxs-|\bdgs\d|\bdis-',
        '\bsg\d{3,4}\b.*(tp-?link|jetstream|smart)|tp-?link.*(switch|\bt\d{4}|\bsg\d)|\btl-sg|\bjetstream',
        'netgear.*(gs|xs|ms|m[1-4]\d{3})|\bgs\d{3}[a-z]*\b.*netgear|prosafe|\bm4[0-9]{3}',
        'omniswitch|\bos\d{4}\b|\bols\b',
        'extreme.*(x[4-9]\d{2}|summit|vsp|slx|exos|netiron)|\bsummit\b|\bvsp\s?\d{4}|\bslx\b|\bexos\b|\bnetiron\b|\bfastiron\b|\bbrocade\b.*(vdx|icx|sw)',
        '\bcrs\d{3}|\bcss\d{3}',
        'aos-?cx|arubaos-cx|\baruba\s?(6[0-9]{3}|8[0-9]{3}|9[0-9]{3}|3[0-9]{3}|2[0-9]{3}|5[0-9]{3})\b.*switch|\bprocurve|\bj\d{4}[a-z]\b',
        '\bcbs\d|\bsmart switch|managed switch|\bethernet switch|\bgigabit switch|\bpoe switch|layer ?[23] switch',
        '\bcisco.*(ios|nx-os).*(switch|c[2-9]\d{3}|\bws-)',
    ];
    foreach($sw as $r) if(preg_match('~'.$r.'~',$t)) { $swh=1; break; }
    $ap=[
        '\bfortiap|\bfap-?\d{2,3}',
        'meraki.*\bmr\d{2}\b|\bmr\d{2}[a-z]?\b.*meraki|\bmr\d{2}\b.*cloud managed',
        '^\s*u[0-9]+[a-z]*[- ]|\buap\b|\buap-|\buwb|\bunifi (ap|access)|\bu6-|\bu7-|\bnanohd|\bflexhd|\be7\b|\bunifi [67](?![.\d])',
        '\bair-(ap|cap|lap|ap1)|\baironet|\bcap\d{4}|cisco ap\b|\bc91(05|15|17|20|30)|\bcw9\d{3}|\bc9[1-9]\d{2}ax|\bap\d{4}[a-z]?\b.*cisco|cisco.*\bap\d{4}',
        'aruba.*\b(ap|iap)-?\d{2,3}[a-z]?\b|\b(iap|ap)-?[1-5]\d{2}\b|aruba instant|instant (ap|on)|instanton|\bap-?\d{3}\b.*aruba',
        'ruckus.*(\b[rthem]\d{3}\b|zoneflex|unleashed|\bzf\d{4})|\bzf\d{4}|\bzoneflex\b|\bunleashed\b|\b[rthem][1-9]\d{2}\b.*ruckus',
        '\bairengine|\bap\d{4}[a-z]?\b.*huawei|huawei.*\bap\d{4}',
        '\bwa\d{4}\b|\bwax\d{3}|\bwac\d{3}|\bwn[ad]r?\d{3,4}|\bnwa\d|\bwlan ap|\bh3c\b.*\bwa\d',
        '\beap\d{2,3}|\bomada\b.*(ap|eap)|\bwr\d{3}|\barcher\b.*\bap',
        '\bdap-\d|\bdwl-\d|\bdwl\b',
        '\bews\d|\bens\d|\beap\d|engenius',
        '\bap\d{3,4}\b.*extreme|extreme.*\bap\d{3,4}|\bap3\d{2}|\bap4\d{2}|\bap5\d{2}|\bwing\b|\bidentiq|\bextremecloud iq.*ap',
        '\boaw-ap|\boaw-\d|alcatel.*\bap\d',
        '\bap\d{2}\b.*mist|mist.*\bap\d{2}',
        'routeros.*\b(cap|wap|map|hap)\b|\bcap ac\b|\bwap ac|\bwap\s?(ax|ac)|\bcap\s?(ax|xl)|\bmap\s?(lite|2)',
        '\bwap\d{2,3}[a-z]?\b|\bwap\b.*(cisco|linksys|small business)|\bwap-\d',
        'ubiquiti.*(nanostation|nanobeam|litebeam|powerbeam|airmax|loco|rocket)|\bnanostation|\bnanobeam|\blitebeam|\bpowerbeam|\bairmax\b',
    ];
    $isap=false;
    foreach($ap as $r) if(preg_match('~'.$r.'~',$t)) { $isap=true; break; }
    if(!empty($swh)&&!$isap) return 'switch';
    if($isap) return 'ap';
    $rt=[
        'cisco.*\b(isr\d{3,4}|asr\d{3,4}|csr\d{3,4}|c8\d{3}|catalyst 8\d{3}|c11\d{2}|c19\d{2}|c29\d{2}|c38\d{2}|c39\d{2}|c4[4-9]\d{2}x?)\b|\bisr\d{4}|\basr\d{4}|\bcsr1000v?',
        '\bmx\d{2,3}\b.*juniper|juniper.*\b(mx|ptx|acx)\d{2,4}|\bptx\d{3,4}|\bacx\d{3,4}',
        '\bmikrotik|routeros|\brb\d{3,4}|\bccr\d{3,4}|\bhex\b|\bhap\b',
        '\bar\d{3,4}\b.*huawei|huawei.*\bar\d{3,4}\b|\bnetengine\b',
        '\bmsr\d|\bh3c\b.*\bmsr',
        '\ber\d{3,4}\b.*(tp-?link|omada)|tp-?link.*\ber\d{3}|\ber605|\ber7\d{2}|\ber-x|edgerouter|edgemax|\bubnt.*er-',
        '\bvyos\b|\bvyatta|\bdd-wrt|\btomato\b|\bcisco.*router|\bwan router|\bvpn router|\brouter\b',
        '\bsd-wan|\bvelocloud|\bmeraki.*(sd-wan|vmx)|\bsilver peak|\bviptela|\bvedge',
        '\bdrayTek|\bvigor\d{3,4}|\bdraytek',
    ];
    foreach($rt as $r) if(preg_match('~'.strtolower($r).'~',$t)) return 'router';
    if($weak&&preg_match('~access point|\bwireless (ap|access|lan controller)|\bwlan\b|\bwi-?fi\b|\bapn?\b[- ]?\d{2,4}\b|\bwap\b|\bwlc\b|\bap\d{2,4}\b~',$t)) return 'ap';
    return '';
}
function disc_guess($descr,$oid,$name=''){
    $g=disc_guess_base($descr,$oid,$name);
    $o=ltrim(str_replace('iso.','1.',preg_replace('/^(iso|\.1)\./','1.',(string)$oid)),'.');
    $k=(string)($g['kind']??'');
    if(in_array($k,['nas','san','bmc'],true)) return $g;
    $r=disc_role(strtolower((string)$descr),$o,strtolower((string)$name),$k!=='srv');
    if($r==='') return $g;
    if($k==='srv'&&$r==='router'&&!preg_match('/routeros|mikrotik|vyos|cisco/i',(string)$descr)) return $g;
    $g['kind']=$r;
    if(($g['type']??'')==='') $g['type']='generic';
    return $g;
}
function disc_guess_base($descr,$oid,$name=''){
    $d=strtolower((string)$descr);
    $o=preg_replace('/^(iso|\.1)\./','1.',(string)$oid);
    $o=ltrim(str_replace('iso.','1.',$o),'.');
    if(preg_match('/synology|diskstation/',$d)) return ['kind'=>'nas','type'=>'synology'];
    if(preg_match('/qnap/',$d)) return ['kind'=>'nas','type'=>'qnap'];
    if(preg_match('/truenas|freenas/',$d)) return ['kind'=>'nas','type'=>'truenas'];
    if(preg_match('/idrac/',$d)) return ['kind'=>'bmc','type'=>'idrac'];
    if(preg_match('/integrated lights-out|\bilo\b/',$d)) return ['kind'=>'bmc','type'=>'ilo'];
    if(preg_match('/ipmi|\bbmc\b|xcc/',$d)) return ['kind'=>'bmc','type'=>'ipmi'];
    // UniFi access points report their model as description (U6-Pro, U7-Pro, UAP-AC-Pro, UWB-XG, E7) and often a generic Linux object id.
    if(preg_match('/^(u[0-9]+[a-z]*[- ]|uap\b|uwb|e[0-9]\b)/',trim($d))) return ['kind'=>'ap','type'=>'unifi'];
    $nm=strtolower((string)$name);
    if(preg_match('/(^|[-_.\s])(fw|fw\d+|firewall|fortigate|sonicwall)([-_.\s\d]|$)/',$nm.' '.$d)||preg_match('/fortigate|fortios|palo alto|sonicwall|watchguard|sophos (xg|firewall)/',$d)) return ['kind'=>'firewall','type'=>'generic'];
    if(preg_match('/(^|[-_.\s])(sw|sw\d+|switch)([-_.\s\d]|$)/',$nm)&&!preg_match('/^(linux|windows)/',$d)&&strpos($o,'1.3.6.1.4.1.8072')!==0) $swh=true;
    // HP ProCurve / ArubaOS-Switch (2530, 2620, 2930, 3800 ...) is recognised from the description, e.g. "HP J9773A 2530-24G-PoEP Switch, revision YA.15.10" or "(Formerly ProCurve)". AOS-CX (6100, 8320 ...) has its own text and is left to the OID rules.
    if(!preg_match('/aos-cx|arubaos-cx/',$d)&&preg_match('/^\s*(hp|hewlett)\b.*\bj\d{4}[a-z]\b|formerly procurve|\bprocurve\b|^\s*(hp|aruba)\b.*\bj[a-z]?\d{3,4}[a-z]?\b.*\brevision\s+[a-z]{1,2}\.\d+\.\d+/',$d)) return ['kind'=>'switch','type'=>'hp'];
    $en=function($n) use($o){
        return (bool)preg_match('/^1\.3\.6\.1\.4\.1\.'.$n.'(\.|$)/',$o);
    };
    if($en(6574)) return ['kind'=>'nas','type'=>'synology'];
    if($en(24681)) return ['kind'=>'nas','type'=>'qnap'];
    if($en(789)) return ['kind'=>'san','type'=>'netapp'];
    if($en(40482)) return ['kind'=>'san','type'=>'pure'];
    if($en(116)) return ['kind'=>'san','type'=>'hitachi'];
    if($en(37447)||$en(12925)||$en(11096)) return ['kind'=>'san','type'=>'hpe'];
    if($en(674)){
        if(strpos($o,'1.3.6.1.4.1.674.10892.5')===0) return ['kind'=>'bmc','type'=>'idrac'];
        if(preg_match('/^1\.3\.6\.1\.4\.1\.674\.10893/',$o)||$en(12740)) return ['kind'=>'san','type'=>'dell'];
    }
    if($en(12740)) return ['kind'=>'san','type'=>'dell'];
    if($en(232)&&preg_match('/^1\.3\.6\.1\.4\.1\.232\.9\./',$o)) return ['kind'=>'bmc','type'=>'ilo'];
    if($en(10876)) return ['kind'=>'bmc','type'=>'ipmi'];
    if($en(19046)){
        if(preg_match('/xcc|xclarity|bmc/',$d)) return ['kind'=>'bmc','type'=>'ipmi'];
        if(preg_match('/thinksystem (de|dm)|\bde\d|\bdm\d/',$d)) return ['kind'=>'san','type'=>'lenovo'];
    }
    if($en(2011)&&preg_match('/oceanstor|dorado/',$d)) return ['kind'=>'san','type'=>'oceanstor'];
    if(preg_match('/storwize|flashsystem|spectrum virtualize/',$d)) return ['kind'=>'san','type'=>'ibm'];
    if($en(2636)) return ['kind'=>preg_match('/\bsrx/',$d)?'firewall':(preg_match('/\bmx\d|\bptx|router/',$d)?'router':'switch'),'type'=>'generic'];
    foreach(['25461'=>'firewall','2620'=>'firewall','8741'=>'firewall','3097'=>'firewall','2604'=>'firewall','21067'=>'firewall','14823'=>'ap','17713'=>'ap','25053'=>null,'30065'=>'switch','1916'=>'switch','4413'=>'switch','890'=>'switch','11863'=>'switch','4526'=>'switch','171'=>'switch','1991'=>'switch','674'=>'switch','25506'=>'switch','43'=>'switch'] as $n=>$k) if($en($n)) return ['kind'=>$k?:(preg_match('/\b(ap|access point)\b|^r\d{3}|zoneflex/',$d.' '.$nm)?'ap':'switch'),'type'=>'generic'];
    $vend=['1.3.6.1.4.1.9.'=>['cisco',null],'1.3.6.1.4.1.14988'=>['generic','router'],'1.3.6.1.4.1.41112'=>['unifi',null],'1.3.6.1.4.1.11.'=>['hp',null],'1.3.6.1.4.1.47196'=>['aosc',null],'1.3.6.1.4.1.2011'=>['huawei',null],'1.3.6.1.4.1.29671'=>['meraki',null],'1.3.6.1.4.1.12356'=>['fortigate','firewall']];
    foreach($vend as $p=>$v) if(strpos($o,$p)===0||strpos($o,rtrim($p,'.'))===0&&false) return ['kind'=>$v[1]?:(preg_match('/\b(ap|access point|uap)\b|^u[0-9]-|^uap|nanostation|\bap\d/',$d.' '.$nm)?'ap':'switch'),'type'=>$v[0]];
    if(preg_match('/opnsense/',$d)) return ['kind'=>'firewall','type'=>'opnsense'];
    if(preg_match('/fortigate|fortios/',$d)) return ['kind'=>'firewall','type'=>'fortigate'];
    if(preg_match('/openwrt/',$d)) return ['kind'=>'router','type'=>'openwrt'];
    if(preg_match('/pfsense/',$d)) return ['kind'=>'firewall','type'=>'pfsense'];
    if(preg_match('/routeros|router/',$d)) return ['kind'=>'router','type'=>'generic'];
    if(preg_match('/firewall|fortigate|asa|palo alto/',$d)) return ['kind'=>'firewall','type'=>'generic'];
    if(!empty($swh)) return ['kind'=>'switch','type'=>'generic'];
    if(preg_match('/^(linux|windows|hardware:|freebsd|darwin|vmware esxi|sunos)/',$d)) return ['kind'=>'srv','type'=>''];
    return ['kind'=>'switch','type'=>'generic'];
}
function disc_scan_ip($ip,$comm){
    static $init=false;
    if(!$init){
        if(function_exists('snmp_set_valueretrieval')){
            snmp_set_valueretrieval(SNMP_VALUE_PLAIN);
            snmp_set_quick_print(true);
        }
        $init=true;
    }
    if(!function_exists('snmp2_get')) return null;
    $oid=@snmp2_get($ip,$comm,'1.3.6.1.2.1.1.2.0',350000,0);
    if($oid===false||$oid===null) return null;
    $name=@snmp2_get($ip,$comm,'1.3.6.1.2.1.1.5.0',500000,0);
    $descr=@snmp2_get($ip,$comm,'1.3.6.1.2.1.1.1.0',500000,0);
    $cl=fn($v)=>trim(preg_replace('/^(STRING|OID|Hex-STRING):\s*/i','',(string)$v),"\" \t\r\n");
    $r=['ip'=>$ip,'name'=>mb_substr($cl($name),0,80),'descr'=>mb_substr(preg_replace('/\s+/',' ',$cl($descr)),0,160),'oid'=>$cl($oid)];
    return $r+['guess'=>disc_guess($r['descr'],$r['oid'],$r['name'])];
}
function disc_kinds(){
    return ['srv'=>t('Server','Server'),'switch'=>'Switch','router'=>'Router','firewall'=>t('Brandvägg','Firewall'),'ap'=>t('Accesspunkt','Access point'),'nas'=>'NAS','san'=>'SAN','bmc'=>'BMC'];
}
// Adds a discovered device the same way the respective page does. Returns null on success, otherwise an error message.
function disc_add($it,$comm){
    $pdo=db();
    $ip=trim((string)($it['ip']??''));
    if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) return 'bad ip';
    $kind=(string)($it['kind']??'');
    if(!isset(disc_kinds()[$kind])) return 'bad type';
    if(isset(disc_known()[$ip])) return 'exists';
    $name=trim((string)($it['name']??''));
    $name=mb_substr($name!==''?$name:$ip,0,80);
    $g=disc_guess((string)($it['descr']??''),(string)($it['oid']??''));
    $param=$comm===(setting('snmp_community','public')?:'public')?'default':$comm;
    $ping=function($id) use($pdo){
        $pdo->prepare("INSERT INTO server_checks(server_id,source,kind,target,label) VALUES(?,'tcp','ping','','Ping')")->execute([$id]);
    };
    if($kind==='srv'){
        $pdo->prepare('INSERT INTO servers(name,host) VALUES(?,?)')->execute([$name,$ip]);
        $id=$pdo->lastInsertId();
        $ping($id);
        $pdo->prepare("INSERT INTO server_checks(server_id,source,kind,target,param,label) VALUES(?,'snmp','all','',?,'SNMP')")->execute([$id,$param]);
    }
    else {
        if(in_array($kind,['nas','san'],true)){
            $ty=isset(st_types()[$g['type']])?$g['type']:'generic';
            $role=$kind;
        } elseif($kind==='bmc'){
            $ty=isset(bmc_types()[$g['type']])?$g['type']:'ipmi';
            $role='bmc';
        } else {
            $ty=isset(nw_types()[$g['type']])?$g['type']:'generic';
            $role=$kind;
        }
        $pdo->prepare('INSERT INTO servers(name,host,nw_type,nw_role,nw_conn) VALUES(?,?,?,?,?)')->execute([$name,$ip,$ty,$role,json_encode(['snmp'=>$param])]);
        $ping($pdo->lastInsertId());
    }
    applog('info','config','Autodiscover added '.$kind.': '.$name.' ('.$ip.')');
    return null;
}
// Pings addresses in parallel, at most 8 at a time (one wave at a time) so the network and the server are not loaded. The scan therefore takes a few seconds per 16 addresses. Returns the ones that answered.
// If ping cannot run (proc_open disabled or ping missing) all addresses are returned, so the SNMP scan still works.
function disc_ping_many($ips){
    if(!$ips) return [];
    if(count($ips)>8){
        $o=[];
        foreach(array_chunk($ips,8) as $w){
            $o=array_merge($o,disc_ping_many($w));
        }
        return $o;
    }
    if(stripos(PHP_OS,'WIN')===0){
        $o=[];
        foreach($ips as $ip){
            if(ping_host($ip)[0]) $o[]=$ip;
        }
        return $o;
    }
    if(!function_exists('proc_open')) return $ips;
    $ps=[];
    foreach($ips as $ip){
        $p=@proc_open(['ping','-c','1','-W','1',$ip],[1=>['pipe','w'],2=>['pipe','w']],$pp);
        if(!is_resource($p)) return $ips;
        $ps[$ip]=[$p,$pp];
    }
    $alive=[];
    $t0=microtime(true);
    $left=$ps;
    $cannot=false;
    while($left&&microtime(true)-$t0<4){
        foreach($left as $ip=>[$p,$pp]){
            $st=proc_get_status($p);
            if(!$st['running']){
                $rc=$st['exitcode'];
                if($rc===0) $alive[]=$ip;
                elseif($rc===127||$rc===255) $cannot=true;
                foreach($pp as $x) @fclose($x);
                proc_close($p);
                unset($left[$ip]);
            }
        }
        if($left) usleep(40000);
    }
    foreach($left as $ip=>[$p,$pp]){
        foreach($pp as $x) @fclose($x);
        @proc_terminate($p);
        proc_close($p);
    }
    if($cannot&&!$alive) return $ips;
    return $alive;
}
// All IP addresses that already exist among the devices (also when the device was added by hostname) - used so Autodiscover never adds the same device twice.
function disc_known(){
    static $k=null;
    if($k!==null) return $k;
    $k=[];
    foreach(db()->query('SELECT host FROM servers')->fetchAll(PDO::FETCH_COLUMN) as $h){
        $h=trim((string)$h);
        if($h==='') continue;
        if(filter_var($h,FILTER_VALIDATE_IP)){
            $k[$h]=1;
            continue;
        }
        $ip=@gethostbyname($h);
        if($ip&&$ip!==$h) $k[$ip]=1;
    }
    return $k;
}
