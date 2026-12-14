<?php if(!defined('VMMON_VERSION')){http_response_code(404);exit;} require_once __DIR__.'/recv_lib.php';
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
