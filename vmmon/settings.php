<?php
require 'config.php';
require 'lib.php';
require_once 'discover_lib.php';
need_login(true);
track_user();
csrf_check();
function save_secret($k){
    $v=$_POST[$k]??null;
    if($v===null) return;
    if($v==='********'){
        $cur=setting($k,'');
        if($cur!==''&&strpos($cur,'enc1:')!==0&&strpos($cur,'plain1:')!==0) set_secret($k,$cur);
        return;
    }
    if($v==='') set_setting($k,'');
    else set_secret($k,$v);
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    $back='general';
    if($a==='save_general'){
        set_setting('use24h',!empty($_POST['use24h'])?1:0);
        $tzp=trim((string)($_POST['tz_pref']??''));
        set_setting('tz_pref',in_array($tzp,timezone_identifiers_list(),true)?$tzp:'');
        set_setting('date_fmt',in_array($_POST['date_fmt']??'',['Y-m-d','m/d/Y','d/m/Y','d.m.Y'],true)?$_POST['date_fmt']:'Y-m-d');
        foreach(['int_tcp'=>30,'int_url'=>60,'int_snmp'=>60,'int_slow'=>900,'int_zabbix'=>60,'int_hosts'=>60] as $k=>$dv) set_setting($k,iv_post($k)??(int)setting($k,$dv));
        set_setting('worker_n',(($_POST['worker_n']??'auto')==='auto')?'auto':(string)min(16,max(1,(int)$_POST['worker_n'])));
        set_setting('ping_fail_n',min(60,max(1,(int)($_POST['ping_fail_n']??3))));
        set_setting('retention_days',max(1,(int)($_POST['retention_days']??30)));
        set_setting('trusted_proxies',preg_replace('/[^0-9a-fA-F:.,]/','',(string)($_POST['trusted_proxies']??'')));
        set_setting('log_retention_days',max(1,(int)($_POST['log_retention_days']??90)));
        set_setting('sys_lang',($_POST['sys_lang']??'')==='en'?'en':'sv');
        $_SESSION['flash']=t('Inställningarna sparades.','Settings saved.');
    }
    if($a==='save_security'){
        $back='security';
        set_setting('session_hours',max(0,min(8760,(int)($_POST['session_hours']??0))));
        set_setting('totp_remember_days',max(0,min(365,(int)($_POST['totp_remember_days']??30))));
        set_setting('enforce_2fa',!empty($_POST['enforce_2fa'])?1:0);
        foreach(['lock_attempts'=>5,'lock_window'=>5,'lock_minutes'=>15] as $lk=>$ld) set_setting($lk,max(1,min(1440,(int)($_POST[$lk]??$ld))));
        $pwWant=!empty($_POST['pw_login_off']);
        $pwCur=setting('pw_login_off','0')==='1';
        $msgs=[];
        if($pwWant&&!$pwCur){
            $pe=pw_off_check((int)$_SESSION['u']['id']);
            if($pe===''&&empty($_POST['pw_off_confirm'])) $pe=t('Bekräftelsen saknas.','Confirmation missing.');
            if($pe!==''){
                $pwWant=false;
                $msgs[]=t('Lösenordsinloggningen stängdes inte av: ','Password login was not disabled: ').$pe;
            } else applog('warning','auth','Password login disabled by '.$_SESSION['u']['username']);
        }
        elseif(!$pwWant&&$pwCur) applog('warning','auth','Password login re-enabled by '.$_SESSION['u']['username']);
        set_setting('pw_login_off',$pwWant?1:0);
        set_setting('oidc_name',mb_substr(trim((string)($_POST['oidc_name']??'')),0,40)?:'OAuth Login');
        set_setting('oidc_issuer',rtrim(trim((string)($_POST['oidc_issuer']??'')),'/'));
        set_setting('oidc_client_id',trim((string)($_POST['oidc_client_id']??'')));
        if(trim((string)($_POST['oidc_secret']??''))!=='') set_secret('oidc_secret',trim((string)$_POST['oidc_secret']));
        set_setting('oidc_scopes',trim(preg_replace('/[^A-Za-z0-9_:. -]/','',(string)($_POST['oidc_scopes']??'')))?:'openid profile email');
        set_setting('oidc_create',!empty($_POST['oidc_create'])?1:0);
        set_setting('oidc_role_claim',preg_replace('/[^A-Za-z0-9_.:\/-]/','',(string)($_POST['oidc_role_claim']??'')));
        set_setting('oidc_role_admin',mb_substr(trim((string)($_POST['oidc_role_admin']??'')),0,200));
        set_setting('oidc_role_demote',!empty($_POST['oidc_role_demote'])?1:0);
        $oOn=!empty($_POST['oidc_on']);
        if($oOn){
            $oe=oidc_check();
            if($oe!==''){
                $oOn=false;
                $msgs[]=t('SSO aktiverades inte: ','SSO was not enabled: ').$oe;
            }
        }
        set_setting('oidc_on',$oOn?1:0);
        if($msgs) $_SESSION['flash']=t('Inställningarna sparades.','Settings saved.').' '.implode(' ',$msgs);
        else
        $_SESSION['flash']=t('Inställningarna sparades.','Settings saved.');
    }
    if($a==='save_dashboard'){
        foreach(['cpu','mem','disk'] as $k){
            $n=min(98,max(1,(int)($_POST["thr_{$k}_n"]??75)));
            $w=min(99,max($n+1,(int)($_POST["thr_{$k}_w"]??85)));
            set_setting("thr_{$k}_n",$n);
            set_setting("thr_{$k}_w",$w);
        }
        {
            $c=min(363,max(1,(int)($_POST['thr_cert_c']??14)));
            $w=min(364,max($c+1,(int)($_POST['thr_cert_w']??30)));
            set_setting('thr_cert_c',$c);
            set_setting('thr_cert_w',$w);
        }
        {
            $n=min(4998,max(1,(int)($_POST['thr_ms_n']??200)));
            $w=min(4999,max($n+1,(int)($_POST['thr_ms_w']??500)));
            set_setting('thr_ms_n',$n);
            set_setting('thr_ms_w',$w);
        }
        set_setting('title_own_name',!empty($_POST['title_own_name'])?1:0);
        set_setting('sound_alert',!empty($_POST['sound_alert'])?1:0);
        set_setting('cmp_hide_os',!empty($_POST['cmp_hide_os'])?1:0);
        set_setting('cmp_hide_vm',!empty($_POST['cmp_hide_vm'])?1:0);
        set_setting('cmp_usage',!empty($_POST['cmp_usage'])?1:0);
        set_setting('cmp_border',!empty($_POST['cmp_border'])?1:0);
        set_setting('sound_type',isset(snd_types()[$_POST['sound_type']??''])?$_POST['sound_type']:'classic');
        foreach(['cpu','mem','disk','dk','card'] as $hk) set_setting('hover_'.$hk,!empty($_POST['hover_'.$hk])?1:0);
        $_SESSION['flash']=t('Inställningarna sparades.','Settings saved.');
    }
    if($a==='icons_fetch'){
        $back='icons';
        [$ok,$m]=icon_fetch_lib();
        $_SESSION['flash']=$ok?'✔ '.t('Ikonbiblioteken hämtades ','Icon libraries downloaded ').'('.$m.')':'✖ '.$m;
        applog($ok?'info':'error','settings','Icon libraries: '.$m);
    }
    if($a==='icon_upload'){
        $back='icons';
        $f=$_FILES['svg']??null;
        $svg=($f&&$f['error']===UPLOAD_ERR_OK&&$f['size']<=150000)?icon_sanitize_svg((string)file_get_contents($f['tmp_name'])):null;
        if($svg===null) $_SESSION['flash']='✖ '.t('Ogiltig SVG (max 150 kB).','Invalid SVG (max 150 kB).');
        else {
            $nm=trim((string)($_POST['name']??''));
            if($nm==='') $nm=preg_replace('/\.svg$/i','',(string)$f['name']);
            db()->prepare('INSERT INTO icons(name,svg) VALUES(?,?)')->execute([mb_substr($nm,0,80),$svg]);
            $_SESSION['flash']=t('Ikonen laddades upp.','Icon uploaded.');
        }
    }
    if($a==='icon_del'){
        $back='icons';
        $iid=(int)($_POST['id']??0);
        db()->prepare('DELETE FROM icons WHERE id=?')->execute([$iid]);
        db()->prepare("UPDATE server_checks SET icon='' WHERE icon=?")->execute(['up:'.$iid]);
        $_SESSION['flash']=t('Ikonen togs bort.','Icon deleted.');
    }
    if(in_array($a,['save_snmp_v2','save_snmp_v3','save_oids','save_disc'],true)){
        $back='snmp';
        $ajax=!empty($_POST['ajax']);
        $extra=[];
        if($a==='save_snmp_v2') set_setting('snmp_community',trim($_POST['snmp_community']??'')?:'public');
        if($a==='save_snmp_v3'){
            set_setting('snmp3_user',trim($_POST['snmp3_user']??''));
            foreach(['snmp3_level'=>['noAuthNoPriv','authNoPriv','authPriv'],'snmp3_auth_proto'=>['MD5','SHA','SHA224','SHA256','SHA384','SHA512'],'snmp3_priv_proto'=>['DES','AES','AES192','AES256']] as $k=>$ok) set_setting($k,in_array($_POST[$k]??'',$ok)?$_POST[$k]:$ok[$k==='snmp3_level'?2:($k==='snmp3_auth_proto'?1:1)]);
            save_secret('snmp3_auth_pass');
            save_secret('snmp3_priv_pass');
        }
        if($a==='save_oids'){
            $oids=[];
            $nm=(array)($_POST['oid_name']??[]);
            $sv=(array)($_POST['oid_srv']??[]);
            foreach((array)($_POST['oid_val']??[]) as $i=>$o){
                $o=trim((string)$o);
                if($o===''||!preg_match('/^[\w.:\-]+$/',$o)) continue;
                $x=['name'=>trim((string)($nm[$i]??'')),'oid'=>$o];
                $ids=array_values(array_unique(array_filter(array_map('intval',(array)($sv[$i]??[])))));
                if($ids) $x['servers']=$ids;
                $oids[]=$x;
                if(count($oids)>=20) break;
            }
            set_setting('snmp_oids',json_encode($oids));
        }
        if($a==='save_disc'){
            $bad=disc_save_from_post();
            $extra=['bad'=>$bad,'map'=>$GLOBALS['disc_map']??[]];
            if($bad&&!$ajax) $_SESSION['flash']=t('Något nät hade fel format och sparades inte. Använd till exempel 10.10.10.0/24.','A network had an invalid format and was not saved. Use for example 10.10.10.0/24.');
        }
        if($ajax){
            header('Content-Type: application/json');
            echo json_encode(['ok'=>true]+$extra);
            exit;
        }
        $_SESSION['flash']=$_SESSION['flash']??t('Inställningarna sparades.','Settings saved.');
    }
    if($a==='save_notif'){
        $sect=in_array($_POST['sect']??'',['email','tg','wh','signal','sms','ntfy'],true)?$_POST['sect']:'email';
        $back='notifications&n='.$sect;
        $KEYS=['email'=>['smtp_host','smtp_user','smtp_from','smtp_from_name','alarm_contacts'],'tg'=>['tg_chat','tg_thread'],'wh'=>['wh_url','wh_header'],'sms'=>['sms_url','sms_from','sms_to','sms_user','sms_header','sms_body'],'signal'=>['signal_url','signal_from','signal_to','signal_header'],'ntfy'=>['ntfy_pub_topic','ntfy_own_url','ntfy_own_topic']];
        foreach($KEYS[$sect] as $k) set_setting($k,trim($_POST[$k]??''));
        if($sect==='email'){
            set_setting('smtp_port',(int)(($_POST['smtp_port']??'')?:25));
            set_setting('smtp_sec',in_array($_POST['smtp_sec']??'',['none','tls','ssl'])?$_POST['smtp_sec']:'none');
            save_secret('smtp_pass');
        }
        if($sect==='tg') save_secret('tg_token');
        if($sect==='wh'){
            set_setting('wh_format',in_array($_POST['wh_format']??'',['json','slack','discord'])?$_POST['wh_format']:'json');
            save_secret('wh_secret');
        }
        if($sect==='signal') save_secret('signal_secret');
        if($sect==='sms'){
            save_secret('sms_pass');
            save_secret('sms_secret');
            set_setting('sms_method',($_POST['sms_method']??'')==='GET'?'GET':'POST');
            set_setting('sms_format',($_POST['sms_format']??'')==='json'?'json':'form');
            set_setting('sms_max',max(40,min(1000,(int)(($_POST['sms_max']??'')?:300))));
        }
        if($sect==='ntfy'){
            set_setting('ntfy_pub',!empty($_POST['ntfy_pub'])?'1':'0');
            set_setting('ntfy_own',!empty($_POST['ntfy_own'])?'1':'0');
            set_setting('ntfy_own_url',rtrim(trim((string)($_POST['ntfy_own_url']??'')),'/'));
            save_secret('ntfy_pub_token');
            save_secret('ntfy_own_token');
        }
        $_SESSION['flash']=t('Inställningarna sparades.','Settings saved.');
    }
    if($a==='test'){
        $back='notifications&n=email';
        $e=send_mail($_POST['to']??'','VM Monitor test',t('Testmail från VM Monitor.','Test mail from VM Monitor.'));
        $_SESSION['flash']=$e?'✖ '.$e:'✔ '.t('Mailet skickades.','Mail sent.');
    }
    if($a==='test_tg'){
        $back='notifications&n=tg';
        $e=tg_send('✅ VM Monitor – '.t('testmeddelande','test message'));
        $_SESSION['flash']=$e?'✖ '.$e:'✔ '.t('Meddelandet skickades.','Message sent.');
    }
    if($a==='test_wh'){
        $back='notifications&n=wh';
        $e=wh_send(['event'=>'test','subject'=>'VM Monitor test','message'=>'Test','time'=>date('c')],'✅ VM Monitor – '.t('testmeddelande','test message'));
        $_SESSION['flash']=$e?'✖ '.$e:'✔ '.t('Webhook-anropet lyckades.','Webhook call succeeded.');
    }
    if($a==='test_signal'){
        $back='notifications&n=signal';
        $e=signal_send('✅ VM Monitor – '.t('testmeddelande','test message'));
        $_SESSION['flash']=$e?'✖ '.$e:'✔ '.t('Signal-meddelandet skickades.','Signal message sent.');
    }
    if($a==='test_ntfy'){
        $back='notifications&n=ntfy';
        $e=ntfy_send('VM Monitor','✅ '.t('testmeddelande','test message'),'ok');
        $_SESSION['flash']=$e?'✖ '.$e:'✔ '.t('Meddelandet skickades.','Message sent.');
    }
    if($a==='test_push'){
        $back='notifications&n=push';
        $e=push_send('VM Monitor','✅ '.t('testmeddelande','test message'),'ok');
        $_SESSION['flash']=$e?'✖ '.$e:'✔ '.t('Meddelandet skickades till de registrerade enheterna.','Message sent to the registered devices.');
    }
    if($a==='push_del'){
        $back='notifications&n=push';
        db()->prepare('DELETE FROM push_subs WHERE id=?')->execute([(int)($_POST['id']??0)]);
        $_SESSION['flash']=t('Enheten togs bort.','Device removed.');
    }
    if($a==='test_sms'){
        $back='notifications&n=sms';
        $e=sms_send('VM Monitor: '.t('testmeddelande','test message'));
        $_SESSION['flash']=$e?'✖ '.$e:'✔ '.t('SMS-anropet lyckades.','SMS call succeeded.');
    }

    if($a==='save_traps'){
        $back='traps';
        $P=fn($k)=>!empty($_POST[$k])?1:0;
        set_setting('trap_on',$P('trap_on'));
        set_setting('syslog_on',$P('syslog_on'));
        set_setting('trap_port',max(1,min(65535,(int)(($_POST['trap_port']??'')?:162))));
        set_setting('syslog_port',max(1,min(65535,(int)(($_POST['syslog_port']??'')?:514))));
        set_setting('syslog_tcp_on',$P('syslog_tcp_on'));
        set_setting('syslog_tcp_port',max(1,min(65535,(int)(($_POST['syslog_tcp_port']??'')?:514))));
        set_setting('trap_comm',mb_substr(trim((string)($_POST['trap_comm']??'')),0,300));
        set_setting('log_unknown',$P('log_unknown'));
        set_setting('log_nopass',$P('log_nopass'));
        set_setting('log_maxsev',max(0,min(7,(int)($_POST['log_maxsev']??7))));
        set_setting('log_keep',max(1,min(3650,(int)(($_POST['log_keep']??'')?:30))));
        set_setting('log_rate',max(0,min(1000000,(int)trim((string)($_POST['log_rate']??'6000')))));
        set_setting('log_keepraw',$P('log_keepraw'));
        set_setting('log_sum_keep',max(1,min(3650,(int)(($_POST['log_sum_keep']??'')?:730))));
        set_setting('log_ignore',mb_substr(trim((string)($_POST['log_ignore']??'')),0,4000));
        $old=[];
        foreach((json_decode(secret('trap_v3'),true)?:[]) as $x) $old[$x['u']??'']=$x;
        $new=[];
        foreach((array)($_POST['v3_u']??[]) as $i=>$u){
            $u=trim((string)$u);
            if($u===''||isset($new[$u])) continue;
            $ap=strtolower((string)($_POST['v3_ap'][$i]??'sha'));
            $pp=strtolower((string)($_POST['v3_pp'][$i]??''));
            $aw=(string)($_POST['v3_aw'][$i]??'');
            $pw=(string)($_POST['v3_pw'][$i]??'');
            if($aw==='********') $aw=$old[$u]['aw']??'';
            if($pw==='********') $pw=$old[$u]['pw']??'';
            $new[$u]=['u'=>mb_substr($u,0,64),'ap'=>in_array($ap,['md5','sha','sha256','sha384','sha512'],true)?$ap:'sha','aw'=>$aw,'pp'=>in_array($pp,['aes','des'],true)?$pp:'','pw'=>$pw];
        }
        set_secret('trap_v3',json_encode(array_values($new)));
        $_SESSION['flash']=t('Sparat. Mottagaren läser om inställningarna inom ~10 sekunder.','Saved. The receiver reloads the settings within ~10 seconds.');
        applog('info','recv','Trap/syslog settings saved');
    }
    if($a==='save_zbx'){
        $back='zabbix';
        set_setting('zbx_active_on',empty($_POST['zbx_active_on'])?'0':'1');
        set_setting('zbx_active_port',max(1,min(65535,(int)(($_POST['zbx_active_port']??'')?:10051))));
        set_setting('zbx_active_delay',max(10,min(3600,(int)(($_POST['zbx_active_delay']??'')?:60))));
        set_secret('zbx_active_token',trim((string)($_POST['zbx_active_token']??'')));
        $_SESSION['flash']=t('Sparat. Lyssnaren läser om inställningarna inom ~10 sekunder.','Saved. The listener reloads the settings within ~10 seconds.');
        applog('info','zabbix','Zabbix active settings saved');
    }
    if($a==='api_create'){
        $back='api';
        require_once 'api_lib.php';
        if(api_tokens_ok()){
            $_SESSION['api_new']=api_new_token((string)($_POST['name']??''),(int)$_SESSION['u']['id']);
            applog('info','api','API token created: '.mb_substr((string)($_POST['name']??''),0,80));
        } else $_SESSION['flash']=t('Kör SQL-migreringen (sql/3.17.sql) först.','Run the SQL migration (sql/3.17.sql) first.');
    }
    if($a==='api_toggle'){
        $back='api';
        db()->prepare('UPDATE api_tokens SET enabled=1-enabled WHERE id=?')->execute([(int)($_POST['id']??0)]);
    }
    if($a==='api_del'){
        $back='api';
        db()->prepare('DELETE FROM api_tokens WHERE id=?')->execute([(int)($_POST['id']??0)]);
        applog('info','api','API token deleted');
    }
    if($a==='mib_upload'){
        $back='mibs';
        $ok=0;
        $bad=[];
        $F=$_FILES['mibs']??null;
        if($F&&is_array($F['name'])) foreach($F['name'] as $i=>$nm){
            if(($F['error'][$i]??4)!==0){
                if(($F['error'][$i]??4)!==4) $bad[]=$nm;
                continue;
            }
            $data=@file_get_contents($F['tmp_name'][$i]);
            if($data===false) continue;
            $items=[];
            if(preg_match('/\.zip$/i',$nm)&&class_exists('ZipArchive')){
                $z=new ZipArchive;
                if($z->open($F['tmp_name'][$i])===true){
                    for($k=0;$k<min($z->numFiles,3000);$k++){
                        $en=$z->getNameIndex($k);
                        if(substr($en,-1)==='/') continue;
                        $st=$z->statIndex($k);
                        if(($st['size']??0)>5000000) continue;
                        $items[basename($en)]=$z->getFromIndex($k);
                    }
                    $z->close();
                }
            } else $items[$nm]=$data;
            foreach($items as $fn=>$tx){
                if(!is_string($tx)||strlen($tx)>5000000) continue;
                try{
                    if(mib_add($tx,$fn)) $ok++;
                    else $bad[]=$fn;
                }catch(Throwable $e){
                    $bad[]=$fn;
                }
            }
        }
        try{
            [$nn,$un,$uc]=mib_rebuild();
            $_SESSION['flash']=t("MIB: $ok fil(er) inlästa, $nn namn kända".($uc?", $uc kunde inte lösas upp (saknade MIB-filer, se listan)":'').($bad?'. Kunde inte läsas: '.implode(', ',array_slice($bad,0,8)):''),"MIB: $ok file(s) read, $nn names known".($uc?", $uc could not be resolved (missing MIB files, see the list)":'').($bad?'. Could not read: '.implode(', ',array_slice($bad,0,8)):''));
            applog('info','settings',"MIB upload: $ok files, $nn names");
        }catch(Throwable $e){
            $_SESSION['flash']=t('MIB: databasfel – kör senaste SQL-filen under Uppdatera. ','MIB: database error – run the latest SQL file on the Update tab. ').$e->getMessage();
        }
    }
    if($a==='mib_seed'){
        $back='mibs';
        try{
            $nn=mib_seed();
            $_SESSION['flash']=$nn===null?t('MIB: den medföljande filen saknas eller zlib saknas.','MIB: the bundled file is missing or zlib is not available.'):t("MIB: $nn moduler inlästa från de medföljande.","MIB: $nn modules loaded from the bundled set.");
        }catch(Throwable $e){
            $_SESSION['flash']=t('MIB: databasfel – kör senaste SQL-filen under Uppdatera. ','MIB: database error – run the latest SQL file on the Update tab. ').$e->getMessage();
        }
    }
    if($a==='mib_del'){
        $back='mibs';
        db()->prepare('DELETE FROM mib_files WHERE id=?')->execute([(int)($_POST['id']??0)]);
        try{
            mib_rebuild();
        }catch(Throwable $e){}
    }
    if(in_array($a,['save_general','save_security','save_snmp_v2','save_snmp_v3','save_oids','save_disc','save_notif'],true)) applog('info','settings','Settings saved: '.$back);
    if($a==='test'&&!empty($e)) applog('error','notify','Email test: '.$e);
    if($a==='test_tg') applog($e?'error':'info','notify','Telegram test: '.($e?:'OK'));
    if($a==='test_wh') applog($e?'error':'info','notify','Webhook test: '.($e?:'OK'));
    if($a==='test_sms') applog($e?'error':'info','notify','SMS test: '.($e?:'OK'));
    if($a==='test_ntfy') applog($e?'error':'info','notify','ntfy test: '.($e?:'OK'));
    if($a==='test_push') applog($e?'error':'info','notify','Push test: '.($e?:'OK'));
    header('Location: settings.php?v='.$back);
    exit;
}
$v=in_array($_GET['v']??'',['security','snmp','notifications','icons','zabbix','traps','api','mibs'])?$_GET['v']:'general';
function ib($sv,$en){
    return ' <button type="button" class="ib" data-i="'.h(t($sv,$en)).'" aria-label="info">i</button>';
}
function f($label,$name,$def,$type='text',$extra='',$inf=''){
    return '<label class="f"><span>'.$label.$inf.'</span><input name="'.$name.'" type="'.$type.'" value="'.h(setting($name,$def)).'" '.$extra.'></label>';
}
function sf($label,$name,$extra=''){
    return '<label class="f">'.$label.'<input name="'.$name.'" type="password" value="'.(setting($name,'')!==''?'********':'').'" autocomplete="new-password" onfocus="this.select()" '.$extra.'></label>';
}
function opts($name,$list,$cur){
    $o='<select name="'.$name.'">';
    foreach($list as $k=>$n) $o.='<option value="'.h(is_int($k)?$n:$k).'"'.((is_int($k)?$n:$k)===$cur?' selected':'').'>'.h($n).'</option>';
    return $o.'</select>';
}
ob_start(function($b){
    $f=function($h){
            return preg_replace_callback('/<input\b([^>]*)>/i',function($m){
                $a=$m[1];
                    if(preg_match('/type=["\'](hidden|checkbox|radio|submit)["\']/i',$a)) return $m[0];
                    $x='';
                    foreach(['data-bwignore="true"','data-1p-ignore','data-lpignore="true"','data-form-type="other"'] as $at){
                        if(stripos($a,strtok($at,'='))===false) $x.=' '.$at;
                    }
                    if(stripos($a,'autocomplete=')===false) $x.=' autocomplete="off"';
                    return '<input'.$a.$x.'>';
                },$h);
        };
        $p=preg_split('/(<script\b.*?<\/script>)/is',$b,-1,PREG_SPLIT_DELIM_CAPTURE);
        foreach($p as $i=>$x) if($i%2===0) $p[$i]=$f($x);
        return implode('',$p);
    });
top(t('Inställningar','Settings'));
flash();
?>
<h2><?= t('Inställningar','Settings') ?></h2>
<?php settings_tabs($v); ?>
<?php if($v==='general'): $wa=time()-(int)setting('worker_beat',0); ?>
<p data-live class="card <?= $wa<30?'okt':'badt' ?>"><?= $wa<30?'● '.t('Bakgrundsprocessen körs (senast för '.$wa.' s sedan) – kontroller och larm går även när ingen har dashboarden öppen.','The background worker is running (last seen '.$wa.' s ago) – checks and alerts run even when nobody has the dashboard open.'):'○ '.t('Ingen bakgrundsprocess – kontroller och larm körs just nu bara medan någon har dashboarden öppen. Starta worker.php som tjänst (se README).','No background worker – checks and alerts currently only run while someone has the dashboard open. Start worker.php as a service (see README).') ?></p>
<form method="post" class="sg"><?= csrf_field() ?><input type="hidden" name="a" value="save_general">
<h3><?= t('Allmänna inställningar','General settings') ?></h3>
<div class="card gs"><label class="f"><span><?= t('Språk för larmmail och felmeddelanden','Language for alert mails and error messages') ?><?= ib('Språket som används i larmmail och felmeddelanden som skickas av systemet.','The language used in alert mails and error messages sent by the system.') ?></span><?= opts('sys_lang',['sv'=>'Svenska','en'=>'English'],setting('sys_lang','sv')) ?></label>
<?= f(t('Betrodda proxyservrar (IP, kommaseparerade)','Trusted proxies (IP, comma separated)'),'trusted_proxies','','text','placeholder="10.10.100.10" size="30"',ib('IP-adressen till din reverse proxy (t.ex. Nginx Proxy Manager). Då används besökarens riktiga IP i loggar och vid kontolåsning.','The IP of your reverse proxy (e.g. Nginx Proxy Manager). Logs and account lockouts then use the visitor\'s real IP.')) ?>
<label class="chk"><input type="checkbox" name="use24h" value="1"<?= setting('use24h','1')==='0'?'':' checked' ?>> <?= t('Använd 24-timmarsklocka','Use 24h clock') ?></label><label class="f"><?= t('Tidszon','Time zone') ?><?= ib('Tidszonen för alla tider i systemet: webben, bakgrundsprocessen, mottagaren för trap/syslog och databasen. Tomt = webbserverns PHP-inställning.','The time zone for all times in the system: web, background worker, trap/syslog receiver and database. Empty = the web server PHP setting.') ?><select name="tz_pref"><option value=""><?= t('Serverns standard','Server default') ?> (<?= h(date_default_timezone_get()) ?>)</option><?php
$tzc=(string)setting('tz_pref','');
foreach(timezone_identifiers_list() as $z) echo '<option'.($z===$tzc?' selected':'').'>'.h($z).'</option>';
?></select></label>
<label class="f"><?= t('Datumformat','Date format') ?><select name="date_fmt"><?php foreach(['Y-m-d'=>'2026-11-16 (ÅÅÅÅ-MM-DD)','d.m.Y'=>'16.11.2026 (DD.MM.ÅÅÅÅ)','d/m/Y'=>'16/11/2026 (DD/MM/ÅÅÅÅ)','m/d/Y'=>'11/16/2026 (MM/DD/ÅÅÅÅ)'] as $dv=>$dl) echo '<option value="'.$dv.'"'.(df_fmt()===$dv?' selected':'').'>'.h(lang()==='en'?str_replace(['ÅÅÅÅ','MM','DD'],['YYYY','MM','DD'],$dl):$dl).'</option>'; ?></select></label>
<h4><?= t('Historik','History') ?></h4>
<?= f(t('Spara loggar (dagar)','Keep logs (days)'),'log_retention_days','90','number','',ib('Hur många dagar loggarna sparas innan de rensas.','How many days logs are kept before they are purged.')) ?>
<?= f(t('Spara historik: uptime, larm och belastningsgrafer (dagar)','Keep history: uptime, alerts and load graphs (days)'),'retention_days','30','number','',ib('Hur många dagar uptime-statistik, larmhistorik och belastningsgrafer sparas.','How many days uptime statistics, alert history and load graphs are kept.')) ?>
<h4><?= t('Standardintervall för kontroller (minst 10 sekunder, högst 7 dagar)','Default check intervals (minimum 10 seconds, maximum 7 days)') ?></h4>
<div class="inline gsi"><?php
foreach([['TCP / ping','int_tcp',30],['URL','int_url',60],['SNMP','int_snmp',60],[t('SNMP: sällan ändrade data','SNMP: rarely changing data'),'int_slow',900],['Zabbix-agent','int_zabbix',60],[t('Virtualisering','Virtualization'),'int_hosts',60]] as [$il,$ik,$id0]) {
    $ii=['int_snmp'=>ib('Gäller all SNMP-pollning: servrar, nätverksenheter, lagring och BMC. Enskilda enheter kan ha eget intervall.','Applies to all SNMP polling: servers, network devices, storage and BMC. Individual devices can have their own interval.'),'int_slow'=>ib('Hur ofta uppgifter som sällan ändras läses om: modell, serienummer, plats och kontakt, samt diskarna på brandväggar och UniFi Cloud Key. CPU, minne, temperatur, fläktar och trafik läses vid varje SNMP-poll. Minst 60 sekunder; är SNMP-intervallet längre används det.','How often data that rarely changes is read again: model, serial number, location and contact, and the disks on firewalls and UniFi Cloud Keys. CPU, memory, temperature, fans and traffic are read on every SNMP poll. At least 60 seconds; if the SNMP interval is longer it is used instead.')][$ik]??'';
    echo '<label class="f"><span>'.$il.$ii.'</span>'.iv_field((int)setting($ik,$id0),$ik).'</label>';
}
?>
</div>
<?php
$wn=setting('worker_n','auto');
$wi=json_decode((string)setting('worker_info',''),true);
?>
<label class="f"><span><?= t('Pollare (parallella processer)','Pollers (parallel processes)') ?><?= ib('Bakgrundsprocessen startar så många pollare automatiskt och startar om dem om de dör. Auto väljer efter antal kontroller och enheter (en pollare per ca 15 nätverksenheter eller 300 kontroller, högst 8). 1 = allt körs i en process. Ändringen slår igenom inom en halv minut.','The background process starts this many pollers automatically and restarts them if they die. Auto chooses by the number of checks and devices (one poller per ~15 network devices or 300 checks, max 8). 1 = everything runs in one process. Takes effect within half a minute.') ?></span><select name="worker_n"><?php foreach(['auto',1,2,3,4,6,8,12,16] as $o) echo '<option value="'.$o.'"'.((string)$wn===(string)$o?' selected':'').'>'.($o==='auto'?t('Auto','Auto'):$o).'</option>'; ?></select><?php if(!empty($wi['n'])&&time()-(int)($wi['ts']??0)<300) echo ' <span class="mut">'.t('Nu: ','Now: ').(int)$wi['n'].'</span>'; ?></label>
<?= f(t('Ping: antal missade pingar i rad innan enheten blir röd','Ping: missed pings in a row before the device turns red'),'ping_fail_n','3','number','min="1" max="60"',ib('Vid en missad ping pingas enheten igen varje sekund (kräver bakgrundsprocessen). Först när så här många pingar i rad uteblivit markeras den som nere och larmar. 1 = direkt.','After a missed ping the device is pinged again every second (needs the background worker). Only after this many pings in a row without reply is it marked down and alerts. 1 = immediately.')) ?>
</div>
<button class="btn"><?= t('Spara','Save') ?></button></form>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_dashboard">
<h3><?= t('Dashboardinställningar','Dashboard settings') ?></h3>
<div class="card">
<h4 style="margin-top:0"><?= t('Allmänt','General') ?></h4>
<label class="chk"><input type="checkbox" name="title_own_name" value="1"<?= setting('title_own_name','0')==='1'?' checked':'' ?>> <?= t('Visa eget namn på enheter som saknar hostname','Show own name for devices when hostname is missing') ?><?= ib('Rubrik och kortnamn är hostname om enheten har ett, annars IP-adressen. Med detta valt används istället namnet du angav när enheten lades till.','Page and card titles use the hostname when the device has one, otherwise the IP address. With this on, the name you entered when adding the device is used instead.') ?></label>
<hr style="border:0;border-top:1px solid var(--bd);margin:14px 0">
<label class="chk"><input type="checkbox" name="sound_alert" value="1"<?= setting('sound_alert','1')==='0'?'':' checked' ?>> <?= t('Spela en signal en gång när en server, tjänst eller enhet blir kritisk','Play a signal once when a server, service or device becomes critical') ?><?= ib('Webbläsare kräver ett klick på sidan innan ljud får spelas. Ljudet gäller alla användare och kan överstyras i Min profil.','Browsers require a click on the page before sound may play. The sound applies to all users and can be overridden in My profile.') ?></label>
<label class="f" style="max-width:340px;margin-top:8px"><select name="sound_type" id="gsnd"><?php foreach(snd_types() as $k=>$n) echo '<option value="'.h($k).'"'.(setting('sound_type','classic')===$k?' selected':'').'>'.h($n).'</option>'; ?></select></label>
<p><button type="button" class="btn sm" id="gplay">🔔 <?= t('Spela upp','Preview') ?></button></p>
<script src="assets/sounds.js"></script><script>
(function () {
    var s = document.getElementById('gsnd'),
        b = document.getElementById('gplay');
    b.onclick = function () {
        VMSND.preview(s.value);
    };
})();
</script>
<hr style="border:0;border-top:1px solid var(--bd);margin:14px 0">
<h4><?= t('Gränsvärden (CPU, minne, disk, svarstid, certifikat)','Thresholds (CPU, memory, disk, response time, certificate)') ?><?= ib('Dra i reglagen. Varning och Kritisk justeras automatiskt så nivåerna aldrig överlappar. Gäller färgerna och statusen på dashboarden.','Drag the sliders. Warning and Critical adjust automatically so the levels never overlap. Applies to colors and status on the dashboard.') ?></h4>
<div class="gst">
<div class="thr3"><?php
foreach(['cpu'=>'CPU','mem'=>t('Minne','Memory'),'disk'=>'Disk','ms'=>t('Svarstid','Response time')] as $k=>$lbl): $ms=$k==='ms';
$mx=$ms?5000:100;
$dn=$ms?200:75;
$dw=$ms?500:85;
$n=min($mx-2,max(1,(int)setting("thr_{$k}_n",$dn)));
$w=min($mx-1,max($n+1,(int)setting("thr_{$k}_w",$dw)));
$u=$ms?'ms':'%';
?>
<div class="thr" data-max="<?= $mx ?>" data-u="<?= $u ?>"><div class="thr-h"><b><?= $lbl ?></b> <span class="thr-t mut"></span></div><div class="thr-bar"><i class="g"></i><i class="y"></i><i class="r"></i></div>
<label class="f"><?= t('Normal upp till','Normal up to') ?> (<?= $u ?>)<input type="range" min="1" max="<?= $mx-2 ?>" name="thr_<?= $k ?>_n" value="<?= $n ?>"></label>
<label class="f"><?= t('Varning upp till','Warning up to') ?> (<?= $u ?>)<input type="range" min="2" max="<?= $mx-1 ?>" name="thr_<?= $k ?>_w" value="<?= $w ?>"></label></div>
<?php endforeach; ?>
<?php
$cc=min(363,max(1,(int)setting('thr_cert_c',14)));
$cw=min(364,max($cc+1,(int)setting('thr_cert_w',30)));
?>
<div class="thr cert" data-max="365"><div class="thr-h"><b><?= t('Certifikat','Certificate') ?></b> <span class="thr-t mut"></span></div><div class="thr-bar"><i class="r"></i><i class="y"></i><i class="g"></i></div>
<label class="f"><?= t('Kritisk under','Critical below') ?> (<?= t('dagar kvar','days left') ?>)<input type="range" min="1" max="363" name="thr_cert_c" value="<?= $cc ?>"></label>
<label class="f"><?= t('Varning under','Warning below') ?> (<?= t('dagar kvar','days left') ?>)<input type="range" min="2" max="364" name="thr_cert_w" value="<?= $cw ?>"></label></div>
</div></div>
<script>
(function () {
    var L = LANG === 'en' ? ['Normal', 'Warning', 'Critical'] : ['Normal', 'Varning', 'Kritisk'];
    document.querySelectorAll('.thr:not(.cert)').forEach(function (b) {
        var n = b.querySelector('[name$=_n]'),
            w = b.querySelector('[name$=_w]'),
            bar = b.querySelectorAll('.thr-bar i'),
            tx = b.querySelector('.thr-t');
        var M = +b.getAttribute('data-max'),
            U = b.getAttribute('data-u');
        function draw() {
            var a = +n.value,
                c = +w.value;
            bar[0].style.width = (a / M) * 100 + '%';
            bar[1].style.width = ((c - a) / M) * 100 + '%';
            bar[2].style.width = ((M - c) / M) * 100 + '%';
            tx.textContent = L[0] + ' 0–' + a + U + '  ·  ' + L[1] + ' ' + (a + 1) + '–' + c + U + '  ·  ' + L[2] + ' >' + c + U;
        }
        n.oninput = function () {
            if (+w.value <= +n.value) w.value = Math.min(M - 1, +n.value + 1);
            if (+n.value >= +w.value) n.value = +w.value - 1;
            draw();
        };
        w.oninput = function () {
            if (+n.value >= +w.value) n.value = +w.value - 1;
            draw();
        };
        draw();
    });
})();
</script>
<script>
(function () {
    var b = document.querySelector('.thr.cert');
    if (!b) return;
    var c = b.querySelector('[name=thr_cert_c]'),
        w = b.querySelector('[name=thr_cert_w]'),
        bar = b.querySelectorAll('.thr-bar i'),
        tx = b.querySelector('.thr-t'),
        M = 365,
        en = LANG === 'en',
        d = en ? ' d' : ' d';
    function draw() {
        var x = +c.value,
            y = +w.value;
        bar[0].style.width = (x / M) * 100 + '%';
        bar[1].style.width = ((y - x) / M) * 100 + '%';
        bar[2].style.width = ((M - y) / M) * 100 + '%';
        tx.textContent =
            (en ? 'Critical <' : 'Kritisk <') +
            x +
            d +
            '  ·  ' +
            (en ? 'Warning ' : 'Varning ') +
            x +
            '–' +
            (y - 1) +
            d +
            '  ·  ' +
            (en ? 'Normal ≥' : 'Normal ≥') +
            y +
            d;
    }
    c.oninput = function () {
        if (+w.value <= +c.value) w.value = Math.min(364, +c.value + 1);
        if (+c.value >= +w.value) c.value = +w.value - 1;
        draw();
    };
    w.oninput = function () {
        if (+c.value >= +w.value) c.value = +w.value - 1;
        draw();
    };
    draw();
})();
</script>
</div>
<div class="card" style="margin-top:12px">
<h4 style="margin-top:0"><?= t('Normal vy','Normal view') ?></h4>
<div class="chk-g"><?php foreach(['cpu'=>'CPU','mem'=>t('Minne','Memory'),'disk'=>t('Disk','Disk')] as $hk=>$hn): ?><label class="chk"><input type="checkbox" name="hover_<?= $hk ?>" value="1"<?= setting('hover_'.$hk,'1')==='0'?'':' checked' ?>> <?= $hn ?></label><?php endforeach; ?><?= ib('Visa en graf över senaste 24 timmarna när man håller musen över mätaren på ett kort.','Show a graph of the last 24 hours when the mouse is over the gauge on a card.') ?></div>
<br>
<label class="chk"><input type="checkbox" name="hover_dk" value="1"<?= setting('hover_dk','1')==='0'?'':' checked' ?>> <?= t('Docker: visa containrar vid hover över ”N / M körs”','Docker: show containers when hovering “N / M running”') ?><?= ib('Visar en lista med containrar som körs (och de som inte gör det) när man håller musen över raden Containrar på ett kort.','Shows a list of the containers that are running (and those that are not) when the mouse is over the Containers row on a card.') ?></label><br>
</div>
<div class="card" style="margin-top:12px">
<h4 style="margin-top:0"><?= t('Kompakt vy','Compact view') ?></h4>
<label class="chk"><input type="checkbox" name="hover_card" value="1"<?= setting('hover_card','1')==='0'?'':' checked' ?>> <?= t('Visa hela kortet vid hover','Show the full card on hover') ?><?= ib('Visar kortet som en ruta när man håller musen över en enhet.','Shows the card as a popup on mouseover') ?></label><br>
<label class="chk"><input type="checkbox" name="cmp_hide_os" value="1"<?= setting('cmp_hide_os','0')==='1'?' checked':'' ?>> <?= t('Dölj OS-ikon','Hide OS icon') ?></label><br>
<label class="chk"><input type="checkbox" name="cmp_usage" value="1"<?= setting('cmp_usage','0')==='1'?' checked':'' ?>> <?= t('Visa användning i stället för statustexten','Show usage instead of the status text') ?><?= ib('Visar CPU, minne och fullaste disk på servrar, hostar och lagring, total trafik in och ut på switchar, accesspunkter och brandväggar, samt CPU-temperatur och effekt på BMC. Accesspunkter visar också antal klienter och switchar antal portar med länk. Enheter utan data visar statustexten.','Usage shows CPU, memory and the fullest disk on servers, hosts and storage, total traffic in and out on switches, access points and firewalls, and CPU temperature and power on BMC. Access points also show the number of clients and switches the number of ports with link. Devices without data show the status text.') ?></label><br>
<label class="chk"><input type="checkbox" name="cmp_border" value="1"<?= setting('cmp_border','1')==='0'?'':' checked' ?>> <?= t('Visa färgad kantlinje till vänster på korten','Show the coloured left border on cards') ?><?= ib('Utan kantlinje visas status bara med kortets bakgrundsfärg.','Without the border, status is shown by the card background colour only.') ?></label><br>
<label class="chk"><input type="checkbox" name="cmp_hide_vm" value="1"<?= setting('cmp_hide_vm','0')==='1'?' checked':'' ?>> <?= t('Dölj VM-ikon','Hide VM icon') ?><?= ib('Döljer OS-ikonen respektive ikonen för virtuell maskin på korten. Det normala kortet och kortet som visas vid hover påverkas inte.','Hides the OS icon and the virtual machine icon on the cards. The normal card and the card shown on hover are not affected.') ?></label><br>
</div>
<button class="btn"><?= t('Spara','Save') ?></button></form>
<?php elseif($v==='security'): ?>
<form method="post" class="sg"><?= csrf_field() ?><input type="hidden" name="a" value="save_security">
<h3><?= t('Säkerhet','Security') ?></h3>
<div class="card gs">
<h4><?= t('Användarinställningar','User settings') ?></h4>
<?= f(t('Sessionslängd (timmar, 0 = tills webbläsaren stängs)','Session length (hours, 0 = until the browser is closed)'),'session_hours','0','number','min="0"',ib('Efter så här många timmar från inloggningen loggas användaren ut automatiskt, t.ex. 48. 0 betyder att sessionen gäller tills webbläsaren stängs.','After this many hours from sign-in the user is signed out automatically, e.g. 48. 0 means the session lasts until the browser is closed.')) ?>
<?= f(t('Kom ihåg enhet vid TOTP (dagar, 0 = av)','Remember device for TOTP (days, 0 = off)'),'totp_remember_days','30','number','min="0"',ib('Användaren kan bocka i Kom ihåg mig när TOTP-koden anges, och slipper då ange koden på den enheten så här många dagar. 0 stänger av funktionen.','The user can tick Remember me when entering the TOTP code and then does not need to enter it on that device for this many days. 0 turns the feature off.')) ?>
<label class="chk"><input type="checkbox" name="enforce_2fa" value="1"<?= setting('enforce_2fa','0')==='1'?' checked':'' ?>> <?= t('Kräv tvåstegsverifiering (TOTP eller passkey)','Enforce two-step verification (TOTP or passkey)') ?><?= ib('Alla konton måste ha TOTP eller en passkey. Användare utan någon av dem tvingas ställa in en när de loggar in nästa gång. Själva lösenordet räcker inte längre.','All accounts must have TOTP or a passkey. Users with neither are forced to set one up the next time they sign in. A password alone is no longer enough.') ?></label>
<?php
$pwOff=setting('pw_login_off','0')==='1';
$pwErr=$pwOff?'':pw_off_check((int)$_SESSION['u']['id']);
$nopk=[];
try{
    $nopk=db()->query("SELECT username FROM users WHERE IFNULL(disabled,0)=0 AND NOT EXISTS(SELECT 1 FROM user_passkeys p WHERE p.user_id=users.id) ORDER BY username")->fetchAll(PDO::FETCH_COLUMN);
}catch(Throwable $e){}
$nAll=(int)db()->query('SELECT COUNT(*) FROM users WHERE IFNULL(disabled,0)=0')->fetchColumn();
$pwMsg=t('Du håller på att STÄNGA AV inloggning med användarnamn och lösenord.\n\nEfter att du sparat kan bara passkey'.(oidc_on()?' eller SSO':'').' användas för att logga in. Funktionen "Glömt lösenord" stängs också av.\n\nAnvändare utan passkey kan inte logga in förrän de har lagt till en (annars får de ingen åtkomst alls). Just nu saknar '.count($nopk).' av '.$nAll.' användare passkey'.($nopk?': '.implode(', ',array_slice($nopk,0,12)).(count($nopk)>12?' …':''):'').'.\n\nNödöppning om något går fel: lägg define(\'VMMON_FORCE_PASSWORD_LOGIN\', true); i config.local.php, då fungerar lösenordsinloggning igen.\n\nVill du fortsätta?','You are about to DISABLE username and password login.\n\nAfter saving, only a passkey'.(oidc_on()?' or SSO':'').' can be used to sign in. The "Forgot password" function is also disabled.\n\nUsers without a passkey cannot sign in until they add one (otherwise they get no access at all). Right now '.count($nopk).' of '.$nAll.' users have no passkey'.($nopk?': '.implode(', ',array_slice($nopk,0,12)).(count($nopk)>12?' …':''):'').'.\n\nEmergency override if something goes wrong: add define(\'VMMON_FORCE_PASSWORD_LOGIN\', true); to config.local.php and password login works again.\n\nDo you want to continue?');
?>
<label class="chk"><input type="checkbox" name="pw_login_off" value="1" id="pwoff" data-was="<?= $pwOff?1:0 ?>" data-msg="<?= h($pwMsg) ?>"<?= $pwOff?' checked':'' ?><?= (!$pwOff&&$pwErr!=='')?' disabled':'' ?>> <?= t('Stäng av inloggning med användarnamn/lösenord (bara passkey eller SSO)','Disable username/password login (passkey or SSO only)') ?><?= ib('Alla måste då logga in med passkey (eller SSO om det är aktiverat). Kan bara slås på av en administratör som själv har en passkey, och bara om minst en administratör med passkey varit aktiv senaste dygnet. Nödöppning: define(\'VMMON_FORCE_PASSWORD_LOGIN\', true); i config.local.php.','Everyone must then sign in with a passkey (or SSO if enabled). Can only be turned on by an administrator who has a passkey, and only if at least one administrator with a passkey was active in the last 24 hours. Emergency override: define(\'VMMON_FORCE_PASSWORD_LOGIN\', true); in config.local.php.') ?></label><input type="hidden" name="pw_off_confirm" id="pwoffc" value="">
<?php
if(!$pwOff&&$pwErr!=='') echo '<p class="mut badt" style="margin:0 0 8px">'.h($pwErr).'</p>';
if($pwOff&&defined('VMMON_FORCE_PASSWORD_LOGIN')&&VMMON_FORCE_PASSWORD_LOGIN) echo '<p class="mut warnt" style="margin:0 0 8px">'.t('Nödöppning aktiv: lösenordsinloggning tillåts trots inställningen (VMMON_FORCE_PASSWORD_LOGIN i config.local.php).','Emergency override active: password login is allowed despite this setting (VMMON_FORCE_PASSWORD_LOGIN in config.local.php).').'</p>';
?>
<script>
(function () {
    var c = document.getElementById('pwoff');
    if (!c) return;
    var f = c.form;
    f.addEventListener('submit', function (e) {
        if (c.checked && c.dataset.was === '0' && !c.disabled) {
            if (!window.confirm(c.dataset.msg)) {
                e.preventDefault();
                return;
            }
            document.getElementById('pwoffc').value = '1';
        }
    });
})();
</script>
<h4><?= t('Kontolåsning','Account lockout') ?></h4>
<div class="gsi gsn"><?= f(t('Max misslyckade försök','Max failed attempts'),'lock_attempts','5','number','',ib('Antal misslyckade inloggningar som tillåts inom tidsfönstret innan kontot låses.','Number of failed logins allowed within the time window before the account is locked.')) ?><?= f(t('Inom (minuter)','Within (minutes)'),'lock_window','5','number','',ib('Tidsfönstret som misslyckade försök räknas inom.','The time window in which failed attempts are counted.')) ?><?= f(t('Låstid (minuter)','Lock time (minutes)'),'lock_minutes','15','number','',ib('Hur länge kontot är låst. En administratör kan låsa upp det tidigare på Användare-sidan.','How long the account stays locked. An administrator can unlock it earlier on the Users page.')) ?></div>
<h4><?= t('Single sign-on (OAuth / OpenID Connect)','Single sign-on (OAuth / OpenID Connect)') ?></h4>
<label class="chk"><input type="checkbox" name="oidc_on" value="1"<?= setting('oidc_on','0')==='1'?' checked':'' ?>> <?= t('Aktivera SSO-inloggning','Enable SSO sign-in') ?><?= ib('Visar en inloggningsknapp för din OIDC-leverantör (Pocket ID, Authentik, Keycloak, Authelia, Zitadel, Google m.fl.). Användare kopplas via verifierad e-postadress första gången och sedan via leverantörens unika ID. Inloggning via SSO kräver ingen TOTP/passkey i VM Monitor – leverantören ansvarar för den verifieringen.','Shows a sign-in button for your OIDC provider (Pocket ID, Authentik, Keycloak, Authelia, Zitadel, Google, etc.). Users are linked by verified email address the first time and then by the provider\'s unique ID. SSO sign-in needs no TOTP/passkey in VM Monitor – the provider is responsible for that verification.') ?></label>
<?= f(t('Knappens namn','Button name'),'oidc_name','OAuth Login','text','size="24"') ?>
<?= f(t('Issuer-URL','Issuer URL'),'oidc_issuer','','text','placeholder="https://id.example.com" size="40"',ib('Adressen till providern (utan /.well-known/…). Vi hämtar discovery-dokumentet därifrån.','The provider\'s base address (without /.well-known/…). The discovery document is fetched from there.')) ?>
<?= f(t('Client ID','Client ID'),'oidc_client_id','','text','size="40" autocomplete="off"') ?>
<label class="f"><span><?= t('Client secret','Client secret') ?><?= ib('Lämna tomt för att behålla den sparade hemligheten.','Leave empty to keep the saved secret.') ?></span><input name="oidc_secret" type="password" autocomplete="new-password" size="40" placeholder="<?= secret('oidc_secret')!==''?'••••••••':'' ?>"></label>
<?= f(t('Scopes','Scopes'),'oidc_scopes','openid profile email','text','size="30"') ?>
<label class="chk"><input type="checkbox" name="oidc_create" value="1"<?= setting('oidc_create','0')==='1'?' checked':'' ?>> <?= t('Skapa konton automatiskt vid första SSO-inloggning (som vanlig användare)','Create accounts automatically on first SSO sign-in (as a regular user)') ?><?= ib('Av: bara användare som redan finns (matchas på verifierad e-post) kan logga in. På: alla som leverantören släpper in får ett konto med rollen användare.','Off: only existing users (matched on verified email) can sign in. On: everyone the provider lets in gets an account with the user role.') ?></label>
<?= f(t('Rollmappning: claim (valfritt)','Role mapping: claim (optional)'),'oidc_role_claim','','text','placeholder="groups" size="24"',ib('Namnet på claimen i id_token/userinfo som innehåller grupper eller roller, t.ex. groups (Pocket ID, Authentik, Keycloak, Entra-grupper) eller roles (Entra App roles). Lämna tomt för att inte använda rollmappning.','Name of the claim in the id_token/userinfo that holds groups or roles, e.g. groups (Pocket ID, Authentik, Keycloak, Entra groups) or roles (Entra App roles). Leave empty to disable role mapping.')) ?>
<?= f(t('Rollmappning: värde som ger administratör','Role mapping: value that grants administrator'),'oidc_role_admin','','text','placeholder="vmmon-admins" size="40"',ib('Har claimen detta värde (t.ex. gruppnamnet, eller objekt-ID för en Entra-grupp) blir användaren administratör vid inloggning. Alla andra blir vanliga användare.','If the claim contains this value (e.g. the group name, or the object ID of an Entra group) the user becomes administrator at sign-in. Everyone else is a regular user.')) ?>
<label class="chk"><input type="checkbox" name="oidc_role_demote" value="1"<?= setting('oidc_role_demote','0')==='1'?' checked':'' ?>> <?= t('Ta bort administratörsrollen om värdet saknas','Remove administrator role when the value is missing') ?><?= ib('Av: mappningen kan bara ge admin, aldrig ta bort den. På: en användare som förlorat gruppen blir vanlig användare vid nästa SSO-inloggning (den sista administratören nedgraderas aldrig).','Off: the mapping can only grant admin, never remove it. On: a user who lost the group becomes a regular user at the next SSO sign-in (the last administrator is never demoted).') ?></label>
<p class="mut" style="margin:4px 0 8px"><?= t('Redirect-URI att ange hos leverantören:','Redirect URI to enter at the provider:') ?> <code><?= h(base_url().'oauth.php') ?></code></p>
</div>
<button class="btn"><?= t('Spara','Save') ?></button></form>
<?php
elseif($v==='icons'): $ix=icon_lib_index(true);
$up=icon_uploaded();
?>
<h3><?= t('Ikoner för tjänstekontroller','Icons for service checks') ?></h3>
<div class="card"><p><?= t('Detta ersätter standardikonerna med MDI-/SI-ikoner.','This replaces the standard icons with MDI/SI icons.') ?></p>
<p class="mut"><?= t('Standardikoner: ','Built-in icons: ') ?><b><?= count(icon_list_std()) ?></b> · Material Design Icons: <b><?= count($ix['mdi']??[]) ?></b> · Simple Icons: <b><?= count($ix['si']??[]) ?></b> · <?= t('egna','custom') ?>: <b><?= count($up) ?></b></p>
<?php if(is_admin()): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="icons_fetch"><button class="btn"><?= $ix?t('Uppdatera ikonbiblioteken','Update icon libraries'):t('Hämta ikonbiblioteken (MDI + Simple Icons)','Download icon libraries (MDI + Simple Icons)') ?></button></form>
<p class="mut" style="margin-top:8px"><?= t('Material Design Icons: Apache-2.0. Simple Icons: CC0 (varumärkena tillhör respektive ägare).','Material Design Icons: Apache-2.0. Simple Icons: CC0 (trademarks belong to their owners).') ?></p><?php endif; ?></div>
<h3><?= t('Egna ikoner (SVG)','Custom icons (SVG)') ?></h3>
<div class="card"><?php if(is_admin()): ?><form method="post" enctype="multipart/form-data" class="inline"><?= csrf_field() ?><input type="hidden" name="a" value="icon_upload"><input type="file" name="svg" accept=".svg,image/svg+xml" required><input name="name" placeholder="<?= t('Namn (valfritt)','Name (optional)') ?>"><button class="btn"><?= t('Ladda upp','Upload') ?></button></form>
<p class="mut"><?= t('En enfärgad SVG fungerar bäst (max 150 kB, helst med viewBox). Färgen ersätts av statusfärgen, så flerfärgade SVG blir en siluett.','A single-colour SVG works best (max 150 kB, preferably with a viewBox). The colour is replaced by the status colour, so multi-colour SVGs become a silhouette.') ?></p><?php endif; ?>
<div class="icu"><?php foreach($up as $r): ?><div><i class="ico" style="-webkit-mask-image:url(icon.php?id=<?= (int)$r['id'] ?>);mask-image:url(icon.php?id=<?= (int)$r['id'] ?>)"></i><span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis"><?= h($r['name']) ?></span><?php if(is_admin()): ?><form method="post" style="margin:0"><?= csrf_field() ?><input type="hidden" name="a" value="icon_del"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn sm danger">✕</button></form><?php endif; ?></div><?php
endforeach;
if(!$up) echo '<span class="mut">'.t('Inga egna ikoner ännu.','No custom icons yet.').'</span>';
?></div></div>
<?php elseif($v==='snmp'): ?>
<h3>SNMP</h3>
<div class="card gs">
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_snmp_v2">
<h4>SNMP v2c</h4>
<div class="inline" style="margin:8px 0 12px"><?= f('Default community','snmp_community','public') ?><span class="mut" style="align-self:end"><?= t('Används när ingen community anges på en server eller check (lagras som "default").','Used when no community is entered on a server or check (stored as "default").') ?></span></div>
<button class="btn"><?= t('Spara','Save') ?></button></form>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_snmp_v3">
<h4>SNMP v3 <span class="mut">(<?= t('standardinställningar','defaults') ?>)</span></h4>
<div class="inline" style="margin:8px 0 12px"><?= f(t('Användarnamn','Username'),'snmp3_user','') ?>
<label class="f"><?= t('Säkerhetsnivå','Security level') ?><?= opts('snmp3_level',['noAuthNoPriv','authNoPriv','authPriv'],setting('snmp3_level','authPriv')) ?></label>
<label class="f"><?= t('Auth-protokoll','Auth protocol') ?><?= opts('snmp3_auth_proto',['MD5','SHA','SHA224','SHA256','SHA384','SHA512'],setting('snmp3_auth_proto','SHA')) ?></label>
<?= sf(t('Auth-lösenord','Auth password'),'snmp3_auth_pass') ?>
<label class="f"><?= t('Privacy-protokoll','Privacy protocol') ?><?= opts('snmp3_priv_proto',['DES','AES','AES192','AES256'],setting('snmp3_priv_proto','AES')) ?></label>
<?= sf(t('Privacy-lösenord','Privacy password'),'snmp3_priv_pass') ?></div>
<button class="btn"><?= t('Spara','Save') ?></button></form>
<div id="oidsec" style="width:100%">
<h4><?= t('Egna OID:er','Custom OIDs') ?> <span class="mut ast" style="font-weight:400"></span></h4>
<?php
$SRVL=db()->query("SELECT id,name,CASE WHEN nw_type IS NOT NULL THEN 3 WHEN hv_type IS NOT NULL THEN 2 ELSE 1 END AS g FROM servers WHERE is_services=0 AND (nw_type IS NOT NULL OR hv_type IS NOT NULL OR id IN (SELECT server_id FROM server_checks WHERE source='snmp')) ORDER BY g,name")->fetchAll();
function oid_sel($idx,$sel,$L){
    $o='<details class="msel"><summary class="msum"><span class="mst">'.t('Välj enhet(er)','Choose device(s)').($sel?' ('.count($sel).')':'').'</span></summary><div class="pick">';
    $GN=[1=>t('Servrar','Servers'),2=>t('Virtualisering','Virtualization'),3=>t('Nätverk','Network')];
    $lg=0;
    foreach($L as $s){
        if($s['g']!=$lg){
            $lg=$s['g'];
            $o.='<p class="pl hd">'.$GN[$lg].'</p>';
        }
        $o.='<label class="pl"><input type="checkbox" name="oid_srv['.$idx.'][]" value="'.(int)$s['id'].'"'.(in_array((int)$s['id'],$sel,true)?' checked':'').'> '.h($s['name']).'</label>';
    }
    if(!$L) $o.='<p class="mut">'.t('Inga enheter med SNMP.','No devices with SNMP.').'</p>';
    return $o.'</div></details>';
}
?>
<div class="orow" id="oent"><input class="en" placeholder="<?= t('Namn (valfritt)','Name (optional)') ?>"><input class="eo" placeholder="1.3.6.1.2.1.1.5.0" size="42"><?= oid_sel('E',[],$SRVL) ?><button type="button" class="btn sm" id="oadd"><?= t('Lägg till OID','Add OID') ?></button></div>
<div id="oids"><?php
$oids=json_decode(setting('snmp_oids','[]'),true)?:[];
foreach($oids as $ix=>$o):
?><div class="orow" data-i="<?= $ix ?>"><input name="oid_name[<?= $ix ?>]" value="<?= h($o['name']??'') ?>" placeholder="<?= t('Namn (valfritt)','Name (optional)') ?>"><input name="oid_val[<?= $ix ?>]" value="<?= h($o['oid']??'') ?>" placeholder="1.3.6.1.2.1.1.5.0" size="42"><?= oid_sel($ix,array_map('intval',$o['servers']??[]),$SRVL) ?><button type="button" class="btn sm danger rm">✕</button></div><?php endforeach; ?></div></div>
<script>
(function () {
    var sec = document.getElementById('oidsec'),
        box = document.getElementById('oids'),
        en = LANG === 'en',
        nx = box.children.length + 100,
        TPL = <?= json_encode(oid_sel('__I__',[],$SRVL)) ?>,
        T = document.querySelector('input[name=t]').value,
        st = sec.querySelector('.ast'),
        tm = null,
        busy = false,
        again = false;
    function lab(d) {
        var n = d.querySelectorAll('input[type=checkbox]:checked').length;
        d.querySelector('.mst').textContent = (en ? 'Choose device(s)' : 'Välj enhet(er)') + (n ? ' (' + n + ')' : '');
    }
    function save() {
        if (busy) {
            again = true;
            return;
        }
        busy = true;
        var b = new URLSearchParams();
        b.set('t', T);
        b.set('a', 'save_oids');
        b.set('ajax', '1');
        [].forEach.call(box.querySelectorAll('input'), function (i) {
            if (i.name && (i.type !== 'checkbox' || i.checked)) b.append(i.name, i.value);
        });
        st.textContent = en ? 'Saving…' : 'Sparar…';
        return fetch('settings.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: b.toString()
        })
            .then(function (r) {
                return r.json();
            })
            .then(function (d) {
                st.textContent = d.ok ? (en ? 'Saved ✓' : 'Sparat ✓') : en ? 'Not saved' : 'Inte sparat';
            })
            .catch(function () {
                st.textContent = en ? 'Not saved' : 'Inte sparat';
            })
            .then(function () {
                busy = false;
                if (again) {
                    again = false;
                    save();
                }
            });
    }
    function later() {
        clearTimeout(tm);
        tm = setTimeout(save, 350);
    }
    function row(nm, ov, ids) {
        var i = nx++,
            d = document.createElement('div');
        d.className = 'orow';
        d.innerHTML =
            '<input name="oid_name[' +
            i +
            ']" data-bwignore="true" autocomplete="off"><input name="oid_val[' +
            i +
            ']" size="42" data-bwignore="true" autocomplete="off">' +
            TPL.split('__I__').join(i) +
            '<button type="button" class="btn sm danger rm">✕</button>';
        d.querySelector('[name^=oid_name]').value = nm;
        d.querySelector('[name^=oid_val]').value = ov;
        [].forEach.call(d.querySelectorAll('input[type=checkbox]'), function (c) {
            c.checked = ids.indexOf(c.value) >= 0;
        });
        box.appendChild(d);
        lab(d.querySelector('.msel'));
    }
    var ent = document.getElementById('oent');
    box.addEventListener('change', function (e) {
        var m = e.target.closest('.msel');
        if (m) lab(m);
        later();
    });
    ent.addEventListener('change', function (e) {
        var m = e.target.closest('.msel');
        if (m) lab(m);
    });
    [].forEach.call(sec.querySelectorAll('.msel'), lab);
    document.addEventListener('click', function (e) {
        [].forEach.call(sec.querySelectorAll('.msel[open]'), function (m) {
            if (!m.contains(e.target)) m.removeAttribute('open');
        });
    });
    document.getElementById('oadd').onclick = function () {
        var o = ent.querySelector('.eo'),
            n = ent.querySelector('.en');
        if (!o.value.trim()) {
            o.focus();
            return;
        }
        var ids = [].map.call(ent.querySelectorAll('input[type=checkbox]:checked'), function (c) {
            return c.value;
        });
        row(n.value, o.value.trim(), ids);
        n.value = '';
        o.value = '';
        [].forEach.call(ent.querySelectorAll('input[type=checkbox]'), function (c) {
            c.checked = false;
        });
        lab(ent.querySelector('.msel'));
        clearTimeout(tm);
        save();
    };
    box.addEventListener('click', function (e) {
        if (e.target.classList.contains('rm')) {
            e.target.parentNode.remove();
            clearTimeout(tm);
            save();
        }
    });
})();
</script>
<div id="discsec" style="width:100%">
<h4><?= t('Autodiscover','Autodiscover') ?> <span class="mut ast" style="font-weight:400"></span></h4>
<div class="orow" id="dent"><input class="en" placeholder="10.10.10.0/24" size="20" data-bwignore="true" autocomplete="off"><input class="ec" type="password" placeholder="<?= h(t('Community (standard)','Community (default)')) ?>" size="20" autocomplete="new-password" data-bwignore="true"><button type="button" class="btn sm" id="dadd"><?= t('Lägg till nät','Add network') ?></button></div>
<div id="drows"><?php
$dr=disc_rows();
foreach($dr as $ix=>$d):
?><div class="orow drow"><input type="hidden" name="disc_id[<?= $ix ?>]" value="<?= h($d['id']) ?>"><input name="disc_net[<?= $ix ?>]" value="<?= h($d['net']) ?>" placeholder="10.10.10.0/24" size="20"><input name="disc_comm[<?= $ix ?>]" type="password" value="<?= !empty($d['comm'])?'********':'' ?>" placeholder="<?= h(t('Community (standard)','Community (default)')) ?>" size="20" autocomplete="new-password" onfocus="this.select()"><button type="button" class="btn sm dscan"><?= t('Skanna','Scan') ?></button><button type="button" class="btn sm danger drm">✕</button></div><?php endforeach; ?></div>
<label class="chk"><input type="checkbox" id="dping" checked> <?= t('Pinga först och skanna bara de som svarar (kryssa ur om enheterna blockerar ping)','Ping first and scan only the ones that reply (untick if the devices block ping)') ?></label>
<div id="dres" style="margin-top:12px"></div>
<script>
(function () {
    var sec = document.getElementById('discsec'),
        st = sec.querySelector('.ast'),
        tm = null,
        busy2 = false,
        cancel = false,
        again = false,
        box = document.getElementById('drows'),
        res = document.getElementById('dres'),
        en = LANG === 'en',
        T = document.querySelector('input[name=t]').value,
        nx = box.children.length + 100,
        KINDS = <?= json_encode(disc_kinds(),JSON_UNESCAPED_UNICODE) ?>,
        busy = false;
    function esc(s) {
        return String(s).replace(/[&<>"]/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
        });
    }
    function post(o) {
        var b = new URLSearchParams();
        for (var k in o) {
            if (Array.isArray(o[k]))
                o[k].forEach(function (v) {
                    b.append(k + '[]', v);
                });
            else b.set(k, o[k]);
        }
        b.set('t', T);
        return fetch('api/discover.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: b.toString()
        }).then(function (r) {
            return r.json();
        });
    }
    function rowHtml(i) {
        return (
            '<input type="hidden" name="disc_id[' +
            i +
            ']" value=""><input name="disc_net[' +
            i +
            ']" placeholder="10.10.10.0/24" size="20"><input name="disc_comm[' +
            i +
            ']" type="password" size="20" autocomplete="new-password" placeholder="' +
            (en ? 'Community (default)' : 'Community (standard)') +
            '"><button type="button" class="btn sm dscan">' +
            (en ? 'Scan' : 'Skanna') +
            '</button><button type="button" class="btn sm danger drm">✕</button>'
        );
    }
    function dsave() {
        if (busy2) {
            again = true;
            return;
        }
        busy2 = true;
        var b = new URLSearchParams();
        b.set('t', T);
        b.set('a', 'save_disc');
        b.set('ajax', '1');
        [].forEach.call(box.querySelectorAll('input'), function (i) {
            if (i.name) b.append(i.name, i.value);
        });
        st.textContent = en ? 'Saving…' : 'Sparar…';
        return fetch('settings.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: b.toString()
        })
            .then(function (r) {
                return r.json();
            })
            .then(function (d) {
                if (d.ok) {
                    st.textContent = d.bad
                        ? en
                            ? 'Saved – a network has an invalid format'
                            : 'Sparat – ett nät har fel format'
                        : en
                          ? 'Saved ✓'
                          : 'Sparat ✓';
                    var m = d.map || {};
                    [].forEach.call(box.querySelectorAll('.drow'), function (r) {
                        var n = r.querySelector('[name^=disc_net]'),
                            ix = n.name.replace(/\D/g, ''),
                            id = m[ix];
                        if (id) {
                            r.querySelector('[name^=disc_id]').value = id;
                            var c = r.querySelector('[name^=disc_comm]');
                            if (c.value && c.value !== '********') c.value = '********';
                        }
                    });
                } else st.textContent = en ? 'Not saved' : 'Inte sparat';
            })
            .catch(function () {
                st.textContent = en ? 'Not saved' : 'Inte sparat';
            })
            .then(function () {
                busy2 = false;
                if (again) {
                    again = false;
                    dsave();
                }
            });
    }
    box.addEventListener('change', function () {
        clearTimeout(tm);
        tm = setTimeout(dsave, 350);
    });
    document.getElementById('dadd').onclick = function () {
        var e = document.getElementById('dent'),
            n = e.querySelector('.en'),
            c = e.querySelector('.ec');
        if (!n.value.trim()) {
            n.focus();
            return;
        }
        var d = document.createElement('div');
        d.className = 'orow drow';
        d.innerHTML = rowHtml(nx++);
        d.querySelector('[name^=disc_net]').value = n.value.trim();
        d.querySelector('[name^=disc_comm]').value = c.value;
        box.appendChild(d);
        n.value = '';
        c.value = '';
        clearTimeout(tm);
        dsave();
    };
    box.addEventListener('click', function (e) {
        var r = e.target.closest('.drow');
        if (!r) return;
        if (e.target.classList.contains('drm')) {
            r.remove();
            clearTimeout(tm);
            dsave();
        }
        if (e.target.classList.contains('dscan')) scan(r);
    });
    function scan(r) {
        if (busy) return;
        var net = r.querySelector('[name^=disc_net]').value.trim(),
            comm = r.querySelector('[name^=disc_comm]').value,
            id = r.querySelector('[name^=disc_id]').value;
        if (!net) {
            res.innerHTML =
                '<p class="mut">' +
                (en ? 'Enter a network first, for example 10.10.10.0/24.' : 'Ange ett nät först, till exempel 10.10.10.0/24.') +
                '</p>';
            return;
        }
        busy = true;
        cancel = false;
        res.innerHTML =
            '<p class="mut"><span id="dprog">' +
            (en ? 'Preparing…' : 'Förbereder…') +
            '</span> <button type="button" class="btn sm" id="dcancel">' +
            (en ? 'Cancel' : 'Avbryt') +
            '</button></p>';
        document.getElementById('dcancel').onclick = function () {
            cancel = true;
            this.disabled = true;
        };
        post({ a: 'expand', net: net }).then(function (d) {
            if (cancel) {
                busy = false;
                res.innerHTML = '';
                return;
            }
            if (!d.ok) {
                res.innerHTML = '<p class="badt">' + esc(d.error) + '</p>';
                busy = false;
                return;
            }
            var ips = d.ips,
                chunks = [],
                found = [],
                done = 0,
                fail = null,
                alive = 0,
                pg = document.getElementById('dping').checked ? 1 : 0;
            for (var i = 0; i < ips.length; i += 16) chunks.push(ips.slice(i, i + 16));
            var q = chunks.slice(),
                pr = document.getElementById('dprog');
            function upd() {
                pr.textContent =
                    (en ? 'Scanning ' : 'Skannar ') +
                    d.net +
                    ' … ' +
                    Math.min(done, ips.length) +
                    '/' +
                    ips.length +
                    (pg
                        ? ' (' +
                          alive +
                          (en ? ' replied to ping, ' : ' svarade på ping, ') +
                          found.length +
                          (en ? ' answered SNMP)' : ' svarade på SNMP)')
                        : ' (' + found.length + (en ? ' found)' : ' hittade)'));
            }
            upd();
            function worker() {
                var c = q.shift();
                if (!c || fail || cancel) return Promise.resolve();
                return post({ a: 'scan', ips: c, comm: comm, id: id, ping: pg })
                    .then(function (x) {
                        if (!x.ok) fail = x.error;
                        else {
                            found = found.concat(x.found);
                            alive += x.alive;
                        }
                        done += c.length;
                        upd();
                        return worker();
                    })
                    .catch(function () {
                        fail = en ? 'Request failed' : 'Anropet misslyckades';
                    });
            }
            Promise.all([worker(), worker()]).then(function () {
                busy = false;
                if (cancel) {
                    res.innerHTML = '<p class="mut">' + (en ? 'Scan cancelled.' : 'Skanningen avbröts.') + '</p>';
                    return;
                }
                if (fail) {
                    res.innerHTML = '<p class="badt">' + esc(fail) + '</p>';
                    return;
                }
                show(found, d.net, comm, id);
            });
        });
    }
    function show(f, net, comm, id) {
        f.sort(function (a, b) {
            return (
                a.ip.split('.').reduce(function (s, x) {
                    return s * 256 + +x;
                }, 0) -
                b.ip.split('.').reduce(function (s, x) {
                    return s * 256 + +x;
                }, 0)
            );
        });
        if (!f.length) {
            res.innerHTML =
                '<p class="mut">' + (en ? 'No devices answered SNMP in ' : 'Inga enheter svarade på SNMP i ') + esc(net) + '.</p>';
            return;
        }
        var h =
            '<p><b>' +
            f.length +
            '</b> ' +
            (en ? 'devices answered in ' : 'enheter svarade i ') +
            esc(net) +
            '.</p><table class="card"><tr><th></th><th>IP</th><th>' +
            (en ? 'Name' : 'Namn') +
            '</th><th>' +
            (en ? 'Description' : 'Beskrivning') +
            '</th><th>' +
            (en ? 'Add as' : 'Lägg till som') +
            '</th></tr>';
        f.forEach(function (x, i) {
            var o = '';
            for (var k in KINDS)
                o += '<option value="' + k + '"' + (k === x.guess.kind ? ' selected' : '') + '>' + esc(KINDS[k]) + '</option>';
            h +=
                '<tr data-i="' +
                i +
                '"' +
                (x.exists ? ' class="dim"' : '') +
                '><td><input type="checkbox" class="dsel"' +
                (x.exists ? ' disabled' : ' checked') +
                '></td><td>' +
                esc(x.ip) +
                '</td><td><input class="dnm" value="' +
                esc(x.name || x.ip) +
                '" size="22"' +
                (x.exists ? ' disabled' : '') +
                '></td><td class="det" title="' +
                esc(x.descr) +
                '">' +
                esc(x.descr.slice(0, 70)) +
                '</td><td>' +
                (x.exists
                    ? '<small>' + (en ? 'already added' : 'redan tillagd') + '</small>'
                    : '<select class="dkind">' + o + '</select>') +
                '</td></tr>';
        });
        h +=
            '</table><button type="button" class="btn" id="dgo">' +
            (en ? 'Add selected' : 'Lägg till valda') +
            '</button> <button type="button" class="btn" id="dclose">' +
            (en ? 'Cancel' : 'Avbryt') +
            '</button> <span id="dmsg" class="mut"></span>';
        res.innerHTML = h;
        document.getElementById('dclose').onclick = function () {
            res.innerHTML = '';
        };
        document.getElementById('dgo').onclick = function () {
            var items = [];
            res.querySelectorAll('tr[data-i]').forEach(function (tr) {
                var c = tr.querySelector('.dsel');
                if (!c || c.disabled || !c.checked) return;
                var x = f[+tr.getAttribute('data-i')];
                items.push({
                    ip: x.ip,
                    name: tr.querySelector('.dnm').value,
                    kind: tr.querySelector('.dkind').value,
                    descr: x.descr,
                    oid: x.oid
                });
            });
            if (!items.length) return;
            this.disabled = true;
            post({ a: 'add', items: JSON.stringify(items), comm: comm, id: id }).then(function (r) {
                document.getElementById('dgo').disabled = false;
                var m = document.getElementById('dmsg');
                if (!r.ok) {
                    m.textContent = r.error;
                    return;
                }
                m.className = r.errors.length ? 'badt' : 'okt';
                m.textContent = r.added + (en ? ' device(s) added. ' : ' enhet(er) tillagda. ') + r.errors.join('; ');
                items.forEach(function (it) {
                    res.querySelectorAll('tr[data-i]').forEach(function (tr) {
                        if (f[+tr.getAttribute('data-i')].ip === it.ip) {
                            tr.classList.add('dim');
                            tr.querySelectorAll('input,select').forEach(function (i) {
                                i.disabled = true;
                            });
                        }
                    });
                });
            });
        };
    }
})();
</script>
</div>
</div>
<?php
elseif($v==='zabbix'): $zon=setting('zbx_active_on','0')==='1';
$zport=(int)setting('zbx_active_port',10051);
$zbeat=time()-(int)setting('zbx_active_beat',0);
$ztok=secret('zbx_active_token');
$zsrv=[];
$zerr='';
try{
    foreach(db()->query('SELECT s.id,s.name,s.host,s.zbx_host,(SELECT MAX(a.ts) FROM zbx_active a WHERE a.server_id=s.id) lastts,(SELECT COUNT(*) FROM zbx_active a WHERE a.server_id=s.id AND a.ts IS NOT NULL) n,(SELECT COUNT(*) FROM zbx_active a WHERE a.server_id=s.id) nk FROM servers s WHERE s.zbx_active=1 ORDER BY s.name') as $r) $zsrv[]=$r;
}catch(Throwable $e){
    $zerr=t('Kör sql/3.17.sql (Uppdatera-fliken) först.','Run sql/3.17.sql (Update tab) first.');
}
$zhost=parse_url(base_url(),PHP_URL_HOST)?:'MONITOR-IP';
?>
<h3>Zabbix agent – active</h3>
<?php if($zerr): ?><p class="card badt"><?= h($zerr) ?></p><?php endif; ?>
<p data-live class="card <?= ($zon&&$zbeat<60)?'okt':($zon?'badt':'') ?>"><?php
if(!$zon) echo '○ '.t('Lyssnaren är avstängd.','The listener is switched off.');
elseif($zbeat<60) echo '● '.t('Lyssnaren körs (senast för '.$zbeat.' s sedan).','The listener is running (last seen '.$zbeat.' s ago).');
else echo '○ '.t('Lyssnaren svarar inte. Starta tjänsten: sudo systemctl enable --now vmmon-zabbix','The listener is not responding. Start the service: sudo systemctl enable --now vmmon-zabbix');
?></p>
<form method="post" class="card" style="display:flex;flex-wrap:wrap;gap:14px 18px;align-items:flex-end"><?= csrf_field() ?><input type="hidden" name="a" value="save_zbx">
<div style="flex:1 0 100%;display:flex;gap:8px;align-items:center"><label style="display:flex;gap:8px;align-items:center;margin:0"><input type="checkbox" name="zbx_active_on" value="1"<?= $zon?' checked':'' ?> style="width:auto;margin:0"> <?= t('Ta emot data från Zabbix-agenter i active-läge','Accept data from Zabbix agents in active mode') ?></label><?= ib('I active-läge ansluter agenten till VM Monitor (port '.$zport.') i stället för tvärtom. Då behöver ingen port öppnas mot agenten, vilket passar servrar bakom NAT eller brandvägg. Passive (port 10050) fungerar som förut, och du väljer läge per server under Servrar → redigera.','In active mode the agent connects to VM Monitor (port '.$zport.') instead of the other way round. No port has to be opened towards the agent, which suits servers behind NAT or a firewall. Passive (port 10050) works as before, and you choose the mode per server under Servers → edit.') ?></div>
<label class="f" style="width:110px"><?= t('Port','Port') ?><input name="zbx_active_port" type="number" min="1" max="65535" value="<?= $zport ?>"></label>
<label class="f" style="width:190px"><?= t('Skickas var (sekunder)','Sent every (seconds)') ?><input name="zbx_active_delay" type="number" min="10" max="3600" value="<?= (int)setting('zbx_active_delay',60) ?>"></label>
<label class="f" style="width:300px"><?= t('Token (HostMetadata), valfri','Token (HostMetadata), optional') ?><input id="ztok" name="zbx_active_token" value="<?= h($ztok) ?>" autocomplete="off" maxlength="64"></label>
<button type="button" class="btn sm" style="width:auto;flex:0 0 auto" onclick="var a=new Uint8Array(16);crypto.getRandomValues(a);document.getElementById('ztok').value=Array.from(a,function(x){return ('0'+x.toString(16)).slice(-2)}).join('');var c=document.getElementById('zsnip');if(c)c.textContent=c.textContent.replace(/HostMetadata=.*/,'HostMetadata='+document.getElementById('ztok').value)"><?= t('Skapa token','Generate token') ?></button>
<p class="mut" style="flex:1 0 100%;margin:0"><?= t('Token krävs bara om agenten ansluter från en annan adress än serverns egen (till exempel bakom NAT). Utan token godkänns bara serverns IP.','A token is only needed if the agent connects from an address other than the server’s own (for example behind NAT). Without a token only the server’s IP is accepted.') ?></p>
<button class="btn" style="flex:0 0 auto"><?= t('Spara','Save') ?></button></form>
<h3><?= t('Agentens konfiguration','Agent configuration') ?></h3>
<p class="mut"><?= t('Lägg till i zabbix_agentd.conf (eller zabbix_agent2.conf), ta bort eller kommentera ut Server= om agenten bara ska köra active, och starta om agenten. Hostname ska vara samma som "Agentens värdnamn" på servern (tomt där = serverns namn).','Add to zabbix_agentd.conf (or zabbix_agent2.conf), remove or comment out Server= if the agent should only run active, and restart the agent. Hostname must match "Agent hostname" on the server (empty there = the server name).') ?></p>
<pre class="card" id="zsnip" style="overflow:auto">ServerActive=<?= h($zhost) ?>:<?= $zport ?>

Hostname=<?= h($zsrv[0]['zbx_host']?:($zsrv[0]['name']??'SERVERNAMN')) ?>

HostMetadata=<?= h($ztok) ?></pre>
<h3><?= t('Servrar i active-läge','Servers in active mode') ?></h3>
<?php if(!$zsrv): ?><p class="mut"><?= t('Ingen server använder active-läge ännu.','No server uses active mode yet.') ?></p><?php else: ?>
<table class="card"><tr><th><?= t('Server','Server') ?></th><th>IP</th><th>Hostname</th><th><?= t('Senaste kontakt','Last contact') ?></th><th><?= t('Senaste värde','Last value') ?></th><th><?= t('Nycklar med data / begärda','Keys with data / requested') ?></th></tr>
<?php foreach($zsrv as $r): $ag=$r['lastts']?time()-(int)$r['lastts']:null; ?><tr><td><a href="server.php?id=<?= (int)$r['id'] ?>"><?= h($r['name']) ?></a></td><td><?= h($r['host']) ?></td><td><code><?= h($r['zbx_host']?:$r['name']) ?></code></td><?php
$sn=json_decode((string)setting('zbx_seen_'.(int)$r['id'],''),true)?:null;
$cg=$sn?time()-(int)$sn['ts']:null;
?><td class="<?= $cg!==null&&$cg<300?'okt':'badt' ?>"><?= $cg===null?t('ingen kontakt ännu','no contact yet'):t($cg.' s sedan',$cg.' s ago').' · '.h($sn['req'].($sn['info']?' ('.$sn['info'].')':'')) ?></td><td class="<?= $ag!==null&&$ag<300?'okt':'badt' ?>"><?= $ag===null?t('inget ännu','nothing yet'):t($ag.' s sedan',$ag.' s ago') ?></td><td><?= (int)$r['n'].' / '.(int)$r['nk'] ?></td></tr><?php endforeach; ?></table><?php endif; ?>
<?php
elseif($v==='traps'): require_once __DIR__.'/recv_lib.php';
$ron=time()-(int)setting('recv_beat',0)<40;
$ri=json_decode((string)setting('recv_info',''),true)?:[];
$tp=(int)setting('trap_port',162);
$sp=(int)setting('syslog_port',514);
$v3=json_decode(secret('trap_v3'),true)?:[];
$rh=parse_url(base_url(),PHP_URL_HOST)?:'MONITOR-IP';
$SVN=sev_names();
$cn=$ri['cnt']??[];
?>
<h3>SNMP traps + syslog</h3>
<?php if(!extension_loaded('openssl')): ?><p class="card badt"><?= t('PHP-tillägget openssl saknas, så SNMPv3-traps med kryptering kan inte tas emot.','The PHP openssl extension is missing, so encrypted SNMPv3 traps cannot be received.') ?></p><?php endif; ?>
<p data-live class="card <?= $ron?'okt':'badt' ?>"><?php if($ron): ?>● <?= t('Mottagaren körs','The receiver is running') ?> (<?= ($ri['trap']??0)?'trap UDP '.(int)$ri['trap']:t('trap avstängd','traps off') ?>, <?= ($ri['syslog']??0)?'syslog UDP '.(int)$ri['syslog']:t('syslog avstängd','syslog off') ?><?= !empty($ri['tcp'])?', syslog TCP '.(int)$ri['tcp'].' ('.(int)($ri['tcpc']??0).' '.t('anslutningar','connections').')':'' ?>)<?php if($cn): ?> – <?= (int)($cn['trap']??0) ?> traps, <?= (int)($cn['syslog']??0) ?> syslog <?= t('sedan start','since start') ?><?= !empty($cn['drop'])?', '.(int)$cn['drop'].' '.t('släppta (för många)','dropped (too many)'):'' ?><?= !empty($cn['ignored'])?', '.(int)$cn['ignored'].' '.t('filtrerade','filtered'):'' ?><?= !empty($cn['bad'])?', '.(int)$cn['bad'].' '.t('ej godkända','rejected'):'' ?><?php endif; ?><?php if(!empty($ri['err'])): ?><br><span class="badt"><?= h($ri['err']) ?></span><?php endif; ?>
<?php else: ?>○ <?= t('Mottagaren körs inte. Installera och starta tjänsten (en gång):','The receiver is not running. Install and start the service (once):') ?><br><code>sudo cp <?= h(__DIR__) ?>/vmmon-recv.service /etc/systemd/system/ &amp;&amp; sudo systemctl daemon-reload &amp;&amp; sudo systemctl enable --now vmmon-recv</code><br><small class="mut"><?= t('Filen vmmon-recv.service följer med i zip-filen; justera User= och sökvägarna om din installation avviker. Installationsskriptet gör detta automatiskt för nya installationer.','The file vmmon-recv.service is included in the zip file; adjust User= and the paths if your installation differs. The install script does this automatically for new installations.') ?></small><?php endif; ?></p>
<form method="post" class="card" id="trf"><?= csrf_field() ?><input type="hidden" name="a" value="save_traps">
<div style="display:flex;flex-wrap:wrap;gap:14px 24px;align-items:flex-end">
<label class="chk"><input type="checkbox" name="trap_on" value="1"<?= setting('trap_on','1')==='0'?'':' checked' ?>> <?= t('Ta emot SNMP traps','Receive SNMP traps') ?></label><label class="f" style="width:110px"><?= t('UDP-port','UDP port') ?><input name="trap_port" type="number" min="1" max="65535" value="<?= $tp ?>"></label>
<label class="chk"><input type="checkbox" name="syslog_on" value="1"<?= setting('syslog_on','1')==='0'?'':' checked' ?>> <?= t('Ta emot syslog','Receive syslog') ?></label><label class="f" style="width:110px"><?= t('UDP-port','UDP port') ?><input name="syslog_port" type="number" min="1" max="65535" value="<?= $sp ?>"></label>
<label class="chk"><input type="checkbox" name="syslog_tcp_on" value="1"<?= setting('syslog_tcp_on','0')==='1'?' checked':'' ?>> <?= t('Ta emot syslog över TCP','Receive syslog over TCP') ?></label><label class="f" style="width:110px"><?= t('TCP-port','TCP port') ?><input name="syslog_tcp_port" type="number" min="1" max="65535" value="<?= (int)setting('syslog_tcp_port',514) ?>"></label>
<label class="f" style="width:320px"><span><?= t('Godkända community (SNMP v1/v2c)','Accepted communities (SNMP v1/v2c)') ?><?= ib('Kommaseparerad lista, till exempel public,monitor. Tomt = alla community godkänns. Gäller bara v1 och v2c; v3 använder användarna nedan.','Comma-separated list, for example public,monitor. Empty = any community is accepted. Applies to v1 and v2c only; v3 uses the users below.') ?></span><input name="trap_comm" value="<?= h(setting('trap_comm','')) ?>" maxlength="300" placeholder="public"></label>
<label class="f" style="width:240px"><?= t('Spara bara minst så allvarliga som','Only keep events at least as severe as') ?><select name="log_maxsev"><?php foreach($SVN as $k=>$n) echo '<option value="'.$k.'"'.((int)setting('log_maxsev',7)===$k?' selected':'').'>'.$k.' – '.h($n).($k===7?' ('.t('allt','everything').')':'').'</option>'; ?></select></label>
<label class="f" style="width:190px"><span><?= t('Spara händelser i (dagar)','Keep events for (days)') ?><?= ib('Hur länge händelserna sparas, 1–3650 dagar (365 = ett år). Tabellen delas upp i en partition per dygn, och dygn som blivit för gamla tas bort på en gång. Ändringen gäller nästa städning, som körs var 10:e minut. Se rutan Lagring nedan för hur stor databasen blir.','How long events are kept, 1–3650 days (365 = one year). The table is split into one partition per day, and days that have become too old are removed in one go. A change applies at the next cleanup, which runs every 10 minutes. See the Storage box below for how large the database gets.') ?></span><input name="log_keep" type="number" min="1" max="3650" value="<?= (int)setting('log_keep',30) ?>"></label><label class="f" style="width:190px"><span><?= t('Spara dygnssammanställning (dagar)','Keep daily summary (days)') ?><?= ib('Hur länge den dagliga sammanställningen av brandväggstrafik (antal pass/block per källa, mål, port och regel) sparas. Den är mycket mindre än råloggen och kan därför sparas längre. Standard 730 dagar.','How long the daily firewall summary (pass/block counts per source, destination, port and rule) is kept. It is much smaller than the raw log, so it can be kept longer. Default 730 days.') ?></span><input name="log_sum_keep" type="number" min="1" max="3650" value="<?= (int)setting('log_sum_keep',730) ?>"></label>
<label class="f" style="width:250px"><span><?= t('Max per avsändare och minut (0 = ingen gräns)','Max per sender per minute (0 = no limit)') ?><?= ib('Skydd mot översvämning. Rader över gränsen från en avsändare under en minut släpps, och de syns som "släppta" i statusraden. För spårbarhet bör gränsen vara hög eller 0. Standard är 6000 (100 per sekund).','Flood protection. Lines above the limit from one sender within a minute are dropped, and show up as "dropped" in the status line. For traceability the limit should be high or 0. The default is 6000 (100 per second).') ?></span><input name="log_rate" type="number" min="0" value="<?= (int)setting('log_rate',6000) ?>"></label>
<label class="chk" style="flex:1 0 100%"><input type="checkbox" name="log_unknown" value="1"<?= setting('log_unknown','1')==='0'?'':' checked' ?>> <?= t('Spara även händelser från okända avsändare (ingen enhet med den IP-adressen)','Also keep events from unknown senders (no device with that IP address)') ?></label>
<label class="chk" style="flex:1 0 100%"><input type="checkbox" name="log_keepraw" value="1"<?= setting('log_keepraw','0')==='1'?' checked':'' ?>> <?= t('Spara även originalraden för tolkade brandväggsrader (kräver ungefär dubbelt så mycket utrymme)','Also keep the original line for parsed firewall lines (needs roughly twice the space)') ?></label>
<label class="chk" style="flex:1 0 100%"><input type="checkbox" name="log_nopass" value="1"<?= setting('log_nopass','0')==='1'?' checked':'' ?>> <?= t('Spara inte tillåten brandväggstrafik (pass/allow), bara blockerad. Minskar volymen kraftigt.','Do not keep allowed firewall traffic (pass/allow), only blocked. Greatly reduces the volume.') ?></label>
<label class="f" style="flex:1 0 100%"><span><?= t('Ignorera meddelanden som innehåller (en per rad, text eller /regex/)','Ignore messages containing (one per line, text or /regex/)') ?><?= ib('Meddelanden som matchar sparas aldrig. Exempel: "flows" tar bort Meraki-trafikloggar, "/DHCPACK|DHCPREQUEST/" tar bort DHCP-brus. Söker i meddelande, värdnamn och program.','Matching messages are never saved. Examples: "flows" removes Meraki traffic logs, "/DHCPACK|DHCPREQUEST/" removes DHCP noise. Searches the message, host name and program.') ?></span><textarea name="log_ignore" rows="3" maxlength="4000" style="width:100%"><?= h(setting('log_ignore','')) ?></textarea></label></div>
<h3><?= t('SNMPv3-användare','SNMPv3 users') ?><?= ib('Traps skickas av enheten, som är auktoritativ. För att kunna verifiera och dekryptera behöver VM Monitor känna till användarnamn och lösenord (lösenorden lagras krypterade). Ange samma värden som du konfigurerade på enheten som trap-användare. Lösenord ska vara minst 8 tecken.','Traps are sent by the device, which is authoritative. To verify and decrypt them VM Monitor needs to know the user name and passwords (passwords are stored encrypted). Enter the same values you configured on the device as the trap user. Passwords must be at least 8 characters.') ?></h3>
<table id="v3t"><tr><th><?= t('Användare','User') ?></th><th><?= t('Autentisering','Authentication') ?></th><th><?= t('Lösenord','Password') ?></th><th><?= t('Kryptering','Privacy') ?></th><th><?= t('Lösenord','Password') ?></th><th></th></tr>
<?php foreach(array_merge($v3,[[]]) as $x): ?><tr><td><input name="v3_u[]" value="<?= h($x['u']??'') ?>" maxlength="64" autocomplete="off"></td><td><select name="v3_ap[]"><?php foreach(['sha'=>'SHA','sha256'=>'SHA-256','sha384'=>'SHA-384','sha512'=>'SHA-512','md5'=>'MD5'] as $k=>$n) echo '<option value="'.$k.'"'.(($x['ap']??'sha')===$k?' selected':'').'>'.$n.'</option>'; ?></select></td><td><input type="password" name="v3_aw[]" value="<?= !empty($x['aw'])?'********':'' ?>" autocomplete="new-password" onfocus="this.select()"></td><td><select name="v3_pp[]"><?php foreach([''=>t('Ingen','None'),'aes'=>'AES-128','des'=>'DES'] as $k=>$n) echo '<option value="'.$k.'"'.(($x['pp']??'aes')===$k?' selected':'').'>'.$n.'</option>'; ?></select></td><td><input type="password" name="v3_pw[]" value="<?= !empty($x['pw'])?'********':'' ?>" autocomplete="new-password" onfocus="this.select()"></td><td><button type="button" class="btn sm danger" onclick="var r=this.closest('tr');if(document.querySelectorAll('#v3t tr').length>2)r.remove();else r.querySelectorAll('input').forEach(function(i){i.value=''})">✕</button></td></tr><?php endforeach; ?></table>
<p><button type="button" class="btn sm" onclick="var t=document.getElementById('v3t'),r=t.rows[t.rows.length-1].cloneNode(true);r.querySelectorAll('input').forEach(function(i){i.value=''});t.tBodies[0].appendChild(r)">＋ <?= t('Lägg till användare','Add user') ?></button></p>
<p class="mut"><?= t('Rader utan användarnamn sparas inte. Endast SHA/MD5 med AES-128 eller DES stöds; AES-192/256 stöds inte.','Rows without a user name are not saved. Only SHA/MD5 with AES-128 or DES is supported; AES-192/256 is not.') ?></p>
<button class="btn"><?= t('Spara','Save') ?></button></form>
<h3><?= t('Lagring','Storage') ?></h3>
<?php
$lst=null;
$lc=json_decode((string)setting('log_stat_cache',''),true);
if(is_array($lc)&&time()-(int)($lc['t']??0)<120&&isset($lc['v'])&&!isset($_GET['fresh'])) $lst=$lc['v'];
else try{
    $pi=log_part_info();
    $ti=db()->query("SELECT TABLE_ROWS r,DATA_LENGTH d,INDEX_LENGTH i FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='log_events'")->fetch();
    $old=db()->query('SELECT ts FROM log_events ORDER BY id LIMIT 1')->fetchColumn();
    $d1=(int)db()->query('SELECT COUNT(*) FROM log_events WHERE ts>=NOW()-INTERVAL 1 DAY')->fetchColumn();
    $lst=['pi'=>$pi,'ti'=>$ti,'old'=>$old,'d1'=>$d1];
    set_setting('log_stat_cache',json_encode(['t'=>time(),'v'=>$lst]));
}catch(Throwable $e){
    $lst=null;
}
?>
<?php if(!$lst||!$lst['ti']): ?><p class="mut"><?= t('Ingen lagringsstatistik ännu (tabellen log_events saknas eller är tom).','No storage statistics yet (the log_events table is missing or empty).') ?></p><?php
else: $mb=($lst['ti']['d']+$lst['ti']['i'])/1048576;
$days=$lst['old']?max(1,(time()-strtotime($lst['old']))/86400):1;
$kp=(int)setting('log_keep',30);
$perday=$mb/$days;
?>
<table class="card" style="max-width:640px"><tr><td><?= t('Antal händelser (ungefär)','Events (approx.)') ?></td><td><?= number_format((int)$lst['ti']['r'],0,',',' ') ?></td></tr>
<tr><td><?= t('Storlek (data + index)','Size (data + index)') ?></td><td><?= $mb>=1024?round($mb/1024,2).' GB':round($mb).' MB' ?></td></tr>
<tr><td><?= t('Äldsta händelse','Oldest event') ?></td><td><?= h((string)$lst['old']) ?> (<?= round($days,1) ?> <?= t('dygn','days') ?>)</td></tr>
<tr><td><?= t('Senaste 24 timmarna','Last 24 hours') ?></td><td><?= number_format($lst['d1'],0,',',' ') ?> <?= t('händelser','events') ?></td></tr>
<tr><td><?= t('Beräknad storlek vid ','Estimated size at ') ?><?= $kp ?> <?= t('dagar','days') ?></td><td><?= $days<2?t('för tidigt att beräkna (behöver minst ett par dygn data)','too early to estimate (needs at least a couple of days of data)'):(($perday*$kp)>=1024?round($perday*$kp/1024,1).' GB':round($perday*$kp).' MB') ?></td></tr>
<tr><td><?= t('Partitioner per dygn','Daily partitions') ?></td><td class="<?= $lst['pi']?'okt':'badt' ?>"><?= $lst['pi']?count($lst['pi']['parts']).' '.t('st','pcs'):t('Nej – kör den senaste SQL-filen (Uppdatera-fliken) så blir tabellen partitionerad. Tills dess raderas gamla rader i omgångar, vilket är långsammare.','No – run the latest SQL file (Update tab) to partition the table. Until then old rows are deleted in batches, which is slower.') ?></td></tr></table>
<p class="mut"><?= t('Tips för stora volymer (MariaDB/MySQL, i serverns konfiguration): sätt innodb_buffer_pool_size till så mycket minne du kan avvara, innodb_flush_log_at_trx_commit=2 ger snabbare skrivning (men du kan förlora den sista sekunden vid strömavbrott) och lägg databasen på snabb disk. Höj även net.core.rmem_max (till exempel 16777216) så att mottagaren kan ha en stor mottagningsbuffert och inte tappar rader vid toppar.','Tips for large volumes (MariaDB/MySQL, in the server configuration): set innodb_buffer_pool_size to as much memory as you can spare, innodb_flush_log_at_trx_commit=2 gives faster writes (but you may lose the last second on a power failure) and put the database on fast disk. Also raise net.core.rmem_max (for example 16777216) so the receiver can use a large receive buffer and does not lose lines during bursts.') ?></p><?php endif; ?>
<?php
elseif($v==='mibs'): $mf=[];
$mn=0;
$mq=trim((string)($_GET['q']??''));
$mr=[];
try{
    $mf=db()->query('SELECT id,module,fname,n,uploaded FROM mib_files ORDER BY module')->fetchAll();
    if($mq!==''){
        if(preg_match('/^\.?\d+(\.\d+)*$/',$mq)){
            $o=ltrim($mq,'.');
            $st=db()->prepare('SELECT * FROM mib_names WHERE oid=? OR oid LIKE ? ORDER BY oid LIMIT 100');
            $st->execute([$o,$o.'.%']);
        } else {
            $st=db()->prepare('SELECT * FROM mib_names WHERE name LIKE ? ORDER BY name LIMIT 100');
            $st->execute(['%'.addcslashes($mq,'%_\\').'%']);
        }
        $mr=$st->fetchAll();
    }
}catch(Throwable $e){
    echo '<p class="card badt">'.t('Tabellerna för MIB saknas – kör senaste SQL-filen under Uppdatera.','The MIB tables are missing – run the latest SQL file on the Update tab.').'</p>';
}
$have=[];
foreach($mf as $x) $have[$x['module']]=1;
$miss=[];
$std=['SNMPv2-SMI','SNMPv2-TC','SNMPv2-CONF','SNMPv2-MIB','RFC1155-SMI','RFC-1212','RFC-1215','RFC1065-SMI','RFC1213-MIB','RFC-1213','RFC1315-MIB'];
$mk=md5(setting('mib_ver','0').'|'.implode(',',array_column($mf,'id')));
$mc=json_decode((string)setting('mib_miss_cache',''),true);
$nc=json_decode((string)setting('mib_n_cache',''),true);
if(is_array($nc)&&($nc['k']??'')===$mk) $mn=(int)$nc['n'];
else {
    try{
        $mn=(int)db()->query('SELECT COUNT(*) FROM mib_names')->fetchColumn();
        set_setting('mib_n_cache',json_encode(['k'=>$mk,'n'=>$mn]));
    }catch(Throwable $e){}
}
if(is_array($mc)&&($mc['k']??'')===$mk) $miss=(array)($mc['v']??[]);
else {
    try{
        $imps=[];
        try{
            foreach(db()->query("SELECT JSON_EXTRACT(defs,'$.imports') imp FROM mib_files") as $x){
                $j=json_decode((string)$x['imp'],true);
                $imps[]=is_array($j)?$j:[];
            }
        }catch(Throwable $e){
            $imps=[];
            foreach(db()->query('SELECT defs FROM mib_files') as $x){
                $j=json_decode((string)$x['defs'],true);
                $imps[]=$j['imports']??[];
            }
        }
        foreach($imps as $l) foreach($l as $im) if(!isset($have[$im])&&!in_array($im,$std,true)) $miss[$im]=($miss[$im]??0)+1;
        arsort($miss);
        set_setting('mib_miss_cache',json_encode(['k'=>$mk,'v'=>$miss]));
    }catch(Throwable $e){}
}
?>
<h3><?= t('MIB-filer','MIB files') ?></h3>
<p class="card"><?= t('Ladda upp tillverkarens MIB-filer (.mib, .my, .txt eller en .zip med flera). Många MIB:ar bygger på andra: ladda upp även de som listas som saknade.','Upload the vendor MIB files (.mib, .my, .txt or a .zip with many). Many MIBs depend on others: also upload the ones listed as missing.') ?><br><span class="mut"><?= $mn ?> <?= t('namn kända','names known') ?> · <?= t('max uppladdning','upload limit') ?> <?= h(ini_get('upload_max_filesize')) ?> / <?= h(ini_get('post_max_size')) ?></span></p>
<?php if(!$mf&&setting('mib_seeded','')!=='1'): ?><p class="card warnt"><?= t('Inga MIB-filer inlästa än. De medföljande läses in automatiskt av bakgrundsprocessen, eller klicka här:','No MIB files loaded yet. The bundled ones are loaded automatically by the background service, or click here:') ?></p><?php endif; ?>
<form method="post" class="inline" style="margin:0 0 8px"><?= csrf_field() ?><input type="hidden" name="a" value="mib_seed"><button class="btn"><?= t('Läs in medföljande MIB-filer (Cisco, HP/Aruba, Fortinet, UniFi, MikroTik, Windows m.fl.)','Load the bundled MIB files (Cisco, HP/Aruba, Fortinet, UniFi, MikroTik, Windows etc.)') ?></button></form>
<form method="post" enctype="multipart/form-data" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="mib_upload"><input type="file" name="mibs[]" multiple accept=".mib,.my,.txt,.zip,.xml,.smi"> <button class="btn"><?= t('Ladda upp','Upload') ?></button></form>
<?php if($miss): ?><p class="card warnt"><?= t('Saknade MIB-filer (importeras av dina uppladdade):','Missing MIB files (imported by your uploads):') ?> <?= h(implode(', ',array_slice(array_keys($miss),0,25))) ?></p><?php endif; ?>
<h3><?= t('Sök namn / OID','Look up name / OID') ?></h3>
<form method="get" class="card inline"><input type="hidden" name="v" value="mibs"><input name="q" value="<?= h($mq) ?>" placeholder="ifOperStatus / 1.3.6.1.4.1.11…" size="40"> <button class="btn"><?= t('Sök','Search') ?></button> <span class="mut"><?= t('Hitta numeriskt OID för egna SNMP-värden (Inställningar → SNMP).','Find the numeric OID for custom SNMP values (Settings → SNMP).') ?></span></form>
<?php if($mq!==''): ?><div class="tw"><table class="card"><tr><th>OID</th><th><?= t('Namn','Name') ?></th><th>MIB</th><th><?= t('Typ','Type') ?></th><th><?= t('Värden','Values') ?></th></tr>
<?php
foreach($mr as $x): $en=$x['enums']?json_decode($x['enums'],true):[];
$et=[];
foreach((array)$en as $k=>$nm) $et[]=$nm.'='.$k;
?><tr><td><code><?= h($x['oid']) ?></code></td><td><?= h($x['name']) ?></td><td><?= h($x['module']) ?></td><td><?= ['n'=>t('Notifiering','Notification'),'o'=>t('Objekt','Object'),'i'=>t('Nod','Node')][$x['kind']]??'' ?></td><td><?= h(implode(', ',$et)) ?></td></tr><?php
endforeach;
if(!$mr):
?><tr><td colspan="5"><?= t('Inga träffar.','No matches.') ?></td></tr><?php endif; ?></table></div><?php endif; ?>
<?php if($mf): ?><details<?= $mq===''?'':'' ?>><summary><b><?= t('Uppladdade MIB-filer','Uploaded MIB files') ?> (<?= count($mf) ?>)</b></summary><div class="tw"><table class="card"><tr><th>Module</th><th><?= t('Fil','File') ?></th><th><?= t('Definitioner','Definitions') ?></th><th><?= t('Uppladdad','Uploaded') ?></th><th></th></tr>
<?php foreach($mf as $x): ?><tr><td><?= h($x['module']) ?></td><td><?= h($x['fname']) ?></td><td><?= (int)$x['n'] ?></td><td><?= h($x['uploaded']) ?></td><td><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="a" value="mib_del"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button class="btn sm" onclick="return confirm('<?= h(t('Ta bort denna MIB?','Remove this MIB?')) ?>')"><?= t('Ta bort','Remove') ?></button></form></td></tr><?php endforeach; ?></table></div></details><?php endif; ?>
<?php
elseif($v==='api'): require_once 'api_lib.php';
$ok=api_tokens_ok();
$bu=base_url().'api/v1.php';
$nt=$_SESSION['api_new']??'';
unset($_SESSION['api_new']);
?>
<h3>API</h3>
<p class="mut"><?= t('Skrivskyddat REST/JSON-API','Read-only REST/JSON API') ?></p>
<?php if(!$ok): ?><p class="card badt"><?= t('Tabellen api_tokens saknas – kör sql/3.17.sql (Uppdatera-fliken) först.','The api_tokens table is missing – run sql/3.17.sql (Update tab) first.') ?></p><?php else: ?>
<?php if($nt): ?><div class="card okt"><b><?= t('Ny token – kopiera den nu, den visas bara en gång:','New token – copy it now, it is shown only once:') ?></b><br><code style="user-select:all;font-size:15px"><?= h($nt) ?></code></div><?php endif; ?>
<form method="post" class="inline card"><?= csrf_field() ?><input type="hidden" name="a" value="api_create"><label class="f"><?= t('Namn (t.ex. Grafana)','Name (e.g. Grafana)') ?><input name="name" maxlength="80" required></label><button class="btn"><?= t('Skapa token','Create token') ?></button></form>
<table class="card"><tr><th><?= t('Namn','Name') ?></th><th><?= t('Token börjar med','Token starts with') ?></th><th><?= t('Skapad','Created') ?></th><th><?= t('Senast använd','Last used') ?></th><th>IP</th><th>Status</th><th></th></tr>
<?php foreach(db()->query('SELECT * FROM api_tokens ORDER BY id') as $tk): ?><tr><?php $dm=$tk['enabled']?'':' style="opacity:.45"'; ?><td<?= $dm ?>><b><?= h($tk['name']) ?></b></td><td<?= $dm ?>><code><?= h($tk['prefix']) ?>…</code></td><td<?= $dm ?>><?= h($tk['created_at']) ?></td><td<?= $dm ?>><?= h($tk['last_used']??'–') ?></td><td<?= $dm ?>><?= h($tk['last_ip']??'–') ?></td><td<?= $dm ?>><?= $tk['enabled']?t('Aktiv','Active'):t('Avstängd','Disabled') ?></td><td class="inline"><form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="api_toggle"><input type="hidden" name="id" value="<?= (int)$tk['id'] ?>"><button class="btn sm warn"><?= $tk['enabled']?t('Stäng av','Disable'):t('Aktivera','Enable') ?></button></form><form method="post" onsubmit="return confirm('<?= h(t('Ta bort token?','Delete token?')) ?>')"><?= csrf_field() ?><input type="hidden" name="a" value="api_del"><input type="hidden" name="id" value="<?= (int)$tk['id'] ?>"><button class="btn sm danger"><?= t('Ta bort','Delete') ?></button></form></td></tr><?php endforeach; ?></table>
<?php endif; ?>
<h3><?= t('Användning','Usage') ?></h3>
<pre class="card" style="overflow:auto;white-space:pre-wrap">curl -H "Authorization: Bearer TOKEN" "<?= h($bu) ?>?r=devices"
curl -H "Authorization: Bearer TOKEN" "<?= h($bu) ?>?r=alerts"
curl -H "Authorization: Bearer TOKEN" "<?= h($bu) ?>?r=series&amp;metric=cpu&amp;device=1&amp;from=-24h"</pre>
<p><b>Grafana (Prometheus):</b> <?= t('lägg till som scrape-mål i prometheus.yml:','add as a scrape target in prometheus.yml:') ?></p>
<pre class="card" style="overflow:auto">scrape_configs:
  - job_name: vmmon
    metrics_path: /<?= h(ltrim(parse_url($bu,PHP_URL_PATH)?:'/api/v1.php','/')) ?>

    params: { r: [metrics] }
    authorization: { type: Bearer, credentials: TOKEN }
    scheme: <?= is_https()?'https':'http' ?>

    static_configs: [ { targets: ['<?= h($_SERVER['HTTP_HOST']??'localhost') ?>'] } ]</pre>
<p><b>Grafana (Infinity / JSON API):</b> <?= t('URL','URL') ?> <code><?= h($bu) ?>?r=series&amp;metric=cpu&amp;device=1&amp;from=${__from}&amp;to=${__to}</code>, <?= t('rubrik','header') ?> <code>Authorization: Bearer TOKEN</code>, <?= t('rows-root','rows root') ?> <code>points</code> (<?= t('kolumner','columns') ?> <code>ts</code>/<code>value</code>).</p>
<p class="mut"><?= t('Endpoints: r=devices, device&id=N, checks, interfaces, alerts, rules, events, alert_log, series, metrics. Se r= utan värde för en lista.','Endpoints: r=devices, device&id=N, checks, interfaces, alerts, rules, events, alert_log, series, metrics. Call without r= for a list.') ?></p>
<?php else: ?>
<?php
$NS=['email'=>t('E-post','Email'),'tg'=>'Telegram','wh'=>'Webhook','signal'=>'Signal','sms'=>'SMS','ntfy'=>'ntfy','push'=>'Web Push'];
$n=isset($NS[$_GET['n']??''])?$_GET['n']:'email';
$NCf=notify_cfg();
?>
<p class="mut"><small><?= t('Välj hur larm ska skickas. Varje sätt har sin egen flik. En grön prick betyder att sättet är konfigurerat. Vilka sätt en larmregel använder väljer du på själva regeln under Larm.','Choose how alerts are sent. Each method has its own tab. A green dot means the method is configured. Which methods a rule uses is chosen on the rule itself under Alerts.') ?></small></p>
<div class="stabs">
<?php foreach($NS as $k=>$nm): ?><a<?= $n===$k?' class="on"':'' ?> href="settings.php?v=notifications&amp;n=<?= $k ?>"><?= h($nm) ?><?= !empty($NCf[$k])?' <span class="ndot"></span>':'' ?></a>
<?php endforeach; ?>
</div>
<?php if($n==='email'): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_notif"><input type="hidden" name="sect" value="email">
<div class="card ntp">
<div class="inline"><?= f(t('SMTP-server','SMTP server'),'smtp_host','','text','placeholder="smtp.exempel.se"') ?><?= f('Port','smtp_port','587','number') ?>
<label class="f"><?= t('Kryptering','Encryption') ?><?= opts('smtp_sec',['none'=>t('Ingen','None'),'tls'=>'STARTTLS (587)','ssl'=>'SSL/TLS (465)'],setting('smtp_sec','none')) ?></label>
<?= f(t('Användarnamn (tomt = ingen inloggning)','Username (empty = no login)'),'smtp_user','') ?><?= sf(t('Lösenord','Password'),'smtp_pass') ?>
<?= f(t('Avsändaradress','Sender address'),'smtp_from','','email') ?><?= f(t('Avsändarnamn','Sender name'),'smtp_from_name','VM Monitor') ?>
<label class="f" style="min-width:340px"><?= t('Larmkontakter (e-post, flera: komma eller ny rad)','Alarm contacts (email, several: comma or new line)') ?><textarea name="alarm_contacts" rows="2" cols="44" placeholder="a@exempel.se, b@exempel.se"><?= h(setting('alarm_contacts','')) ?></textarea></label></div>
<div class="inline" style="margin-top:10px"><input form="f_tm" type="email" name="to" required placeholder="<?= t('Skicka testmail till…','Send test mail to…') ?>"><button form="f_tm" class="btn sm"><?= t('Skicka testmail','Send test mail') ?></button><span class="mut"><?= t('(använder sparade inställningar)','(uses saved settings)') ?></span></div>
<div style="margin-top:14px"><button class="btn"><?= t('Spara','Save') ?></button></div></div></form>
<?php endif; ?>
<?php if($n==='tg'): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_notif"><input type="hidden" name="sect" value="tg">
<div class="card ntp">
<div class="inline"><?= sf(t('Bot-token','Bot token'),'tg_token','size="40"') ?><?= f(t('Chat-ID (flera: komma)','Chat ID (several: comma)'),'tg_chat','','text','placeholder="-1001234567890" size="30"') ?><?= f(t('Tråd-ID (valfritt, för forum-ämnen)','Thread ID (optional, for forum topics)'),'tg_thread','') ?></div>
<div class="inline" style="margin-top:10px"><button form="f_tt" class="btn sm"><?= t('Skicka testmeddelande','Send test message') ?></button><span class="mut"><?= t('(använder sparade inställningar)','(uses saved settings)') ?></span></div>
<div style="margin-top:14px"><button class="btn"><?= t('Spara','Save') ?></button></div></div></form>
<?php endif; ?>
<?php if($n==='wh'): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_notif"><input type="hidden" name="sect" value="wh">
<div class="card ntp">
<div class="inline"><?= f('URL','wh_url','','text','placeholder="https://…" size="50"') ?>
<label class="f"><?= t('Format','Format') ?><?= opts('wh_format',['json'=>t('Generisk JSON','Generic JSON'),'slack'=>'Slack / Teams ({"text"})','discord'=>'Discord ({"content"})'],setting('wh_format','json')) ?></label>
<?= f(t('Header-namn (valfritt)','Header name (optional)'),'wh_header','','text','placeholder="Authorization"') ?><?= sf(t('Header-värde / hemlighet','Header value / secret'),'wh_secret','size="30"') ?></div>
<div class="inline" style="margin-top:10px"><button form="f_tw" class="btn sm"><?= t('Skicka testanrop','Send test call') ?></button><span class="mut"><?= t('(använder sparade inställningar)','(uses saved settings)') ?></span></div>
<div style="margin-top:14px"><button class="btn"><?= t('Spara','Save') ?></button></div></div></form>
<?php endif; ?>
<?php if($n==='signal'): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_notif"><input type="hidden" name="sect" value="signal">
<div class="card ntp">
<p class="mut"><?= t('Signal har inget officiellt API. Detta kräver en egen <a href="https://github.com/bbernhard/signal-cli-rest-api" target="_blank" rel="noopener">signal-cli-rest-api</a> (Docker) där ett nummer är registrerat eller länkat. Ange dess adress, avsändarnumret och mottagare (E.164, t.ex. +46701234567).','Signal has no official API. This needs your own <a href="https://github.com/bbernhard/signal-cli-rest-api" target="_blank" rel="noopener">signal-cli-rest-api</a> (Docker) with a registered or linked number. Enter its address, the sender number and recipients (E.164, e.g. +46701234567).') ?></p>
<div class="inline"><?= f(t('API-adress','API address'),'signal_url','','text','placeholder="http://localhost:8080" size="34"') ?><?= f(t('Avsändarnummer','Sender number'),'signal_from','','text','placeholder="+46701234567"') ?><?= f(t('Mottagare (flera: komma)','Recipients (several: comma)'),'signal_to','','text','placeholder="+46709876543" size="30"') ?></div>
<div class="inline" style="margin-top:10px"><?= f(t('Header-namn (valfritt)','Header name (optional)'),'signal_header','','text','placeholder="Authorization"') ?><?= sf(t('Header-värde, t.ex. Bearer …','Header value, e.g. Bearer …'),'signal_secret','size="30"') ?></div>
<div class="inline" style="margin-top:10px"><button form="f_tsg" class="btn sm"><?= t('Skicka testmeddelande','Send test message') ?></button><span class="mut"><?= t('(använder sparade inställningar)','(uses saved settings)') ?></span></div>
<div style="margin-top:14px"><button class="btn"><?= t('Spara','Save') ?></button></div></div></form>
<?php endif; ?>
<?php if($n==='ntfy'): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_notif"><input type="hidden" name="sect" value="ntfy">
<div class="card ntp">
<p class="mut"><?= t('ntfy skickar notiser till en app på iPhone och Android (appen heter ntfy). Installera appen och prenumerera på ditt topic. Du kan använda den publika servern ntfy.sh, din egen server, eller båda. På ntfy.sh är topic-namnet det enda skyddet, så välj ett långt slumpmässigt namn.','ntfy sends notifications to an app on iPhone and Android (the app is called ntfy). Install the app and subscribe to your topic. You can use the public server ntfy.sh, your own server, or both. On ntfy.sh the topic name is the only protection, so choose a long random name.') ?></p>
<div class="inline" style="margin-top:6px"><label class="chk"><input type="checkbox" name="ntfy_pub" value="1"<?= setting('ntfy_pub','0')==='1'?' checked':'' ?>> <b><?= t('Använd ntfy.sh (publik server)','Use ntfy.sh (public server)') ?></b></label></div>
<div class="inline" style="margin-top:6px"><?= f('Topic','ntfy_pub_topic','','text','size="36" placeholder="vmmon-a1b2c3d4e5f6a7b8" id="ntfypt"') ?><button type="button" class="btn sm" id="ntfyrnd" style="align-self:flex-end"><?= t('Slumpa topic','Random topic') ?></button><?= sf(t('Åtkomsttoken (valfritt, för reserverat topic)','Access token (optional, for a reserved topic)'),'ntfy_pub_token','size="30"') ?></div>
<div class="inline" style="margin-top:18px"><label class="chk"><input type="checkbox" name="ntfy_own" value="1"<?= setting('ntfy_own','0')==='1'?' checked':'' ?>> <b><?= t('Använd egen ntfy-server','Use your own ntfy server') ?></b></label></div>
<div class="inline" style="margin-top:6px"><?= f(t('Serveradress','Server address'),'ntfy_own_url','','text','placeholder="https://ntfy.example.com" size="34"') ?><?= f('Topic','ntfy_own_topic','','text','size="26" placeholder="vmmon"') ?><?= sf(t('Token eller användare:lösenord (valfritt)','Token or user:password (optional)'),'ntfy_own_token','size="30"') ?></div>
<div class="inline" style="margin-top:14px"><button type="button" class="btn sm" onclick="document.getElementById('f_tn').submit()"><?= t('Skicka testmeddelande','Send test message') ?></button><span class="mut"><?= t('(använder sparade inställningar)','(uses saved settings)') ?></span></div>
<script>
document.getElementById('ntfyrnd').onclick = function () {
    var a = new Uint8Array(8);
    crypto.getRandomValues(a);
    document.getElementById('ntfypt').value = 'vmmon-' + Array.prototype.map.call(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
};
</script>
<div style="margin-top:14px"><button class="btn"><?= t('Spara','Save') ?></button></div></div></form>
<?php endif; ?>
<?php if($n==='sms'): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="save_notif"><input type="hidden" name="sect" value="sms">
<div class="card ntp">
<p class="mut"><?= t('Fungerar med de flesta SMS-leverantörer som har ett HTTP-API (46elks, Twilio, Sinch, Telnyx m.fl.). Skriv in leverantörens URL och en meddelandemall med {to}, {from} och {message}. Kom ihåg att SMS kostar per meddelande – använd det bara för kritiska larm.','Works with most SMS providers that have an HTTP API (46elks, Twilio, Sinch, Telnyx, etc.). Enter the provider URL and a body template using {to}, {from} and {message}. Remember that SMS costs per message – use it for critical alerts only.') ?></p>
<div class="inline"><label class="f"><?= t('Mall (fyller i fälten nedan)','Preset (fills the fields below)') ?><select id="smsp"><option value="">–</option><option value="46elks">46elks</option><option value="twilio">Twilio</option><option value="generic">JSON-API (Bearer)</option></select></label>
<?= f('URL','sms_url','','text','placeholder="https://api.46elks.com/a1/sms" size="46"') ?>
<label class="f"><?= t('Metod','Method') ?><?= opts('sms_method',['POST'=>'POST','GET'=>'GET'],setting('sms_method','POST')) ?></label>
<label class="f"><?= t('Innehåll (POST)','Body format (POST)') ?><?= opts('sms_format',['form'=>'Form (x-www-form-urlencoded)','json'=>'JSON'],setting('sms_format','form')) ?></label></div>
<div class="inline" style="margin-top:10px"><label class="f" style="min-width:380px"><?= t('Meddelandemall (POST) – {to} {from} {message}','Body template (POST) – {to} {from} {message}') ?><textarea name="sms_body" rows="2" cols="46" placeholder="from={from}&to={to}&message={message}"><?= h(setting('sms_body','')) ?></textarea></label>
<?= f(t('Avsändare (från)','Sender (from)'),'sms_from','','text','placeholder="VMMonitor"') ?><?= f(t('Mottagare (flera: komma)','Recipients (several: comma)'),'sms_to','','text','placeholder="+46701234567" size="30"') ?><?= f(t('Max tecken','Max characters'),'sms_max','300','number') ?></div>
<div class="inline" style="margin-top:10px"><?= f(t('API-användare / konto (Basic auth, valfritt)','API user / account (Basic auth, optional)'),'sms_user','') ?><?= sf(t('API-lösenord / token','API password / token'),'sms_pass') ?>
<?= f(t('Header-namn (valfritt)','Header name (optional)'),'sms_header','','text','placeholder="Authorization"') ?><?= sf(t('Header-värde, t.ex. Bearer …','Header value, e.g. Bearer …'),'sms_secret','size="30"') ?></div>
<div class="inline" style="margin-top:10px"><button form="f_ts" class="btn sm"><?= t('Skicka test-SMS','Send test SMS') ?></button><span class="mut"><?= t('(använder sparade inställningar)','(uses saved settings)') ?></span></div>
<script>
(function () {
    var p = document.getElementById('smsp');
    if (!p) return;
    var P = {
        '46elks': { u: 'https://api.46elks.com/a1/sms', m: 'POST', f: 'form', b: 'from={from}&to={to}&message={message}' },
        twilio: {
            u: 'https://api.twilio.com/2010-04-01/Accounts/DITT_ACCOUNT_SID/Messages.json',
            m: 'POST',
            f: 'form',
            b: 'From={from}&To={to}&Body={message}'
        },
        generic: { u: 'https://api.exempel.se/sms', m: 'POST', f: 'json', b: '{"from":"{from}","to":"{to}","text":"{message}"}' }
    };
    p.onchange = function () {
        var x = P[p.value];
        if (!x) return;
        var q = function (n) {
            return document.querySelector('[name=' + n + ']');
        };
        q('sms_url').value = x.u;
        q('sms_method').value = x.m;
        q('sms_format').value = x.f;
        q('sms_body').value = x.b;
        if (p.value !== 'generic')
            alert(
                LANG === 'en'
                    ? 'Enter API username/password (46elks) or Account SID + Auth Token (Twilio) in the API user/password fields, and the sender and recipients (E.164, +46…).'
                    : 'Fyll i API-användare/lösenord (46elks) eller Account SID + Auth Token (Twilio) i fälten för API-användare/lösenord, samt avsändare och mottagare (E.164, +46…).'
            );
    };
})();
</script>
<div style="margin-top:14px"><button class="btn"><?= t('Spara','Save') ?></button></div></div></form>
<?php endif; ?>
<?php if($n==='push'):
$vk=vapid_keys();
try{
    $pdv=db()->query('SELECT p.*,u.username FROM push_subs p LEFT JOIN users u ON u.id=p.user_id ORDER BY p.id')->fetchAll();
    $ptab=true;
}catch(Throwable $e){
    $pdv=[];
    $ptab=false;
}
?>
<div class="card ntp">
<p class="mut"><?= t('Web Push skickar notiser direkt till telefonens eller datorns webbläsare, utan någon app från en app-butik. Aktivera det på varje enhet där du vill ha notiserna. På Android fungerar det i Chrome. På iPhone/iPad (iOS 16.4 eller senare) måste sidan först läggas på hemskärmen (Dela → Lägg till på hemskärmen) och öppnas därifrån. Kräver HTTPS.','Web Push sends notifications straight to the browser on your phone or computer, without an app from an app store. Enable it on each device where you want the notifications. On Android it works in Chrome. On iPhone/iPad (iOS 16.4 or later) the page must first be added to the home screen (Share → Add to Home Screen) and opened from there. Requires HTTPS.') ?></p>
<?php if(!is_https()): ?><p class="badt"><?= t('Sidan körs inte över HTTPS – webbläsare tillåter Web Push bara över HTTPS.','The page is not served over HTTPS – browsers only allow Web Push over HTTPS.') ?></p><?php endif; ?>
<?php if(!$vk): ?><p class="badt"><?= t('Kunde inte skapa VAPID-nycklar (PHP-tillägget openssl saknas?).','Could not create the VAPID keys (is the PHP openssl extension missing?).') ?></p>
<?php elseif(!$ptab): ?><p class="badt"><?= t('Tabellen push_subs saknas – kör uppdateringen (sql/4.17.sql).','The table push_subs is missing – run the update (sql/4.17.sql).') ?></p>
<?php else: ?>
<div id="pushbox" class="inline" style="margin-top:10px"><label class="f"><?= t('Enhetens namn','Device name') ?><input class="plabel" maxlength="100" placeholder="<?= h(t('t.ex. Pelles iPhone','e.g. My iPhone')) ?>"></label>
<button type="button" class="btn go pon" style="align-self:flex-end"><?= t('Aktivera på den här enheten','Enable on this device') ?></button><button type="button" class="btn warn poff" style="align-self:flex-end" hidden><?= t('Stäng av på den här enheten','Disable on this device') ?></button><span class="pmsg mut" style="align-self:center"></span></div>
<script>window.PUSHCFG = { key: <?= json_encode($vk[1]) ?>, t: <?= json_encode(csrf()) ?> };</script><script src="assets/push.js"></script>
<h4 class="sh"><?= t('Registrerade enheter','Registered devices') ?></h4>
<table class="card"><tr><th><?= t('Enhet','Device') ?></th><th><?= t('Användare','User') ?></th><th><?= t('Registrerad','Registered') ?></th><th><?= t('Senast levererad','Last delivered') ?></th><th><?= t('Senaste fel','Last error') ?></th><th></th></tr>
<?php foreach($pdv as $d): ?><tr><td><b><?= h($d['label']?:'#'.$d['id']) ?></b></td><td><?= h($d['username']??'–') ?></td><td><?= h($d['created']) ?></td><td><?= h($d['last_ok']?:'–') ?></td><td class="<?= $d['last_err']?'badt':'' ?>"><?= h($d['last_err']?:'–') ?></td><td class="inline"><form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="push_del"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><button class="btn sm danger"><?= t('Ta bort','Remove') ?></button></form></td></tr><?php endforeach; ?>
<?php if(!$pdv): ?><tr><td colspan="6" class="mut"><?= t('Inga enheter är registrerade ännu.','No devices are registered yet.') ?></td></tr><?php endif; ?></table>
<div class="inline" style="margin-top:12px"><button type="button" class="btn sm" onclick="document.getElementById('f_tpush').submit()" <?= $pdv?'':'disabled' ?>><?= t('Skicka testnotis till alla enheter','Send a test notification to all devices') ?></button></div>
<?php endif; ?>
</div>
<?php endif; ?>
<form id="f_tm" method="post"><?= csrf_field() ?><input type="hidden" name="a" value="test"></form>
<form id="f_tt" method="post"><?= csrf_field() ?><input type="hidden" name="a" value="test_tg"></form>
<form id="f_tw" method="post"><?= csrf_field() ?><input type="hidden" name="a" value="test_wh"></form>
<form id="f_tsg" method="post"><?= csrf_field() ?><input type="hidden" name="a" value="test_signal"></form>
<form id="f_ts" method="post"><?= csrf_field() ?><input type="hidden" name="a" value="test_sms"></form>
<form id="f_tn" method="post"><?= csrf_field() ?><input type="hidden" name="a" value="test_ntfy"></form>
<form id="f_tpush" method="post"><?= csrf_field() ?><input type="hidden" name="a" value="test_push"></form>
<?php endif; ?>
<script>
document.querySelectorAll('form input:not([type=hidden]):not([type=checkbox]),form select').forEach(function (i) {
    i.setAttribute('data-bwignore', 'true');
    i.setAttribute('data-1p-ignore', '');
    i.setAttribute('data-lpignore', 'true');
    i.setAttribute('data-form-type', 'other');
    if (i.type === 'password' || !i.autocomplete) i.setAttribute('autocomplete', i.type === 'password' ? 'new-password' : 'off');
});
</script>
<script>
(function () {
    var L = document.querySelectorAll('[data-live]');
    if (!L.length || !window.fetch || !window.DOMParser) return;
    setInterval(function () {
        if (document.hidden) return;
        fetch(location.href, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                return r.ok ? r.text() : '';
            })
            .then(function (t) {
                if (!t) return;
                var d = new DOMParser().parseFromString(t, 'text/html').querySelectorAll('[data-live]');
                if (d.length !== L.length) return;
                [].forEach.call(L, function (e, i) {
                    if (e.innerHTML !== d[i].innerHTML) e.innerHTML = d[i].innerHTML;
                    if (e.className !== d[i].className) e.className = d[i].className;
                });
            })
            .catch(function () {});
    }, 10000);
})();
</script>
<?php bottom();
