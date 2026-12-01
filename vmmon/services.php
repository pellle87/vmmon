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
$sid=services_server_id();
$cat=catalog(true);
function parse_svc($cat){
    $src=$_POST['source']??'';
    $kind=$t=$p='';
    if($src==='tcp'){
        $kind=$_POST['t_kind']??'';
        $t=trim($_POST['t_target']??'');
        $p=preg_replace('/\D/','',$_POST['t_port']??'');
    }
    elseif($src==='url'){
        $kind=$_POST['u_kind']??'';
        $t=trim($_POST['u_target']??'');
        $p=trim($_POST['u_param']??'');
    }
    else return null;
    $e=$cat[$src][$kind]??null;
    if(!$e||$t===''||($kind==='contains'&&$p==='')||($kind==='custom'&&$p==='')) return null;
    $iv=iv_post();
    if($iv!==null&&(int)$iv===(int)setting($src==='tcp'?'int_tcp':'int_url',$src==='tcp'?30:60)) $iv=null;
    $mu=isset($_POST['mon_up'])?1:0;
    $mm=isset($_POST['mon_ms'])?1:0;
    if(!$mu&&!$mm) $mu=1;
    return [$src,$kind,$t,$p,trim($_POST['label']??'')?:($src==='url'?(parse_url($t,PHP_URL_HOST)?:$t):$t),$iv,$mu,$mm];
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    if(server_box_post($sid)){
        header('Location: services.php');
        exit;
    }
    $cid=(int)($_POST['cid']??0);
    $bad=t('Fyll i alla obligatoriska fält (domän/IP eller URL).','Fill in all required fields (domain/IP or URL).');
    if($a==='add_check'){
        if($x=parse_svc($cat)) db()->prepare('INSERT INTO server_checks(server_id,source,kind,target,param,label,interval_sec,mon_up,mon_ms) VALUES(?,?,?,?,?,?,?,?,?)')->execute(array_merge([$sid],$x));
        else $_SESSION['flash']=$bad;
    }
    if($a==='edit_check'){
        if($x=parse_svc($cat)){
            db()->prepare('UPDATE server_checks SET source=?,kind=?,target=?,param=?,label=?,interval_sec=?,mon_up=?,mon_ms=?,last_status=NULL,last_detail=NULL,last_value=NULL,last_data=NULL,last_check=NULL WHERE id=? AND server_id=?')->execute(array_merge($x,[$cid,$sid]));
            $_SESSION['flash']=t('Ändringarna sparades.','Changes saved.');
        } else {
            $_SESSION['flash']=$bad;
            header("Location: services.php?edit=$cid");
            exit;
        }
    }
    if($a==='test_check'){
        $q=db()->prepare('SELECT c.*,c.target AS host FROM server_checks c WHERE c.id=? AND c.server_id=?');
        $q->execute([$cid,$sid]);
        if($c=$q->fetch()){
            $r=exec_check($c);
            store_result($c,$r);
            $_SESSION['flash']=($r[0]?'✔ ':'✖ ').$c['label'].': '.$r[1];
        }
    }
    if($a==='toggle_enabled') db()->prepare('UPDATE server_checks SET enabled=1-enabled,last_check=IF(enabled=1,NULL,last_check) WHERE id=? AND server_id=?')->execute([$cid,$sid]);
    if($a==='toggle_hide') db()->prepare('UPDATE server_checks SET hidden=1-hidden WHERE id=? AND server_id=?')->execute([$cid,$sid]);
    if($a==='del_check'){
        purge_targets([],[$cid]);
    }
    if($a==='del_check') db()->prepare('DELETE FROM server_checks WHERE id=? AND server_id=?')->execute([$cid,$sid]);
    header('Location: services.php');
    exit;
}
$ed=null;
if(isset($_GET['edit'])&&is_admin()){
    $q=db()->prepare('SELECT * FROM server_checks WHERE id=? AND server_id=?');
    $q->execute([(int)$_GET['edit'],$sid]);
    $ed=$q->fetch()?:null;
}
$cs=db()->query("SELECT * FROM server_checks WHERE server_id=$sid ORDER BY ".chk_ord())->fetchAll();
$up=[];
foreach(db()->query("SELECT check_id,SUM(IF(hr>=NOW()-INTERVAL 1 DAY,up,0)) u1,SUM(IF(hr>=NOW()-INTERVAL 1 DAY,total,0)) t1,SUM(IF(hr>=NOW()-INTERVAL 7 DAY,up,0)) u7,SUM(IF(hr>=NOW()-INTERVAL 7 DAY,total,0)) t7,SUM(IF(hr>=NOW()-INTERVAL 30 DAY,up,0)) u30,SUM(IF(hr>=NOW()-INTERVAL 30 DAY,total,0)) t30,SUM(up) ua,SUM(total) ta FROM check_hist WHERE check_id IN (SELECT id FROM server_checks WHERE server_id=$sid) GROUP BY check_id") as $r) $up[$r['check_id']]=$r;
$defs=['tcp'=>(int)setting('int_tcp',30),'url'=>(int)setting('int_url',60)];
$sel=$ed['source']??'tcp';
$lab=$ed?h($ed['label']):'';
top(t('Tjänster','Services'));
flash();
?>
<?php $svrow=db()->query('SELECT * FROM servers WHERE id='.(int)$sid)->fetch(); ?><h2><?= dev_icon_html($svrow) ?><?= t('Tjänster','Services') ?></h2>
<?php server_box(db()->query('SELECT * FROM servers WHERE id='.(int)$sid)->fetch()); ?>
<h3><?= $ed?t('Ändra kontroll: ','Edit check: ').h($ed['label']):t('Lägg till kontroll','Add check') ?></h3>
<?php if(is_admin()): ?><form method="post" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="<?= $ed?'edit_check':'add_check' ?>"><?php if($ed) echo '<input type="hidden" name="cid" value="'.$ed['id'].'">'; ?>
<select name="source" id="src"><option value="tcp"<?= $sel==='tcp'?' selected':'' ?>>TCP</option><option value="url"<?= $sel==='url'?' selected':'' ?>>URL</option></select>
<span class="fg" data-s="tcp"><?= ksel('t_kind','',$cat['tcp'],$ed&&$sel==='tcp'?$ed['kind']:'') ?><input name="t_target" size="30" value="<?= ev($ed,'tcp','target') ?>" placeholder="<?= t('Domän eller IP','Domain or IP') ?>"><input name="t_port" size="16" value="<?= ev($ed,'tcp','param') ?>" placeholder="<?= t('Port (valfritt)','Port (optional)') ?>"><input name="label" value="<?= $lab ?>" placeholder="<?= t('Visningsnamn (valfritt)','Display name (optional)') ?>"><span class="chk-g"><label class="chk"><input type="checkbox" name="mon_up" value="1"<?= (!$ed||!empty($ed['mon_up']))?' checked':'' ?>> <?= t('Upp/ner','Up/down') ?></label><label class="chk"><input type="checkbox" name="mon_ms" value="1"<?= ($ed&&!empty($ed['mon_ms']))?' checked':'' ?>> <?= t('Svarstid (ms)','Response (ms)') ?></label><?php
$ms_n=(int)setting('thr_ms_n',200);
$ms_w=max((int)setting('thr_ms_w',500),$ms_n+1);
?><button type="button" class="ib" data-i="<?= h(t("Mäter hur lång tid kontrollen tar att svara och sparar svarstiden för grafen. Kortet blir gult (varning) om svarstiden överstiger $ms_n ms och rött (kritisk) över $ms_w ms – gränserna ställs in under Konfiguration > Inställningar > Dashboardinställningar (reglaget Svarstid). Gäller bara när kontrollen är uppe.","Measures how long the check takes to respond and stores it for the graph. The card turns yellow (warning) when the response time exceeds $ms_n ms and red (critical) above $ms_w ms – set the limits under Configuration > Settings > Dashboard settings (the Response time slider). Only applies while the check is up.")) ?>" aria-label="info">i</button></span></span>
<span class="fg" data-s="url"><?= ksel('u_kind','u_target',$cat['url'],$ed&&$sel==='url'?$ed['kind']:'') ?><input name="u_target" id="u_target" size="34" value="<?= ev($ed,'url','target') ?>" placeholder="https://exempel.se"><input name="u_param" size="26" value="<?= ev($ed,'url','param') ?>" placeholder="<?= t('Sökt text (bara för ”innehåller text”)','Search text (only for “contains text”)') ?>"><input name="label" value="<?= $lab ?>" placeholder="<?= t('Visningsnamn (valfritt)','Display name (optional)') ?>"><span class="chk-g"><label class="chk"><input type="checkbox" name="mon_up" value="1"<?= (!$ed||!empty($ed['mon_up']))?' checked':'' ?>> <?= t('Upp/ner','Up/down') ?></label><label class="chk"><input type="checkbox" name="mon_ms" value="1"<?= ($ed&&!empty($ed['mon_ms']))?' checked':'' ?>> <?= t('Svarstid (ms)','Response (ms)') ?></label><?php
$ms_n=(int)setting('thr_ms_n',200);
$ms_w=max((int)setting('thr_ms_w',500),$ms_n+1);
?><button type="button" class="ib" data-i="<?= h(t("Mäter hur lång tid kontrollen tar att svara och sparar svarstiden för grafen. Kortet blir gult (varning) om svarstiden överstiger $ms_n ms och rött (kritisk) över $ms_w ms – gränserna ställs in under Konfiguration > Inställningar > Dashboardinställningar (reglaget Svarstid). Gäller bara när kontrollen är uppe.","Measures how long the check takes to respond and stores it for the graph. The card turns yellow (warning) when the response time exceeds $ms_n ms and red (critical) above $ms_w ms – set the limits under Configuration > Settings > Dashboard settings (the Response time slider). Only applies while the check is up.")) ?>" aria-label="info">i</button></span></span>
<?= iv_field($ed?$ed['interval_sec']:null) ?>
<button class="btn"><?= $ed?t('Spara ändringar','Save changes'):t('Lägg till','Add') ?></button><?php if($ed) echo '<a class="btn danger" href="services.php">'.t('Avbryt','Cancel').'</a>'; ?></form>
<script nonce="<?= CSPN ?>">
(function () {
    var s = document.getElementById('src'),
        g = [].slice.call(document.querySelectorAll('.fg'));
    function f() {
        g.forEach(function (x) {
            var on = x.getAttribute('data-s') === s.value;
            x.style.display = on ? 'contents' : 'none';
            [].forEach.call(x.querySelectorAll('input,select'), function (i) {
                i.disabled = !on;
            });
        });
    }
    function fv() {
        var on = s.value,
            tk2 = document.querySelector('select[name=t_kind]'),
            uk2 = document.querySelector('select[name=u_kind]');
        function sh(el, v) {
            if (!el) return;
            el.style.display = v ? '' : 'none';
            el.disabled = !v;
        }
        var tp = document.querySelector('input[name=t_port]'),
            up = document.querySelector('input[name=u_param]');
        sh(tp, on === 'tcp' && tk2 && tk2.value !== 'ping');
        sh(up, on === 'url' && uk2 && uk2.value === 'contains');
        [].forEach.call(document.querySelectorAll('.fg'), function (g) {
            if (g.getAttribute('data-s') !== on) return;
            var m = g.querySelector('input[name=mon_ms]');
            if (!m) return;
            var hide = on === 'url' && uk2 && uk2.value === 'ssl',
                l = m.closest('label'),
                i = l && l.nextElementSibling;
            if (l) l.style.display = hide ? 'none' : '';
            if (i && i.classList.contains('ib')) i.style.display = hide ? 'none' : '';
            m.disabled = hide;
            if (hide) m.checked = false;
        });
    }
    s.onchange = function () {
        f();
        fv();
    };
    f();
    fv();
    [].forEach.call(document.querySelectorAll('select.ks'), function (x) {
        x.addEventListener('change', fv);
    });
    var P = <?= json_encode(array_map(fn($d)=>$d[1],tcp_defs())) ?>,
        D = <?= json_encode($defs) ?>,
        iv = document.querySelector('input[name=iv]'),
        iu = document.querySelector('select[name=iv_u]'),
        pt = document.querySelector('input[name=t_port]'),
        tk = document.querySelector('select[name=t_kind]'),
        uk = document.querySelector('select[name=u_kind]'),
        touched = !!(iv && iv.value);
    if (iv)
        iv.addEventListener('input', function () {
            touched = true;
        });
    function fi() {
        if (!iv || touched) return;
        var n = D[s.value] || 60;
        if (n % 3600 === 0) {
            iv.value = n / 3600;
            iu.value = 'h';
        } else if (n % 60 === 0) {
            iv.value = n / 60;
            iu.value = 'm';
        } else {
            iv.value = n;
            iu.value = 's';
        }
    }
    function fp() {
        if (!pt || !tk) return;
        pt.value = P[tk.value] || '';
    }
    if (tk)
        tk.addEventListener('change', function () {
            fp();
            fi();
        });
    if (uk) uk.addEventListener('change', fi);
    s.addEventListener('change', fi);
    <?php if(!$ed): ?> fp();
    fi(); <?php endif; ?>

})();
</script><?php endif; ?>
<table class="card svt" id="chk-tbl" data-sid="<?= (int)$sid ?>"<?= tc_attr('services') ?>><tr><th data-k="name"><?= t('Namn','Name') ?></th><th data-k="type"><?= t('Typ','Type') ?></th><th data-k="target"><?= t('Mål','Target') ?></th><th data-k="iv"><?= t('Intervall','Interval') ?></th><th data-k="status" data-l="<?= h(t('Status / felmeddelande','Status / error')) ?>"><?= t('Status / felmeddelande','Status / error') ?></th><th data-k="u1">Uptime 24h</th><th data-k="u7">7 <?= t('d','d') ?></th><th data-k="u30">30 <?= t('d','d') ?></th><th data-k="ut"><?= t('Totalt','Total') ?></th><?= tc_th('lchk',t('Senast kontrollerad','Last checked')) ?><?= tc_th('ms',t('Svarstid (senast)','Response (last)')) ?><?= tc_th('msw',t('Svarstidsvarning','Response warning')) ?><?= tc_th('src',t('Källa','Source')) ?><?= tc_th('vis',t('Visas på dash','Shown on dash')) ?><?= tc_th('en',t('Aktiv','Enabled')) ?><?= tc_th('grp',t('Grupper','Groups')) ?><?= dg_ths() ?><th></th></tr>
<?php
foreach($cs as $c): $u=$up[$c['id']]??null;
$iv=$c['interval_sec']?:max(10,$defs[$c['source']]??60);
$hd=!empty($c['hidden']);
$en=($c['enabled']??1)!=0;
?>
<tr class="svr <?= chk_row_cls($c) ?>" data-id="<?= (int)$c['id'] ?>" data-cid="<?= (int)$c['id'] ?>" data-n="<?= h($c['label']) ?>"><td><?= chk_grip() ?><?= h($c['label']) ?><?= $hd?' <small>('.t('dold','hidden').')</small>':'' ?><?= $en?'':' <small>('.t('inaktiverad','disabled').')</small>' ?></td><td><?= h($cat[$c['source']][$c['kind']][0]??$c['kind']) ?><br><small><?= !empty($c['mon_up'])?t('upp/ner','up/down'):'' ?><?= !empty($c['mon_up'])&&!empty($c['mon_ms'])?' + ':'' ?><?= !empty($c['mon_ms'])?t('svarstid','response time'):'' ?></small></td><td class="det"><?= h($c['target'].($c['param']?($c['source']==='tcp'?':':' / ').$c['param']:'')) ?></td>
<td><?= fmt_iv($iv) ?><?= $c['interval_sec']?' <small>('.t('egen','custom').')</small>':'' ?></td>
<td class="det <?= $c['last_status']==='up'?'okt':($c['last_status']?'badt':'') ?>"><?= h($c['last_status']?($c['last_status'].' – '.$c['last_detail']):t('väntar på första kontrollen','waiting for first check')) ?></td>
<td><?= $u?pct($u['u1'],$u['t1']):'–' ?></td><td><?= $u?pct($u['u7'],$u['t7']):'–' ?></td><td><?= $u?pct($u['u30'],$u['t30']):'–' ?></td><td><?= $u?pct($u['ua'],$u['ta']):'–' ?></td>
<?php
$msv=$c['last_status']==='up'?ms_of_detail($c['last_detail']):null;
echo tc_td($c['last_check']??null),tc_td($msv!==null?round($msv).' ms':null,$msv),tc_td(!empty($c['mon_ms'])?t('Ja','Yes'):t('Nej','No')),tc_td($c['source']),tc_td($hd?t('Nej','No'):t('Ja','Yes')),tc_td($en?t('Ja','Yes'):t('Nej','No'));
?>
<?= dg_td($c['server_id']) ?><?= dg_tds($c['server_id']) ?><td class="inline"><?php if(is_admin()): ?><?= fbtn('test_check',$c['id'],t('Testa nu','Test now')) ?><?= fbtn('toggle_enabled',$c['id'],$en?t('Inaktivera','Disable'):t('Aktivera','Enable'),$en?'warn':'go') ?><a class="btn sm" href="services.php?edit=<?= $c['id'] ?>"><?= t('Ändra','Edit') ?></a><?= fbtn('toggle_hide',$c['id'],$hd?t('Visa på dash','Show on dash'):t('Dölj från dash','Hide on dash'),$hd?'':'danger') ?><?= fbtn('del_check',$c['id'],t('Ta bort','Delete'),'danger',t('Ta bort kontrollen?','Delete this check?')) ?><?php endif; ?></td></tr>
<?php endforeach; ?></table>
<?php if(is_admin()) echo '<script src="assets/chkorder.js"></script>'; ?>
<p class="mut"><?= t('Klicka på en rad för att visa svarstid (ms) över tid.','Click a row to show response time (ms) over time.') ?></p>
<script src="assets/chart.js"></script>
<script src="assets/msgraph.js"></script>
<?php bottom();
