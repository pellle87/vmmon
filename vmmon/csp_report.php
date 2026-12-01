<?php
// Receives Content-Security-Policy violation reports from the browser (report-uri) and writes them to the log (source csp).
// No login: the browser sends the report by itself. Reports are size-limited, de-duplicated and rate-limited.
require 'config.php';
require 'lib.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}
$raw = (string)file_get_contents('php://input', false, null, 0, 8192);
$j = json_decode($raw, true);
$r = is_array($j) ? ($j['csp-report'] ?? null) : null;
if (!is_array($r)) {
    http_response_code(204);
    exit;
}
$clean = function ($v, $n) {
    return mb_substr(preg_replace('/[^\x20-\x7e]/', '', (string)$v), 0, $n);
};
$doc = (string)parse_url((string)($r['document-uri'] ?? ''), PHP_URL_PATH);
$msg = 'CSP ' . $clean($r['disposition'] ?? '', 10) . ' ' . $clean($r['violated-directive'] ?? ($r['effective-directive'] ?? ''), 40)
    . ': blocked=' . $clean($r['blocked-uri'] ?? '', 120)
    . ' page=' . $clean($doc, 80);
if (!empty($r['source-file'])) {
    $msg .= ' source=' . $clean(parse_url((string)$r['source-file'], PHP_URL_PATH) ?: $r['source-file'], 80) . ':' . (int)($r['line-number'] ?? 0);
}
if (!empty($r['script-sample'])) {
    $msg .= ' sample=' . $clean($r['script-sample'], 60);
}
try {
    $pdo = db();
    $q = $pdo->query("SELECT COUNT(*) FROM app_log WHERE src='csp' AND ts>NOW()-INTERVAL 1 MINUTE");
    if ((int)$q->fetchColumn() < 30) {
        $q = $pdo->prepare("SELECT COUNT(*) FROM app_log WHERE src='csp' AND msg=? AND ts>NOW()-INTERVAL 1 HOUR");
        $q->execute([$msg]);
        if ((int)$q->fetchColumn() === 0) {
            applog('warning', 'csp', $msg);
        }
    }
} catch (Throwable $e) {
}
http_response_code(204);
