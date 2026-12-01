<?php require_once __DIR__.'/recv_lib.php';
$ron=time()-(int)setting('recv_beat',0)<40;
$ri=json_decode((string)setting('recv_info',''),true)?:[];
$tp=(int)setting('trap_port',162);
$sp=(int)setting('syslog_port',514);
$v3=json_decode(secret('trap_v3'),true)?:[];
$rh=parse_url(base_url(),PHP_URL_HOST)?:'MONITOR-IP';
$SVN=sev_names();
$cn=$ri['cnt']??[];
?>
<?php if(!extension_loaded('openssl')): ?><p class="card badt"><?= t('PHP-tillägget openssl saknas, så SNMPv3-traps med kryptering kan inte tas emot.','The PHP openssl extension is missing, so encrypted SNMPv3 traps cannot be received.') ?></p><?php endif; ?>
<p data-live class="card <?= $ron?'okt':'badt' ?>"><?php if($ron): ?>● <?= t('Mottagaren körs','The receiver is running') ?> (<?= ($ri['trap']??0)?'trap UDP '.(int)$ri['trap']:t('trap avstängd','traps off') ?>, <?= ($ri['syslog']??0)?'syslog UDP '.(int)$ri['syslog']:t('syslog avstängd','syslog off') ?><?= !empty($ri['tcp'])?', syslog TCP '.(int)$ri['tcp'].' ('.(int)($ri['tcpc']??0).' '.t('anslutningar','connections').')':'' ?>)<?php if($cn): ?> – <?= (int)($cn['trap']??0) ?> traps, <?= (int)($cn['syslog']??0) ?> syslog <?= t('sedan start','since start') ?><?= !empty($cn['drop'])?', '.(int)$cn['drop'].' '.t('släppta (för många)','dropped (too many)'):'' ?><?= !empty($cn['ignored'])?', '.(int)$cn['ignored'].' '.t('filtrerade','filtered'):'' ?><?= !empty($cn['bad'])?', '.(int)$cn['bad'].' '.t('ej godkända','rejected'):'' ?><?php endif; ?><?php if(!empty($ri['err'])): ?><br><span class="badt"><?= h($ri['err']) ?></span><?php endif; ?>
<?php else: ?>○ <?= t('Mottagaren körs inte. Installera och starta tjänsten (en gång):','The receiver is not running. Install and start the service (once):') ?><br><code>sudo cp <?= h(__DIR__) ?>/vmmon-recv.service /etc/systemd/system/ &amp;&amp; sudo systemctl daemon-reload &amp;&amp; sudo systemctl enable --now vmmon-recv</code><br><small class="mut"><?= t('Filen vmmon-recv.service följer med i zip-filen; justera User= och sökvägarna om din installation avviker. Installationsskriptet gör detta automatiskt för nya installationer.','The file vmmon-recv.service is included in the zip file; adjust User= and the paths if your installation differs. The install script does this automatically for new installations.') ?></small><?php endif; ?></p>
