<?php
// Web Push: a browser/phone registers or removes its subscription (called from assets/push.js).
require '../config.php';
require '../lib.php';
need_login();
track_user();
csrf_check();
header('Content-Type: application/json');
$a = $_POST['a'] ?? '';
$out = ['ok' => false];
try {
    if ($a === 'sub') {
        $s = json_decode((string)($_POST['sub'] ?? ''), true);
        $ep = (string)($s['endpoint'] ?? '');
        $p256 = (string)($s['keys']['p256dh'] ?? '');
        $au = (string)($s['keys']['auth'] ?? '');
        if (!preg_match('~^https://~', $ep) || strlen($ep) > 2000 || $p256 === '' || $au === '' || strlen(b64u_dec($p256)) !== 65) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'invalid subscription']);
            exit;
        }
        $label = mb_substr(trim((string)($_POST['label'] ?? '')), 0, 120);
        db()->prepare('INSERT INTO push_subs(user_id,endpoint,endpoint_hash,p256dh,auth,label) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),p256dh=VALUES(p256dh),auth=VALUES(auth),label=VALUES(label),last_err=NULL')
            ->execute([(int)($_SESSION['u']['id'] ?? 0) ?: null, $ep, sha1($ep), $p256, $au, $label]);
        applog('info', 'notify', 'Push device registered: ' . ($label ?: 'unnamed'));
        $out = ['ok' => true];
    } elseif ($a === 'unsub') {
        $ep = (string)($_POST['endpoint'] ?? '');
        $q = db()->prepare('DELETE FROM push_subs WHERE endpoint_hash=? AND (user_id=? OR ?=1)');
        $q->execute([sha1($ep), (int)($_SESSION['u']['id'] ?? 0), is_admin() ? 1 : 0]);
        $out = ['ok' => true];
    } elseif ($a === 'has') {
        $q = db()->prepare('SELECT id FROM push_subs WHERE endpoint_hash=?');
        $q->execute([sha1((string)($_POST['endpoint'] ?? ''))]);
        $out = ['ok' => true, 'has' => (bool)$q->fetchColumn()];
    }
} catch (Throwable $e) {
    http_response_code(500);
    $out = ['ok' => false, 'error' => 'database error (has the update with sql/4.17.sql been run?)'];
}
echo json_encode($out);
