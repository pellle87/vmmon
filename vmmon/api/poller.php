<?php
// API for remote pollers. Authentication: header "Authorization: Bearer vmp_…" (key created on the Pollers page).
//   GET  api/poller.php?a=jobs     -> the checks of this poller
//   POST api/poller.php?a=results  -> {"results":[{"id":1,"ok":true,"detail":"12 ms","value":null}], "version":"1.0"}
require '../config.php';
require '../lib.php';
if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}
header_remove('Set-Cookie');
header('Content-Type: application/json');
header('Cache-Control: no-store');

function poller_out($code, $data)
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$tok = '';
if (preg_match('/^Bearer\s+(\S+)$/i', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '')), $m)) {
    $tok = $m[1];
}
$p = null;
if ($tok !== '' && strlen($tok) < 100) {
    try {
        $q = db()->prepare('SELECT * FROM pollers WHERE token_hash=? AND enabled=1');
        $q->execute([poller_hash($tok)]);
        $p = $q->fetch() ?: null;
    } catch (Throwable $e) {
        poller_out(500, ['error' => 'server', 'message' => 'The pollers table is missing – run the update']);
    }
}
if (!$p) {
    usleep(400000);
    applog('warning', 'api', 'Poller authentication failed from ' . client_ip());
    header('WWW-Authenticate: Bearer realm="vmmon-poller"');
    poller_out(401, ['error' => 'unauthorized']);
}

$a = $_GET['a'] ?? '';
$ver = substr(preg_replace('/[^0-9A-Za-z.\-]/', '', (string)($_GET['v'] ?? '')), 0, 20);

$touch = function ($ver) use ($p) {
    db()->prepare('UPDATE pollers SET last_seen=NOW(),last_ip=?,version=? WHERE id=?')->execute([substr(client_ip(), 0, 45), $ver !== '' ? $ver : null, $p['id']]);
};

if ($a === 'jobs' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $touch($ver);
    poller_out(200, ['poller' => $p['name'], 'ping_fail_n' => ping_fail_n(), 'cert_days' => max(1, (int)setting('thr_cert_c', 14)), 'checks' => poller_jobs($p['id'])]);
}

if ($a === 'results' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 1048577);
    if ($raw === false || strlen($raw) > 1048576) {
        poller_out(413, ['error' => 'too large']);
    }
    $j = json_decode($raw, true);
    if (!is_array($j) || !is_array($j['results'] ?? null)) {
        poller_out(400, ['error' => 'bad request']);
    }
    $touch(substr(preg_replace('/[^0-9A-Za-z.\-]/', '', (string)($j['version'] ?? $ver)), 0, 20));
    // only checks of devices assigned to this poller are accepted
    $mine = [];
    foreach (poller_jobs($p['id']) as $x) {
        $mine[$x['id']] = 1;
    }
    $sel = db()->prepare("SELECT c.*,IF(s.is_services=1,c.target,s.host) AS host FROM server_checks c JOIN servers s ON s.id=c.server_id WHERE c.id=?");
    $n = 0;
    $skip = 0;
    $GLOBALS['no_ping_hold'] = 1;
    $GLOBALS['force_lang'] = setting('sys_lang', 'sv');
    foreach (array_slice($j['results'], 0, 2000) as $r) {
        $id = (int)($r['id'] ?? 0);
        if (!isset($mine[$id]) || !array_key_exists('ok', $r)) {
            $skip++;
            continue;
        }
        $sel->execute([$id]);
        $c = $sel->fetch();
        if (!$c) {
            $skip++;
            continue;
        }
        $val = isset($r['value']) && is_numeric($r['value']) ? (float)$r['value'] : null;
        try {
            store_result($c, [!empty($r['ok']), mb_substr(preg_replace('/[\x00-\x1f]/', ' ', (string)($r['detail'] ?? '')), 0, 240), $val]);
            $n++;
        } catch (Throwable $e) {
            applog('error', 'api', 'Poller ' . $p['name'] . ': ' . $e->getMessage());
            $skip++;
        }
    }
    if ($n) {
        try {
            evaluate_rules();
            track_events();
        } catch (Throwable $e) {
            applog('error', 'events', $e->getMessage());
        }
    }
    poller_out(200, ['ok' => true, 'stored' => $n, 'skipped' => $skip]);
}

poller_out(404, ['error' => 'unknown action']);
