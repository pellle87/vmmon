<?php
defined('VMMON_VERSION')||define('VMMON_VERSION','4.32.0');
defined('VMMON_REPO')||define('VMMON_REPO','pellle87/vmmon');
if(is_file(__DIR__.'/config.local.php')) require __DIR__.'/config.local.php';
// DB credentials live in config.local.php so that config.php can always be replaced
// Container/Docker: the connection is given by environment variables (VMMON_DB_HOST, _PORT, _NAME, _USER, _PASS) and the encryption key by VMMON_SECRET_KEY. config.local.php takes precedence.
$vmH=getenv('VMMON_DB_HOST');
defined('DB_DSN')||define('DB_DSN',($vmH!==false&&$vmH!=='')?'mysql:host='.$vmH.';port='.((int)getenv('VMMON_DB_PORT')?:3306).';dbname='.(getenv('VMMON_DB_NAME')?:'vmmon').';charset=utf8mb4':'mysql:host=localhost;dbname=vmmon;charset=utf8mb4');
defined('DB_USER')||define('DB_USER',getenv('VMMON_DB_USER')?:'vmmon');
defined('DB_PASS')||define('DB_PASS',getenv('VMMON_DB_PASS')!==false?getenv('VMMON_DB_PASS'):'byt-losenord');
if(!defined('SECRET_KEY')&&(string)getenv('VMMON_SECRET_KEY')!=='') define('SECRET_KEY',(string)getenv('VMMON_SECRET_KEY'));
function is_https(){
    if(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off') return true;
    $tp=array_filter(array_map('trim',explode(',',(string)setting('trusted_proxies',''))));
    return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO']??''))==='https'&&in_array((string)($_SERVER['REMOTE_ADDR']??''),$tp,true);
}
// Address of the installation for links in e-mail. The Host header is sent by the client, so a configured public address is preferred
// (otherwise a forged Host header could put a foreign address in a password-reset mail); without one only a plausible host name is accepted.
function base_url(){
    $p=trim((string)setting('public_url',''));
    if($p!=='') return rtrim($p,'/').'/';
    $h=(string)($_SERVER['HTTP_HOST']??'');
    if(!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$|^\[[0-9a-fA-F:]+\](:\d{1,5})?$/',$h)) $h=(string)($_SERVER['SERVER_NAME']??'localhost');
    return (is_https()?'https':'http').'://'.$h.rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/')),'/').'/';
}
// Maintenance (set by update.php while files are replaced): everything except the update page answers 503 for a while
if(PHP_SAPI!=='cli'&&is_file(__DIR__.'/maintenance.flag')&&basename((string)($_SERVER['SCRIPT_NAME']??''))!=='update.php'){
    if(time()-(int)@filemtime(__DIR__.'/maintenance.flag')<900){
        http_response_code(503);
        header('Retry-After: 60');
        header('Cache-Control: no-store');
        if(basename((string)($_SERVER['SCRIPT_NAME']??''))==='v1.php'||strpos((string)($_SERVER['HTTP_ACCEPT']??''),'application/json')!==false){
            header('Content-Type: application/json');
            echo json_encode(['maintenance'=>true,'message'=>'VM Monitor is being updated']);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><meta http-equiv="refresh" content="10"><title>VM Monitor</title><body style="font-family:sans-serif;margin:3em"><h2>VM Monitor is being updated</h2><p>Maintenance in progress – this page reloads by itself.</p></body>';
        }
        exit;
    }
    @unlink(__DIR__.'/maintenance.flag');
}
// Content-Security-Policy: inline scripts only run with this request's nonce, so a <script> tag injected into a page does not execute.
// csp_mode (Configuration > Security): report = only log violations (Server Logs, source csp), on = enforce, off = no header.
defined('CSPN')||define('CSPN',PHP_SAPI==='cli'?'':rtrim(strtr(base64_encode(random_bytes(18)),'+/','-_'),'='));
function csp_policy(){
    $d=str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/')));
    if(substr($d,-4)==='/api') $d=substr($d,0,-4);
    return "default-src 'self'; script-src 'self' 'nonce-".CSPN."'; script-src-attr 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; media-src 'self' data: blob:; worker-src 'self'; manifest-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'; report-uri ".rtrim($d,'/').'/csp_report.php';
}
if(PHP_SAPI!=='cli'){
    $sh=max(0,(int)setting('session_hours',0));
    if($sh>0){
        $sl=$sh*3600;
        ini_set('session.gc_maxlifetime',(string)$sl);
        $sd=sys_get_temp_dir().'/vmmon_sessions';
        if(!is_dir($sd)) @mkdir($sd,0700,true);
        if(is_dir($sd)&&is_writable($sd)) session_save_path($sd);
        session_set_cookie_params(['lifetime'=>$sl,'path'=>'/','secure'=>is_https(),'httponly'=>true,'samesite'=>'Lax']);
    } else session_set_cookie_params(['path'=>'/','secure'=>is_https(),'httponly'=>true,'samesite'=>'Lax']);
    header('X-Frame-Options: SAMEORIGIN');
    // This is a private admin tool: keep it out of search engines, archives and link previews.
    header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    if(is_https()) header('Strict-Transport-Security: max-age=15552000');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    $cspm=(string)setting('csp_mode','report');
    if($cspm==='on'||$cspm==='report') header(($cspm==='on'?'Content-Security-Policy':'Content-Security-Policy-Report-Only').': '.csp_policy());
    session_start();
} else $_SESSION=[];
// The connection is checked at most every 5 seconds; after e.g. a MariaDB restart, long-running processes (recv, worker, zbx) reconnect by themselves.
function db(){
    static $p,$chk=0;
    $now=time();
    if($p!==null&&$now-$chk>=5){
        $chk=$now;
        try{
            $p->query('SELECT 1')->closeCursor();
        }catch(Throwable $e){
            $p=null;
        }
    }
    if($p===null){
        $n=new PDO(DB_DSN,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        db_tz($n);
        $p=$n;
        $chk=$now;
    }
    return $p;
}
// The database NOW() must show the same time as PHP (otherwise the database time zone, often UTC, gets mixed with PHP's local time). Set per connection from PHP's UTC offset and refreshed at daylight saving changes.
function db_tz($p=null){
    static $last=null;
    $o=date('P');
    if($o===$last) return;
    try{
        ($p??db())->exec("SET time_zone='$o'");
        $last=$o;
    }catch(Throwable $e){}
}
function h($s){
    return htmlspecialchars((string)$s,ENT_QUOTES);
}
// If reading fails (e.g. the database is restarting) the last settings read are kept instead of everything falling back to defaults - otherwise the listeners would close their own ports.
function setting($k,$d='',$reset=false){
    static $s=null,$last=[];
    if($reset) $s=null;
    if($s===null){
        $s=[];
        try{
            foreach(db()->query('SELECT k,v FROM settings') as $r)$s[$r['k']]=$r['v'];
            $last=$s;
        }catch(Throwable $e){
            $s=$last;
        }
    }
    return $s[$k]??$d;
}
function set_setting($k,$v){
    if(isset($GLOBALS['AUDIT'])&&function_exists('audit_change')) audit_change($k,(string)$v);
    db()->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([$k,(string)$v]);
}
function client_ip(){
    $ra=(string)($_SERVER['REMOTE_ADDR']??'');
    $tp=array_filter(array_map('trim',explode(',',(string)setting('trusted_proxies',''))));
    if($ra===''||!$tp||!in_array($ra,$tp,true)) return $ra;
    $x=trim((string)($_SERVER['HTTP_X_FORWARDED_FOR']??''));
    if($x!==''){
        $l=array_reverse(array_map('trim',explode(',',$x)));
        foreach($l as $ip){
            if(!in_array($ip,$tp,true)&&filter_var($ip,FILTER_VALIDATE_IP)) return $ip;
        }
    }
    $r=trim((string)($_SERVER['HTTP_X_REAL_IP']??''));
    return filter_var($r,FILTER_VALIDATE_IP)?$r:$ra;
}
function lang(){
    if(isset($GLOBALS['force_lang'])) return $GLOBALS['force_lang'];
    $l=$_SESSION['lang']??$_COOKIE['lang']??'en';
    return $l==='sv'?'sv':'en';
}
function t($sv,$en){
    return lang()==='en'?$en:$sv;
}
function is_admin(){
    return ($_SESSION['u']['role']??'')==='admin';
}
function mfa_ok(){
    if(!empty($_SESSION['sso'])) return true;
    if(!empty($_SESSION['mfa_t'])&&time()-$_SESSION['mfa_t']<120) return true;
    try{
        $q=db()->prepare('SELECT (totp_enabled=1 AND totp_secret IS NOT NULL) OR EXISTS(SELECT 1 FROM user_passkeys p WHERE p.user_id=users.id) FROM users WHERE id=?');
        $q->execute([$_SESSION['u']['id']]);
        $ok=(bool)$q->fetchColumn();
    }catch(Throwable $e){
        return true;
    }
    if($ok) $_SESSION['mfa_t']=time();
    return $ok;
}
function need_login($admin=false){
    $sh=(int)setting('session_hours',0);
    if(!empty($_SESSION['u'])&&$sh>0){
        if(empty($_SESSION['login_t'])) $_SESSION['login_t']=time();
        elseif(time()-(int)$_SESSION['login_t']>$sh*3600){
            try{
                db()->prepare('UPDATE users SET logged_in=0 WHERE id=?')->execute([$_SESSION['u']['id']]);
            }catch(Throwable $e){}
            $_SESSION=[];
        }
    }
    // the password was changed or reset after this session was created: the session is no longer valid
    if(!empty($_SESSION['u'])&&(string)($_SESSION['sv']??'')!==(string)setting('sv_'.(int)$_SESSION['u']['id'],'')) $_SESSION=[];
    if(empty($_SESSION['u'])){
        header('Location: '.(strpos($_SERVER['SCRIPT_NAME'],'/api/')!==false?'../':'').'login.php');
        exit;
    }
    if((setting('enforce_2fa','0')==='1'||(setting('enforce_2fa_admin','0')==='1'&&is_admin()))&&!in_array(basename($_SERVER['SCRIPT_NAME']),['profile.php','passkey.php','logout.php','lang.php'],true)&&!mfa_ok()){
        if(strpos($_SERVER['SCRIPT_NAME'],'/api/')!==false){
            http_response_code(403);
            header('Content-Type: application/json');
            exit('{"error":"2fa_required"}');
        }
        header('Location: profile.php?need2fa=1');
        exit;
    }
    if($admin&&!is_admin()){
        http_response_code(403);
        exit(t('Endast admin','Admins only'));
    }
}
function need_write(){
    if(!is_admin()){
        http_response_code(403);
        exit(t('Du har bara läsbehörighet.','You have read-only access.'));
    }
}
function csrf(){
    return $_SESSION['t']??=bin2hex(random_bytes(16));
}
function csrf_field(){
    return '<input type="hidden" name="t" value="'.csrf().'">';
}
function csrf_check(){
    if($_SERVER['REQUEST_METHOD']==='POST' && !hash_equals(csrf(),$_POST['t']??'')){
        http_response_code(400);
        exit(empty($_COOKIE[session_name()])?'CSRF – '.t('webbläsaren skickade ingen sessionskaka. Öppna sidan via samma adress (http/https) som servern använder, och tillåt cookies.','the browser sent no session cookie. Open the page using the same address (http/https) the server uses, and allow cookies.'):'CSRF – '.t('sidan har gått ut. Ladda om sidan och försök igen.','the page has expired. Reload the page and try again.'));
    }
}
function flash(){
    if(!empty($_SESSION['flash'])){
        echo '<p class="card flash">'.h($_SESSION['flash']).'</p>';
        unset($_SESSION['flash']);
    }
}
function top($t){
    if(function_exists('app_tz_sync')) app_tz_sync();
    $l=lang();
    echo '<!doctype html><html lang="'.$l.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive,nosnippet,noimageindex"><title>'.h($t).' – VM Monitor</title><link rel="manifest" href="manifest.webmanifest"><link rel="icon" type="image/png" sizes="180x180" href="assets/apple-touch-icon.png"><link rel="icon" type="image/png" sizes="192x192" href="assets/icon-192.png?v='.VMMON_VERSION.'"><link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-32.png?v='.VMMON_VERSION.'"><link rel="icon" type="image/svg+xml" sizes="any" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27 fill=%27none%27 stroke=%27%2360a5fa%27 stroke-width=%272.2%27 stroke-linecap=%27round%27 stroke-linejoin=%27round%27%3E%3Crect x=%272%27 y=%273%27 width=%2720%27 height=%2714%27 rx=%272%27/%3E%3Cpath d=%27M6 11h3l2-3 3 5 2-2h2M8 21h8%27/%3E%3C/svg%3E"><link rel="shortcut icon" href="favicon.ico?v='.VMMON_VERSION.'"><link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon.png"><meta name="theme-color" content="#0d1017"><meta name="apple-mobile-web-app-status-bar-style" content="black"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="VM Monitor"><link rel="stylesheet" href="assets/style.css?v='.VMMON_VERSION.'">'.(function_exists('theme_link')?theme_link():'').'<script nonce="'.CSPN.'">const LANG="'.$l.'";</script><script src="assets/jquery-3.6.1.min.js"></script></head><body>';
    if(!empty($_SESSION['u'])) echo '<nav><button type="button" class="nb" aria-label="Menu" aria-expanded="false" onclick="var n=this.parentNode;n.classList.toggle(\'open\');this.setAttribute(\'aria-expanded\',n.classList.contains(\'open\'))">☰</button><div class="nvm"><a href="index.php">Dashboard</a><a href="servers.php">'.t('Servrar','Servers').'</a><a href="network.php">'.t('Nätverk','Network').'</a><a href="wifi.php">Wi-Fi</a><a href="flows.php">'.t('Flöden','Flows').'</a><a href="hosts.php">'.t('Virtualisering','Virtualization').'</a><a href="storage.php">'.t('Lagring','Storage').'</a><a href="bmc.php">BMC</a><a href="services.php">'.t('Tjänster','Services').'</a><a href="netmap.php">'.t('Karta','Map').'</a><span class="sp"></span><div class="bh" data-t="'.csrf().'"><button type="button" class="bb" aria-label="'.t('Larm','Alarms').'" aria-haspopup="true" aria-expanded="false" title="'.t('Pågående larm','Ongoing alarms').'"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg><span class="bn" hidden>0</span></button><div class="bp" hidden></div></div><script src="assets/bell.js?v='.VMMON_VERSION.'"></script><div class="vh"><button type="button" class="qb" aria-label="VM Monitor" aria-haspopup="true" title="VM Monitor" onclick="var p=this.nextElementSibling;p.hidden=!p.hidden"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M6 11h3l2-3 3 5 2-2h2M8 21h8"/></svg></button><div class="vhp" hidden><a href="alerts.php">'.t('Larmregler','Alert rules').'</a><a href="history.php">'.t('Historik','History').'</a><a href="fwblocks.php">FW blocks</a>'.(is_admin()?'<a href="pollers.php">Pollers</a><a href="settings.php">'.t('Konfiguration','Configuration').'</a>':'').'<div class="vv"><b>VM Monitor</b> <span>'.VMMON_VERSION.'</span></div></div></div><div class="vh"><button type="button" class="qb" aria-label="'.h($_SESSION['u']['username']).'" aria-haspopup="true" title="'.h($_SESSION['u']['username']).'" onclick="var p=this.nextElementSibling;p.hidden=!p.hidden"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/></svg></button><div class="vhp" hidden><a href="profile.php">'.t('Profil','Profile').'</a><a href="logout.php">'.t('Logga ut','Log out').'</a></div></div><script nonce="'.CSPN.'">document.addEventListener("click",function(e){var h=e.target.closest(".vh");document.querySelectorAll(".vhp").forEach(function(q){if(!q.hidden&&q.parentNode!==h)q.hidden=true})})</script></div></nav>';
    echo '<main>';
    if(!empty($_SESSION['u'])&&function_exists('is_admin')&&is_admin()&&setting('integ_notified','')!=='') echo '<p class="card flash badt">⚠ '.h(t('Filkontrollen har hittat filer som avviker från releasen.','The file check found files that differ from the release.')).' <a href="update.php#integ">'.h(t('Visa','Show')).'</a></p>';
}
function df_fmt(){
    $f=setting('date_fmt','Y-m-d');
    return in_array($f,['Y-m-d','m/d/Y','d/m/Y','d.m.Y'],true)?$f:'Y-m-d';
}
function bottom(){
    echo '<script nonce="'.CSPN.'">window.H24='.(setting('use24h','1')==='0'?'false':'true').';</script><script src="assets/dt24.js"></script><script src="assets/pwa.js?v='.VMMON_VERSION.'"></script><script src="assets/ptr.js?v='.VMMON_VERSION.'"></script><script src="assets/ib.js?v='.VMMON_VERSION.'"></script><script nonce="'.CSPN.'">window.H24='.(setting('use24h','1')==='0'?'false':'true').';window.DF="'.h(df_fmt()).'";(function(){if(H24&&DF==="Y-m-d")return;var R=/(\\d{4})-(\\d{2})-(\\d{2})(?:[ T](\\d{2}):(\\d{2})(?::(\\d{2}))?(?![\\d:]| ?[AP]M))?(?!\\d)/g,B={SCRIPT:1,STYLE:1,TEXTAREA:1};function cv(s){return s.replace(R,function(m,y,mo,d,h,mi,se){var ds=DF==="m/d/Y"?mo+"/"+d+"/"+y:DF==="d/m/Y"?d+"/"+mo+"/"+y:DF==="d.m.Y"?d+"."+mo+"."+y:y+"-"+mo+"-"+d;if(h===undefined)return ds;if(H24)return ds+" "+h+":"+mi+(se!==undefined?":"+se:"");h=+h;var ap=h>=12?"PM":"AM";h=h%12||12;return ds+" "+h+":"+mi+(se!==undefined?":"+se:"")+" "+ap})}function run(n){var w=document.createTreeWalker(n,NodeFilter.SHOW_TEXT,null),x,a=[];while(x=w.nextNode()){if(B[x.parentNode.nodeName])continue;R.lastIndex=0;if(R.test(x.nodeValue))a.push(x)}R.lastIndex=0;a.forEach(function(t){t.nodeValue=cv(t.nodeValue)})}var busy=0,tm;function go(){busy=1;run(document.body);busy=0}go();new MutationObserver(function(){if(busy)return;clearTimeout(tm);tm=setTimeout(go,60)}).observe(document.body,{childList:true,subtree:true,characterData:true})})();</script><script nonce="'.CSPN.'">document.addEventListener("click",function(e){var r=e.target.closest&&e.target.closest("tr[data-href]");if(!r||e.target.closest("a,button,form,input,select,textarea,label"))return;if(e.ctrlKey||e.metaKey)window.open(r.getAttribute("data-href"));else location.href=r.getAttribute("data-href")})</script><script nonce="'.CSPN.'">(function(){var k="vmmon_scroll:"+location.pathname,px=Math.round(innerWidth/2),py=Math.round(innerHeight/3),S=sessionStorage;function mv(e){px=e.clientX;py=e.clientY}document.addEventListener("mousemove",mv,true);document.addEventListener("click",mv,true);
function place(f,x,y){[].forEach.call(document.querySelectorAll("body>.flash[data-toast]"),function(e){e.remove()});f.setAttribute("data-toast","1");document.body.appendChild(f);var st=f.style;st.cssText="position:fixed;z-index:9999;margin:0;max-width:min(420px,calc(100vw - 24px));box-shadow:0 8px 24px rgba(0,0,0,.5);cursor:pointer;transition:opacity .4s;left:0;top:0";var w=f.offsetWidth,h=f.offsetHeight;st.left=Math.max(8,Math.min(x+14,innerWidth-w-8))+"px";st.top=Math.max(8,Math.min(y+16,innerHeight-h-8))+"px";var hide=function(){st.opacity=0;setTimeout(function(){f.remove()},400)};f.onclick=hide;setTimeout(hide,4500)}
var o=null,pt=null;try{var v=S.getItem(k);if(v){S.removeItem(k);o=JSON.parse(v);if(Date.now()-o.t>15000)o=null}v=S.getItem("vmmon_pt");if(v){S.removeItem("vmmon_pt");pt=JSON.parse(v);if(Date.now()-pt.t>15000)pt=null}}catch(e){}
if(o){try{history.scrollRestoration="manual"}catch(e){}var n=0,go=function(){window.scrollTo(0,o.y);if(++n<30&&Math.abs(window.scrollY-o.y)>2)setTimeout(go,100)};go();window.addEventListener("load",go)}
var f0=document.querySelector("main .flash");if(f0)place(f0,pt?pt.x:px,pt?pt.y:py);
var WL=["toggle_node","toggle_sensor","toggle_if","toggle_vm","toggle_st","toggle_disk","toggle_hide","toggle_enabled","toggle_dash","test_check"];
function sig(f){var a=[];[].forEach.call(f.querySelectorAll("input[type=hidden]"),function(i){if(i.name!=="t")a.push(i.name+"="+i.value)});return a.join("&")}
document.addEventListener("submit",function(e){var m=e.target;if(!m||String(m.method).toLowerCase()!=="post")return;var ai=m.querySelector("input[name=a]"),tr=m.closest("tr");
if(ai&&tr&&WL.indexOf(ai.value)>=0&&window.fetch&&window.DOMParser){e.preventDefault();var sg=sig(m),bt=e.submitter,x=px,y=py;if(bt)bt.disabled=true;
fetch(m.action||location.href,{method:"POST",body:new FormData(m),credentials:"same-origin"}).then(function(r){return r.text()}).then(function(h){var d=new DOMParser().parseFromString(h,"text/html"),nf=null;[].forEach.call(d.querySelectorAll("main form"),function(q){if(!nf&&sig(q)===sg)nf=q});var nt=nf&&nf.closest("tr");if(!nt){location.reload();return}var tb=tr.closest("table"),nn=document.importNode(nt,true);tr.replaceWith(nn);if(tb&&tb._tcRow&&!tb._tcRow(tr,nn)){location.reload();return}var fl=d.querySelector("main .flash");if(fl)place(document.importNode(fl,true),x,y)}).catch(function(){location.reload()});return}
try{S.setItem(k,JSON.stringify({y:window.scrollY,t:Date.now()}));S.setItem("vmmon_pt",JSON.stringify({x:px,y:py,t:Date.now()}))}catch(x){}},true)})()</script><script src="assets/dlg.js?v='.VMMON_VERSION.'"></script><script src="assets/tcols.js?v='.VMMON_VERSION.'"></script><script src="assets/tsort.js?v='.VMMON_VERSION.'"></script></main></body></html>';
}
