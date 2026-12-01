<?php
require 'config.php';
require 'lib.php';
need_login();
track_user();
top('Dashboard');
$gp=setting('alerts_paused_until','');
if($gp!==''&&db()->query('SELECT '.db()->quote($gp).'>NOW()')->fetchColumn()) echo '<p class="card flash badt">🔧 '.(substr($gp,0,4)==='9999'?t('Alla larm är pausade tills vidare','All alerts are paused indefinitely'):t('Alla larm är pausade till ','All alerts are paused until ').h($gp)).' – <a href="alerts.php">'.t('Hantera','Manage').'</a></p>';
?>
<div id="sum" class="sum"></div><div id="grid" class="grid" data-t="<?= csrf() ?>"></div>
<?php
$th=[];
foreach(['cpu','mem','disk'] as $k){
    $n=(int)setting("thr_{$k}_n",75);
    $th[$k]=['n'=>$n,'w'=>max((int)setting("thr_{$k}_w",85),$n+1)];
}
$n=(int)setting('thr_ms_n',200);
$th['ms']=['n'=>$n,'w'=>max((int)setting('thr_ms_w',500),$n+1)];
$th['cert']=['c'=>max(1,(int)setting('thr_cert_c',14)),'w'=>max(2,(int)setting('thr_cert_w',30))];
?><script nonce="<?= CSPN ?>">window.TH=<?= json_encode($th) ?>;window.ICONS=<?= json_encode(array_map(fn($f)=>basename($f,'.svg'),glob(__DIR__.'/assets/icons/*.svg')?:[])) ?>;window.PREF=<?php
$pf=['sort'=>'layout','view'=>'normal','db'=>0,'lay'=>lay_n()];
try{
    $q=db()->prepare('SELECT dash_sort,dash_view FROM users WHERE id=?');
    $q->execute([$_SESSION['u']['id']]);
    if($r=$q->fetch()){
        $pf=['sort'=>$r['dash_sort']==='crit'?'crit':'layout','view'=>$r['dash_view']==='compact'?'compact':'normal','db'=>1,'lay'=>lay_n()];
    }
}catch(Throwable $e){}
echo json_encode($pf);
?>;window.ADMIN=<?= is_admin()?'true':'false' ?>;<?php [$sndOn,$sndTy]=snd_effective(); ?>window.SOUND=<?= $sndOn?'true':'false' ?>;window.SNDTYPE=<?= json_encode($sndTy) ?>;window.HOV={cpu:<?= setting('hover_cpu','1')==='0'?0:1 ?>,mem:<?= setting('hover_mem','1')==='0'?0:1 ?>,disk:<?= setting('hover_disk','1')==='0'?0:1 ?>,dk:<?= setting('hover_dk','1')==='0'?0:1 ?>,card:<?= setting('hover_card','1')==='0'?0:1 ?>,hos:<?= setting('cmp_hide_os','0')==='1'?1:0 ?>,hvm:<?= setting('cmp_hide_vm','0')==='1'?1:0 ?>,usg:<?= setting('cmp_usage','0')==='1'?1:0 ?>,nob:<?= setting('cmp_border','1')==='0'?1:0 ?>};</script>
<script src="assets/chart.js"></script><script src="assets/sounds.js"></script><script src="assets/app.js"></script>
<?php bottom();
