<?php
// Alarm bell in the main menu: ongoing alarms and proposed firewall blocks.
// GET  -> {"n": count, "crit": 1 if any critical, "items": [...], "admin": 0|1}
// POST a=approve|reject&id=N -> handles a proposed block (admin only), then returns the same list.
require '../config.php';
require '../lib.php';
need_login();
track_user();
csrf_check();
header('Content-Type: application/json');
header('Cache-Control: no-store');

$pdo = db();
$admin = is_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$admin) {
        http_response_code(403);
        exit('{"error":"forbidden"}');
    }
    $id = (int)($_POST['id'] ?? 0);
    $a = $_POST['a'] ?? '';
    $msg = '';
    if ($a === 'approve' && $id) {
        $msg = fwb_apply($id) ? '' : (string)(fwb_row($id)['error'] ?? 'failed');
    } elseif ($a === 'reject' && $id) {
        $pdo->prepare("UPDATE fw_blocks SET status='rejected' WHERE id=? AND status='pending'")->execute([$id]);
    }
}

$items = [];

// 1. Proposed blocks that wait for an answer
try {
    $q = $pdo->query("SELECT b.id,b.ip,b.reason,b.ttl,s.name dev,TIMESTAMPDIFF(SECOND,b.created,NOW()) age FROM fw_blocks b LEFT JOIN servers s ON s.id=b.server_id WHERE b.status='pending' ORDER BY b.id DESC LIMIT 20");
    foreach ($q->fetchAll() as $b) {
        $items[] = [
            't' => 'block',
            'id' => (int)$b['id'],
            'sev' => 'critical',
            'title' => $b['ip'],
            'text' => (string)$b['reason'],
            'dev' => (string)$b['dev'],
            'ttl' => (int)$b['ttl'],
            'age' => (int)$b['age'],
        ];
    }
} catch (Throwable $e) {
}

// 2. Alert rules for traps/syslog that are firing (brute force, port scan and so on)
try {
    $q = $pdo->query("SELECT r.id,r.name,s.name dev,TIMESTAMPDIFF(SECOND,a.since,NOW()) age FROM alert_state a JOIN alert_rules r ON r.id=a.rule_id JOIN servers s ON s.id=a.server_id WHERE a.firing=1 AND r.metric='log_event' ORDER BY a.since DESC LIMIT 20");
    foreach ($q->fetchAll() as $r) {
        $items[] = [
            't' => 'rule',
            'id' => (int)$r['id'],
            'sev' => 'critical',
            'title' => $r['name'] !== '' && $r['name'] !== null ? (string)$r['name'] : t('Händelselarm', 'Event alert'),
            'text' => '',
            'dev' => (string)$r['dev'],
            'age' => (int)$r['age'],
        ];
    }
} catch (Throwable $e) {
}

// 3. Ongoing alarms for devices and checks
try {
    $q = $pdo->query("SELECT id,server_name,kind,sev,detail,TIMESTAMPDIFF(SECOND,started,NOW()) age FROM alert_events WHERE ended IS NULL ORDER BY (sev='critical') DESC, started DESC LIMIT 40");
    foreach ($q->fetchAll() as $e) {
        $items[] = [
            't' => 'event',
            'id' => (int)$e['id'],
            'sev' => $e['sev'],
            'title' => (string)$e['server_name'],
            'text' => mb_substr((string)$e['detail'], 0, 180),
            'dev' => '',
            'age' => (int)$e['age'],
        ];
    }
} catch (Throwable $e) {
}

// 4. A newer VM Monitor version is available (admins only; not shown in Docker, where updates are done by pulling the image)
if ($admin && !vm_container()) {
    $latest = (string)setting('upd_latest', '');
    if ($latest !== '' && version_compare($latest, VMMON_VERSION, '>')) {
        $items[] = [
            't' => 'update',
            'id' => 0,
            'sev' => 'warning',
            'title' => t('Ny version av VM Monitor', 'New VM Monitor version'),
            'text' => $latest . ' (' . t('installerad: ', 'installed: ') . VMMON_VERSION . ')',
            'dev' => '',
            'age' => 0,
        ];
    }
}

$crit = 0;
foreach ($items as $i) {
    if ($i['sev'] === 'critical') {
        $crit = 1;
    }
}
echo json_encode([
    'n' => count($items),
    'crit' => $crit,
    'admin' => $admin ? 1 : 0,
    'error' => $msg ?? '',
    'items' => $items,
], JSON_UNESCAPED_UNICODE);
