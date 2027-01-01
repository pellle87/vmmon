<?php
require 'config.php';
require 'lib.php';
need_login();
track_user();
csrf_check();
$pdo = db();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_admin()) {
        http_response_code(403);
        exit(t('Du har bara läsbehörighet.', 'You have read-only access.'));
    }
    $act = $_POST['a'] ?? '';
    if ($act === 'unifi_save') {
        set_setting('unifi_on', !empty($_POST['on']) ? '1' : '0');
        set_setting('unifi_url', mb_substr(trim((string)($_POST['url'] ?? '')), 0, 120));
        set_setting('unifi_site', mb_substr(trim((string)($_POST['site'] ?? '')) ?: 'default', 0, 40));
        set_setting('unifi_verify', !empty($_POST['verify']) ? '1' : '0');
        set_setting('unifi_user', mb_substr(trim((string)($_POST['user'] ?? '')), 0, 80));
        if (trim((string)($_POST['key'] ?? '')) !== '') {
            set_secret('unifi_key', trim((string)$_POST['key']));
        }
        if ((string)($_POST['pass'] ?? '') !== '') {
            set_secret('unifi_pass', (string)$_POST['pass']);
        }
        if (!empty($_POST['clear_key'])) {
            set_setting('unifi_key', '');
        }
        if (!empty($_POST['clear_pass'])) {
            set_setting('unifi_pass', '');
        }
        applog('info', 'config', 'UniFi client API settings saved');
        $res = wf_unifi_auto(true);
        $_SESSION['flash'] = $res === null
            ? t('Sparat.', 'Saved.')
            : ($res['err'] === '' ? sprintf(t('Sparat – %d trådlösa klienter lästes från kontrollern.', 'Saved – read %d wireless clients from the controller.'), count($res['cl'])) : t('Sparat, men kontrollern gav fel: ', 'Saved, but the controller gave an error: ') . $res['err']);
    }
    header('Location: wifi.php');
    exit;
}

function wf_bytes($b)
{
    if ($b === null) {
        return '–';
    }
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $b = (float)$b;
    while ($b >= 1024 && $i < 4) {
        $b /= 1024;
        $i++;
    }
    return round($b, $i ? 1 : 0) . ' ' . $u[$i];
}

// Data from every network device that reports wireless information.
$devs = [];
$ssids = [];
$clients = [];
$total = 0;
foreach ($pdo->query("SELECT id,name,nw_data,nw_status FROM servers WHERE nw_type IS NOT NULL AND nw_type<>'' AND enabled=1 ORDER BY name")->fetchAll() as $s) {
    $d = json_decode((string)$s['nw_data'], true);
    if (!is_array($d) || empty($d['wifi']) || !isset($d['wifi']['clients'])) {
        continue;
    }
    $w = $d['wifi'];
    $devs[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'c' => (int)$w['clients'], 'drv' => (string)($w['drv'] ?? ''), 'up' => $s['nw_status'] === 'up', 'cl' => !empty($w['cl'])];
    $total += (int)$w['clients'];
    foreach ($w['ssids'] ?? [] as $x) {
        $k = (string)$x['n'] !== '' ? (string)$x['n'] : '–';
        $ssids[$k] = ($ssids[$k] ?? 0) + (int)$x['c'];
    }
    foreach ($w['cl'] ?? [] as $c) {
        $c['dev'] = $s['name'];
        $clients[] = $c;
    }
}
$uni = wf_cache_get('unifi');
$uniOn = wf_unifi_cfg() !== null;
if ($uniOn && $uni && !empty($uni['cl'])) {
    foreach ($uni['cl'] as $c) {
        $c['dev'] = 'UniFi API';
        $clients[] = $c;
    }
}
arsort($ssids);

// Highest client count in the last 24 hours per SSID (summed over devices per 5-minute bucket).
$peak = [];
try {
    $q = $pdo->query("SELECT ssid,MAX(t) m FROM (SELECT ssid,bk,SUM(c_max) t FROM wifi_hist WHERE bk>=NOW()-INTERVAL 24 HOUR GROUP BY ssid,bk) x GROUP BY ssid");
    foreach ($q->fetchAll() as $r) {
        $peak[$r['ssid']] = (int)$r['m'];
    }
} catch (Throwable $e) {
    $peak = [];
}

$filter = trim((string)($_GET['q'] ?? ''));
$shown = $clients;
if ($filter !== '') {
    $shown = array_values(array_filter($clients, function ($c) use ($filter) {
        return stripos(implode(' ', [$c['m'] ?? '', $c['ip'] ?? '', $c['n'] ?? '', $c['s'] ?? '', $c['ap'] ?? '', $c['dev'] ?? '']), $filter) !== false;
    }));
}
usort($shown, fn($a, $b) => strcmp((string)($a['s'] ?? ''), (string)($b['s'] ?? '')) ?: strcmp((string)($a['n'] ?? ''), (string)($b['n'] ?? '')));
$limit = 500;

top('Wi-Fi');
flash();
?>
<h2>Wi-Fi</h2>
<?php if (!$devs) : ?>
    <p class="card"><?= t('Ingen trådlös enhet rapporterar klienter ännu. Lägg till accesspunkter eller en trådlös kontroller under Nätverk med rollen Accesspunkt och SNMP påslaget. Stöd: UniFi, Meraki (antal), Aruba Instant, Ruckus ZoneDirector/Unleashed och Cisco AireOS.', 'No wireless device reports clients yet. Add access points or a wireless controller under Network with the role Access point and SNMP enabled. Supported: UniFi, Meraki (counts), Aruba Instant, Ruckus ZoneDirector/Unleashed and Cisco AireOS.') ?></p>
<?php else : ?>
    <div style="display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start">
    <div style="flex:1 1 420px;min-width:0">
    <table class="card"<?= tc_attr('wifi_ssid') ?>>
        <tr><th data-k="ssid" class="tx">SSID</th><th data-k="now"><?= t('Klienter nu', 'Clients now') ?></th><th data-k="peak"><?= t('Högst senaste 24 h', 'Peak last 24 h') ?></th></tr>
        <?php foreach ($ssids as $n => $c) : ?>
            <tr><td><?= h($n) ?></td><td><?= (int)$c ?></td><td><?= isset($peak[$n === '–' ? '' : $n]) ? (int)$peak[$n === '–' ? '' : $n] : '–' ?></td></tr>
        <?php endforeach; ?>
    </table>
    <p class="mut"><?= t('Totalt', 'Total') ?>: <?= (int)$total ?> <?= t('klienter', 'clients') ?></p>
    </div>
    <div style="flex:1 1 420px;min-width:0">
    <table class="card"<?= tc_attr('wifi_dev') ?>>
        <tr><th data-k="name" class="tx"><?= t('Enhet', 'Device') ?></th><th data-k="cl"><?= t('Klienter', 'Clients') ?></th><th data-k="src"><?= t('Källa', 'Source') ?></th></tr>
        <?php foreach ($devs as $x) : ?>
            <tr class="<?= $x['up'] ? '' : 'dim' ?>" data-href="netdev.php?id=<?= $x['id'] ?>"><td><?= h($x['name']) ?></td><td><?= $x['c'] ?></td><td><?= h($x['drv'] ?: ($x['cl'] ? '' : t('bara antal', 'count only'))) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($uniOn && $uni) : ?><tr><td>UniFi API</td><td><?= count($uni['cl'] ?? []) ?></td><td><?= h(($uni['err'] ?? '') === '' ? 'api' : $uni['err']) ?></td></tr><?php endif; ?>
    </table>
    </div>
    </div>

    <h3><?= t('Klienter', 'Clients') ?> <small><?= count($shown) ?><?= $filter !== '' ? ' / ' . count($clients) : '' ?></small></h3>
    <form method="get" class="card inline"><input name="q" value="<?= h($filter) ?>" placeholder="<?= t('Sök MAC, IP, namn, SSID eller accesspunkt', 'Search MAC, IP, name, SSID or access point') ?>" maxlength="64"><button class="btn"><?= t('Sök', 'Search') ?></button></form>
    <?php if ($clients) : ?>
        <table class="card"<?= tc_attr('wifi_cl') ?>>
            <tr><th data-k="name" class="tx"><?= t('Namn', 'Name') ?></th><th data-k="mac">MAC</th><th data-k="ip">IP</th><th data-k="ssid">SSID</th><th data-k="ap"><?= t('Accesspunkt', 'Access point') ?></th><th data-k="sig"><?= t('Signal', 'Signal') ?></th><th data-k="rx">↓</th><th data-k="tx">↑</th></tr>
            <?php foreach (array_slice($shown, 0, $limit) as $c) : ?>
                <tr><td><?= h($c['n'] ?? '') ?: '–' ?></td><td><?= h($c['m'] ?? '') ?></td><td><?= h($c['ip'] ?? '') ?: '–' ?></td><td><?= h($c['s'] ?? '') ?: '–' ?></td><td><?= h(($c['ap'] ?? '') !== '' ? $c['ap'] : $c['dev']) ?></td><td><?= isset($c['sig']) ? (int)$c['sig'] . ' dBm' : (isset($c['snr']) ? 'SNR ' . (int)$c['snr'] : '–') ?></td><td><?= h(wf_bytes($c['rx'] ?? null)) ?></td><td><?= h(wf_bytes($c['tx'] ?? null)) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php if (count($shown) > $limit) : ?><p class="mut"><?= sprintf(t('Visar %d av %d – sök för att begränsa.', 'Showing %d of %d – search to narrow down.'), $limit, count($shown)) ?></p><?php endif; ?>
    <?php else : ?>
        <p class="mut"><?= t('Ingen klientlista: UniFi och Meraki ger bara antal via SNMP. Aktivera UniFi-kontrollerns API nedan för UniFi, eller använd Aruba Instant, Ruckus eller Cisco AireOS.', 'No client list: UniFi and Meraki only give counts over SNMP. Enable the UniFi controller API below for UniFi, or use Aruba Instant, Ruckus or Cisco AireOS.') ?></p>
    <?php endif; ?>
<?php endif; ?>
<?php if (is_admin()) : ?>
    <h3><?= t('UniFi-kontroller (klientlista via API)', 'UniFi controller (client list through the API)') ?>
        <?php if ($uniOn && $uni) : ?><small class="<?= ($uni['err'] ?? '') === '' ? 'okt' : 'badt' ?>"><?= ($uni['err'] ?? '') === '' ? count($uni['cl'] ?? []) . ' ' . t('klienter', 'clients') : h($uni['err']) ?></small><?php endif; ?></h3>
    <form method="post" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="unifi_save">
        <label class="f"><?= t('Aktiv', 'Enabled') ?><input type="checkbox" name="on" value="1"<?= setting('unifi_on', '0') === '1' ? ' checked' : '' ?>></label>
        <label class="f"><?= t('Kontroller (adress eller adress:port)', 'Controller (address or address:port)') ?><input name="url" value="<?= h(setting('unifi_url', '')) ?>" placeholder="unifi.example.com:443" maxlength="120"></label>
        <label class="f"><?= t('Site', 'Site') ?><input name="site" value="<?= h(setting('unifi_site', 'default')) ?>" maxlength="40"></label>
        <label class="f"><?= t('API-nyckel', 'API key') ?><input type="password" name="key" autocomplete="off" placeholder="<?= secret('unifi_key') !== '' ? t('sparad – lämna tomt för att behålla', 'saved – leave empty to keep') : '' ?>"></label>
        <label class="f"><?= t('eller användare', 'or user') ?><input name="user" value="<?= h(setting('unifi_user', '')) ?>" autocomplete="off" maxlength="80"></label>
        <label class="f"><?= t('Lösenord', 'Password') ?><input type="password" name="pass" autocomplete="new-password" placeholder="<?= secret('unifi_pass') !== '' ? t('sparat – lämna tomt för att behålla', 'saved – leave empty to keep') : '' ?>"></label>
        <label class="f"><?= t('Kontrollera TLS-certifikat', 'Verify TLS certificate') ?><input type="checkbox" name="verify" value="1"<?= setting('unifi_verify', '0') === '1' ? ' checked' : '' ?>></label>
        <button class="btn"><?= t('Spara och testa', 'Save and test') ?></button>
    </form>
    <p class="mut"><?= t('Använd helst ett lokalt konto med bara läsrättighet (användare + lösenord ger SSID, signal och trafik). Med bara API-nyckel provas först den äldre sökvägen och sedan Integration API, som inte har SSID eller signal. Listan läses av workern var 2:a minut.', 'Preferably use a local read-only account (user + password gives SSID, signal and traffic). With only an API key the legacy path is tried first, then the Integration API, which has no SSID or signal. The worker reads the list every 2 minutes.') ?></p>
<?php endif; ?>
<?php bottom(); ?>
