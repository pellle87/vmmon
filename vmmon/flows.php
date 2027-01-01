<?php
require 'config.php';
require 'lib.php';
require_once __DIR__ . '/flow_lib.php';
need_login();
track_user();
csrf_check();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_admin()) {
        http_response_code(403);
        exit(t('Du har bara läsbehörighet.', 'You have read-only access.'));
    }
    if (($_POST['a'] ?? '') === 'flow_save') {
        set_setting('flow_on', !empty($_POST['on']) ? '1' : '0');
        set_setting('flow_port', (string)max(0, min(65535, (int)($_POST['port'] ?? 2055))));
        set_setting('sflow_port', (string)max(0, min(65535, (int)($_POST['sport'] ?? 6343))));
        set_setting('flow_keep', (string)max(1, min(365, (int)($_POST['keep'] ?? 14))));
        $ips = [];
        foreach (preg_split('/[\s,;]+/', (string)($_POST['allow'] ?? '')) as $a) {
            if (filter_var($a, FILTER_VALIDATE_IP)) {
                $ips[] = $a;
            }
        }
        set_setting('flow_allow', implode(' ', array_slice(array_unique($ips), 0, 100)));
        applog('info', 'config', 'Flow settings saved');
        $_SESSION['flash'] = t('Sparat. Mottagaren läser inställningarna inom 10 sekunder.', 'Saved. The receiver reads the settings within 10 seconds.');
    }
    header('Location: flows.php');
    exit;
}

function flw_bytes($b)
{
    $b = (float)$b;
    $u = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = 0;
    while ($b >= 1024 && $i < 5) {
        $b /= 1024;
        $i++;
    }
    return round($b, $i ? 1 : 0) . ' ' . $u[$i];
}

function flw_num($n)
{
    $n = (float)$n;
    return $n >= 1e9 ? round($n / 1e9, 1) . ' G' : ($n >= 1e6 ? round($n / 1e6, 1) . ' M' : ($n >= 1e3 ? round($n / 1e3, 1) . ' k' : (string)round($n)));
}

$ranges = ['1h' => [3600, '1 h'], '6h' => [21600, '6 h'], '24h' => [86400, '24 h'], '7d' => [604800, '7 ' . t('dagar', 'days')]];
$rk = isset($ranges[$_GET['r'] ?? '']) ? $_GET['r'] : '1h';
$secs = $ranges[$rk][0];
$from = date('Y-m-d H:i:s', time() - $secs);

// device name per address
$names = [];
foreach ($pdo->query('SELECT name,host FROM servers WHERE host<>\'\'')->fetchAll() as $s) {
    $names[trim($s['host'])] = $s['name'];
}

$exps = [];
try {
    $st = $pdo->prepare('SELECT DISTINCT exp FROM flow_agg WHERE bk>=? ORDER BY exp');
    $st->execute([$from]);
    $exps = $st->fetchAll(PDO::FETCH_COLUMN);
    $tbl = true;
} catch (Throwable $e) {
    $tbl = false;
}
$ex = (string)($_GET['e'] ?? '');
if ($ex !== '' && !in_array($ex, $exps, true)) {
    $ex = '';
}
$w = 'bk>=?' . ($ex !== '' ? ' AND exp=?' : '');
$pa = $ex !== '' ? [$from, $ex] : [$from];

function flw_top($pdo, $w, $pa, $k, $limit = 20)
{
    $st = $pdo->prepare("SELECT v,SUM(bytes) b,SUM(pkts) p,SUM(flows) f FROM flow_agg WHERE $w AND k=? GROUP BY v ORDER BY b DESC LIMIT " . (int)$limit);
    $st->execute(array_merge($pa, [$k]));
    return $st->fetchAll();
}

$tot = ['b' => 0, 'p' => 0, 'f' => 0];
$series = [];
$top = ['s' => [], 'd' => [], 'p' => [], 'r' => []];
if ($tbl) {
    $st = $pdo->prepare("SELECT SUM(bytes),SUM(pkts),SUM(flows) FROM flow_agg WHERE $w AND k='t'");
    $st->execute($pa);
    $r = $st->fetch(PDO::FETCH_NUM);
    $tot = ['b' => (float)$r[0], 'p' => (float)$r[1], 'f' => (float)$r[2]];
    $st = $pdo->prepare("SELECT UNIX_TIMESTAMP(bk) t,SUM(bytes) b FROM flow_agg WHERE $w AND k='t' GROUP BY bk ORDER BY bk");
    $st->execute($pa);
    $series = $st->fetchAll();
    foreach (array_keys($top) as $k) {
        $top[$k] = flw_top($pdo, $w, $pa, $k);
    }
}

$ri = json_decode((string)setting('recv_info', ''), true) ?: [];
$cfg = fl_cfg();
$beat = (int)setting('recv_beat', 0);
$fl = (int)($ri['flow'] ?? 0);
$sf = (int)($ri['sflow'] ?? 0);
$fc = $ri['fcnt'] ?? [];

// bars: at most 96
$bars = [];
if ($series) {
    $step = max(300, (int)ceil($secs / 96 / 300) * 300);
    $t0 = (int)floor((time() - $secs) / $step) * $step;
    foreach ($series as $x) {
        $i = (int)floor(((int)$x['t'] - $t0) / $step);
        $bars[$i] = ($bars[$i] ?? 0) + (float)$x['b'];
    }
    $nb = (int)ceil($secs / $step) + 1;
}

top(t('Flöden', 'Flows'));
flash();
?>
<h2><?= t('Flöden', 'Flows') ?></h2>
<?php if (!$tbl) : ?>
    <p class="card badt"><?= t('Tabellen flow_agg saknas – kör uppdateringen (sql/4.30.sql).', 'The table flow_agg is missing – run the update (sql/4.30.sql).') ?></p>
<?php endif; ?>

<form method="get" class="card inline">
    <label class="f"><?= t('Period', 'Period') ?>
        <select name="r" onchange="this.form.submit()"><?php foreach ($ranges as $k => $x) : ?><option value="<?= h($k) ?>" <?= $k === $rk ? 'selected' : '' ?>><?= h($x[1]) ?></option><?php endforeach; ?></select></label>
    <label class="f"><?= t('Enhet (exporter)', 'Device (exporter)') ?>
        <select name="e" onchange="this.form.submit()"><option value=""><?= t('Alla', 'All') ?></option>
            <?php foreach ($exps as $e) : ?><option value="<?= h($e) ?>" <?= $e === $ex ? 'selected' : '' ?>><?= h(($names[$e] ?? '') !== '' ? $names[$e] . ' (' . $e . ')' : $e) ?></option><?php endforeach; ?></select></label>
    <span class="mut"><?= flw_bytes($tot['b']) ?> · <?= flw_num($tot['p']) ?> <?= t('paket', 'packets') ?> · <?= flw_num($tot['f']) ?> <?= t('flöden', 'flows') ?> · <?= fmt_bps($secs > 0 ? $tot['b'] * 8 / $secs : 0) ?> <?= t('i snitt', 'average') ?></span>
</form>

<?php if ($bars) : $mx = max($bars); ?>
    <div class="card" style="padding:12px 16px">
        <svg viewBox="0 0 <?= $nb * 10 ?> 80" preserveAspectRatio="none" style="width:100%;height:90px;display:block" role="img" aria-label="<?= t('Trafik över tid', 'Traffic over time') ?>">
            <?php foreach ($bars as $i => $b) : $hh = $mx > 0 ? max(1, round($b / $mx * 78)) : 1; ?>
                <rect x="<?= $i * 10 + 1 ?>" y="<?= 80 - $hh ?>" width="8" height="<?= $hh ?>" fill="var(--acc)"><title><?= h(flw_bytes($b)) ?></title></rect>
            <?php endforeach; ?>
        </svg>
        <div class="mut" style="display:flex;justify-content:space-between"><span><?= h($ranges[$rk][1]) ?> <?= t('sedan', 'ago') ?></span><span><?= t('max per stapel', 'max per bar') ?>: <?= h(flw_bytes($mx)) ?></span><span><?= t('nu', 'now') ?></span></div>
    </div>
<?php elseif ($tbl) : ?>
    <p class="card"><?= t('Inga flödesdata i vald period. Aktivera mottagaren nedan och peka enheten (NetFlow/IPFIX/sFlow) mot den här servern.', 'No flow data in the selected period. Enable the receiver below and point the device (NetFlow/IPFIX/sFlow) at this server.') ?></p>
<?php endif; ?>

<?php
$grids = [
    ['s', t('Största avsändare', 'Top sources'), 'addr'],
    ['d', t('Största mottagare', 'Top destinations'), 'addr'],
    ['p', t('Tjänster (protokoll/port)', 'Services (protocol/port)'), 'svc'],
    ['r', t('Protokoll', 'Protocols'), 'svc'],
];
?>
<div style="display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start">
    <?php foreach ($grids as [$k, $title, $kind]) : ?>
        <div style="flex:1 1 440px;min-width:0">
            <table class="card"<?= tc_attr('flows_' . $k) ?>>
                <tr><th data-k="v"><?= h($title) ?></th><th data-k="b"><?= t('Data', 'Data') ?></th><th data-k="pc">%</th><th data-k="p"><?= t('Paket', 'Packets') ?></th><th data-k="f"><?= t('Flöden', 'Flows') ?></th></tr>
                <?php foreach ($top[$k] as $x) : ?>
                    <tr>
                        <td><?= h($x['v']) ?><?php if ($kind === 'addr' && isset($names[$x['v']])) : ?> <small class="mut">(<?= h($names[$x['v']]) ?>)</small><?php endif; ?></td>
                        <td data-sort="<?= (float)$x['b'] ?>"><?= h(flw_bytes($x['b'])) ?></td>
                        <td><?= $tot['b'] > 0 ? round($x['b'] / $tot['b'] * 100, 1) : 0 ?></td>
                        <td><?= h(flw_num($x['p'])) ?></td>
                        <td><?= h(flw_num($x['f'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endforeach; ?>
</div>
<p class="mut"><?= t('Bara summerade värden sparas (de största per 5 minuter, resten under "(other)"), inga enskilda flöden. Sampling räknas upp för sFlow och NetFlow v5.', 'Only summarised values are stored (the largest per 5 minutes, the rest under "(other)"), no single flows. Sampling is scaled up for sFlow and NetFlow v5.') ?></p>

<?php if (is_admin()) : ?>
    <h3><?= t('Mottagare', 'Receiver') ?>
        <small class="<?= $cfg['on'] && ($fl || $sf) && time() - $beat < 60 ? 'okt' : ($cfg['on'] ? 'badt' : 'mut') ?>">
            <?php
            if (!$cfg['on']) {
                echo h(t('av', 'off'));
            } elseif (time() - $beat >= 60) {
                echo h(t('mottagartjänsten (recv) kör inte', 'the receiver service (recv) is not running'));
            } else {
                echo h(($fl ? 'UDP ' . $fl : '') . ($fl && $sf ? ' + ' : '') . ($sf ? 'UDP ' . $sf . ' (sFlow)' : '') ?: t('lyssnar inte – se Loggar', 'not listening – see Logs'));
            }
            ?></small></h3>
    <form method="post" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="flow_save">
        <label class="f"><?= t('Aktiv', 'Enabled') ?><input type="checkbox" name="on" value="1" <?= $cfg['on'] ? 'checked' : '' ?>></label>
        <label class="f"><?= t('Port NetFlow / IPFIX (0 = av)', 'Port NetFlow / IPFIX (0 = off)') ?><input type="number" name="port" min="0" max="65535" value="<?= (int)setting('flow_port', 2055) ?>"></label>
        <label class="f"><?= t('Port sFlow (0 = av)', 'Port sFlow (0 = off)') ?><input type="number" name="sport" min="0" max="65535" value="<?= (int)setting('sflow_port', 6343) ?>"></label>
        <label class="f"><?= t('Spara (dagar)', 'Keep (days)') ?><input type="number" name="keep" min="1" max="365" value="<?= $cfg['keep'] ?>"></label>
        <label class="f" style="min-width:260px"><?= t('Tillåtna exporters (IP, utöver övervakade enheter)', 'Allowed exporters (IP, besides monitored devices)') ?><input name="allow" value="<?= h(setting('flow_allow', '')) ?>" maxlength="600"></label>
        <button class="btn"><?= t('Spara', 'Save') ?></button>
    </form>
    <p class="mut"><?= t('Enheter vars adress finns i listan över övervakade enheter får skicka flödesdata; andra ignoreras (UDP kan förfalskas). Peka enheten mot den här servers adress och porten ovan. Docker: publicera portarna på recv-tjänsten.', 'Devices whose address is in the monitored device list may send flow data; others are ignored (UDP can be spoofed). Point the device at this server and the port above. Docker: publish the ports on the recv service.') ?>
        <?php if (!empty($fc)) : ?><br><?= sprintf(t('Mottaget sedan start: %s paket, %s poster, %s oläsliga, %s från okända avsändare.', 'Received since start: %s packets, %s records, %s unreadable, %s from unknown senders.'), (int)($fc['pkts'] ?? 0), (int)($fc['recs'] ?? 0), (int)($fc['bad'] ?? 0), (int)($fc['denied'] ?? 0)) ?><?php endif; ?></p>
<?php endif; ?>
<?php bottom(); ?>
