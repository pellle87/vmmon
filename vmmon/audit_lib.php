<?php
// Include-only file: not meant to be requested directly.
if(!defined('VMMON_VERSION')){
    http_response_code(404);
    exit;
}
// Audit trail: every state-changing request (POST) of a logged-in user is written to the application log (History > Server Logs)
// with the user name. Specific log lines written by the handlers themselves (source config/settings) are kept as they are;
// this adds a line for everything that did not log anything by itself, with the name of the object as it was BEFORE the request
// (so a deleted device is still named).

const AUDIT_SKIP_SCRIPTS = ['login.php', 'forgot.php', 'reset.php', 'tcols.php', 'discover.php', 'data.php', 'worker.php', 'csp_report.php'];
const AUDIT_SKIP_ACTIONS = ['debug', 'ajax_poll'];

function audit_begin()
{
    if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_SESSION['u'])) {
        return;
    }
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($script, AUDIT_SKIP_SCRIPTS, true) || in_array((string)($_POST['a'] ?? ''), AUDIT_SKIP_ACTIONS, true)) {
        return;
    }
    $GLOBALS['AUDIT'] = ['script' => $script, 'obj' => audit_lookup($script)];
    register_shutdown_function('audit_end');
}

// The object the request is about: [label, id, name, table, row before, highest id before]
function audit_lookup($script)
{
    $dev = ['servers.php' => 'Server', 'server.php' => 'Server', 'network.php' => 'Network device', 'netdev.php' => 'Network device', 'hosts.php' => 'Virtualization host', 'host.php' => 'Virtualization host', 'storage.php' => 'Storage device', 'bmc.php' => 'BMC', 'services.php' => 'Service'];
    $map = [];
    foreach ($dev as $s => $label) {
        $map[$s] = [$label, 'servers', 'name', ['id', 'did', 'hid', 'sid', 'server_id']];
    }
    $map['alerts.php'] = ['Alert rule', 'alert_rules', 'name', ['rid', 'id']];
    $map['alert_templates.php'] = ['Alert template', 'alert_templates', 'name', ['id']];
    $map['users.php'] = ['User', 'users', 'username', ['uid', 'id']];
    $map['groups.php'] = ['Device group', 'device_groups', 'name', ['gid', 'id']];
    if (!isset($map[$script])) {
        return null;
    }
    [$label, $tbl, $col, $keys] = $map[$script];
    $max = 0;
    try {
        $max = (int)db()->query("SELECT COALESCE(MAX(id),0) FROM $tbl")->fetchColumn();
    } catch (Throwable $e) {
    }
    foreach ($keys as $k) {
        $id = (int)($_POST[$k] ?? ($_GET[$k] ?? 0));
        if ($id > 0) {
            $row = audit_row($tbl, $id);
            return [$label, $id, (string)($row[$col] ?? ''), $tbl, $row, $max];
        }
    }
    return [$label, 0, '', $tbl, null, $max];
}

function audit_row($tbl, $id)
{
    try {
        $q = db()->prepare("SELECT * FROM $tbl WHERE id=?");
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

// Columns that change by themselves (polling, state, counters) are not a user's change; secrets are never shown
function audit_col_noise($c)
{
    return (bool)preg_match('/(last|poll|beat|_ts$|^ts$|state|status|uptime|cpu|mem|disk|load|rx|tx|ping|seen|checked|updated|result|latency|ms$|cache|sort|pos$|^id$|created|since|started|firing|hash|salt|totp|session|login)/i', $c);
}

function audit_col_secret($c)
{
    return (bool)preg_match('/(pass|secret|token|key|community|auth|priv|hash|totp|conn)/i', $c);
}

function audit_fields($row, $max = 10)
{
    $o = [];
    foreach ($row as $c => $v) {
        if (count($o) >= $max) {
            break;
        }
        if ($v === null || $v === '' || audit_col_noise($c) || audit_col_secret($c)) {
            continue;
        }
        $o[] = $c . '=' . mb_substr((string)$v, 0, 40);
    }
    return implode(' ', $o);
}

// What happened to the object: created / deleted / field changes
function audit_object_result($obj, $a)
{
    [$label, $id, $name, $tbl, $before, $max] = $obj;
    $out = [];
    if ($id > 0) {
        $after = audit_row($tbl, $id);
        if ($before && !$after) {
            $out[] = 'DELETED ' . ($name !== '' ? '"' . $name . '"' : '#' . $id) . ' (' . audit_fields($before) . ')';
        } elseif ($before && $after) {
            foreach ($after as $c => $v) {
                if (audit_col_noise($c) || !array_key_exists($c, $before)) {
                    continue;
                }
                if ((string)$before[$c] === (string)$v) {
                    continue;
                }
                $out[] = audit_col_secret($c) ? $c . ': (secret changed)' : $c . ': ' . audit_val($before[$c]) . ' → ' . audit_val($v);
            }
        }
    }
    try {
        $q = db()->prepare("SELECT * FROM $tbl WHERE id>? ORDER BY id LIMIT 5");
        $q->execute([$max]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $nm = (string)($r['name'] ?? $r['username'] ?? '');
            $out[] = 'CREATED ' . $label . ' ' . ($nm !== '' ? '"' . $nm . '" ' : '') . '(id ' . $r['id'] . ': ' . audit_fields($r) . ')';
        }
    } catch (Throwable $e) {
    }
    return $out;
}

// Called by set_setting() during a request by a logged-in user: remembers what a setting was and what it became
function audit_change($k, $new)
{
    if (preg_match('/(_beat|_ts|_cache|_info|_seeded|^upd_latest|^upd_chk|^app_tz$|^vapid_pub$|^recv_|^worker_|^sv_\d+$)/', $k)) {
        return;
    }
    $secret = (bool)preg_match('/(pass|secret|token|key|priv|trap_v3|oidc_secret)/i', $k);
    $old = (string)setting($k, '');
    if (!$secret && $old === $new) {
        return;
    }
    $C = &$GLOBALS['AUDIT_CHG'];
    if (!isset($C[$k])) {
        $C[$k] = [$secret ? '' : $old, $secret ? '' : $new, $secret];
    } else {
        $C[$k][1] = $secret ? '' : $new;
    }
}

function audit_val($v)
{
    $v = str_replace(["\r", "\n"], ' ', (string)$v);
    return $v === '' ? '(empty)' : '"' . mb_substr($v, 0, 60) . (mb_strlen($v) > 60 ? '…' : '') . '"';
}

// Readable name of the page a request came from (used when the request is not about one specific object)
function audit_page_label($script)
{
    $m = [
        'settings.php' => 'Settings', 'update.php' => 'Update', 'logs.php' => 'Server Logs', 'history.php' => 'History',
        'history_blocks.php' => 'FW blocks', 'fwblocks.php' => 'FW blocks', 'profile.php' => 'Profile', 'index.php' => 'Dashboard',
        'netmap.php' => 'Map', 'wifi.php' => 'Wi-Fi', 'flows.php' => 'Flows', 'syslog.php' => 'Syslog', 'passkey.php' => 'Passkey', 'oauth.php' => 'SSO', 'icon.php' => 'Icons',
        'alerts.php' => 'Alert rule', 'alert_templates.php' => 'Alert template', 'users.php' => 'User', 'groups.php' => 'Device group',
        'servers.php' => 'Server', 'server.php' => 'Server', 'network.php' => 'Network device', 'netdev.php' => 'Network device',
        'hosts.php' => 'Virtualization host', 'host.php' => 'Virtualization host', 'storage.php' => 'Storage device',
        'bmc.php' => 'BMC', 'services.php' => 'Service',
    ];
    return $m[$script] ?? ucfirst(preg_replace('/\.php$/', '', $script));
}

// What kind of change a line describes: created, deleted or changed
function audit_classify($msg)
{
    if (preg_match('/(DELETED|delet|remov|borttag|raderad|purge|clear)/i', $msg)) {
        return 'deleted';
    }
    if (preg_match('/(CREATED|creat|\badd|\bnew\b|install|tillagd|skapad|import)/i', $msg)) {
        return 'created';
    }
    return 'changed';
}

// Read-only requests that never change anything: no audit line
function audit_readonly($a)
{
    return in_array($a, ['has', 'status', 'poll', 'list', 'search', 'check', 'preview'], true);
}

// Readable text for an internal action name such as gh_check or test_push (empty = unknown)
function audit_action_text($a)
{
    $m = [
        'gh_check' => 'Checked GitHub for updates',
        'sub' => 'Registered this browser for push',
        'unsub' => 'Removed this browser from push',
        'push_del' => 'Removed a push device',
        'test_push' => 'Sent a push test',
        'test_sms' => 'Sent an SMS test',
        'test_email' => 'Sent an email test',
        'test_telegram' => 'Sent a Telegram test',
        'test_webhook' => 'Sent a webhook test',
        'test_ntfy' => 'Sent an ntfy test',
    ];
    if (isset($m[$a])) {
        return $m[$a];
    }
    if (strpos($a, 'test_') === 0) {
        return 'Sent a test (' . substr($a, 5) . ')';
    }
    return '';
}

// Columns for a line written to the application log by a logged-in user (called from applog())
function audit_meta($msg)
{
    $M = $GLOBALS['AUDIT_META'] ?? [];
    $script = (string)($GLOBALS['AUDIT']['script'] ?? basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
    return [
        'act' => $M['act'] ?? audit_classify($msg),
        'obj' => mb_substr((string)($M['obj'] ?? audit_page_label($script)), 0, 40),
        'target' => isset($M['target']) && $M['target'] !== '' ? mb_substr((string)$M['target'], 0, 150) : null,
        'ip' => substr((string)(function_exists('client_ip') ? client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45),
        'page' => substr($script, 0, 40),
    ];
}

function audit_end()
{
    $A = $GLOBALS['AUDIT'] ?? null;
    if (!$A) {
        return;
    }
    $a = (string)($_POST['a'] ?? '');
    if (audit_readonly($a)) {
        return;
    }
    $script = $A['script'];
    $objType = audit_page_label($script);
    $target = '';
    $objRes = [];
    if (!empty($A['obj'])) {
        [$label, $id, $name] = $A['obj'];
        $objType = $label;
        $target = $name !== '' ? $name : ($id ? '#' . $id : '');
        $objRes = audit_object_result($A['obj'], $a);
        // a newly created object is the target when the request did not point at one
        if ($target === '' && $objRes && preg_match('/^CREATED [^"]*"([^"]*)"/', $objRes[0], $mm)) {
            $target = $mm[1];
        }
    } elseif ($script === 'settings.php') {
        $target = trim((string)($_GET['v'] ?? $_POST['v'] ?? ''));
        if (!empty($_POST['sect'])) {
            $target .= ($target !== '' ? ' / ' : '') . $_POST['sect'];
        }
    }
    // visible, non-secret details of the request
    $det = [];
    foreach (['host', 'ip', 'username', 'type', 'enabled'] as $k) {
        if (isset($_POST[$k]) && is_scalar($_POST[$k]) && trim((string)$_POST[$k]) !== '') {
            $det[] = $k . '=' . mb_substr(trim((string)$_POST[$k]), 0, 60);
        }
    }
    $ch = [];
    foreach ($GLOBALS['AUDIT_CHG'] ?? [] as $k => [$o, $n, $sec]) {
        if (!$sec && $o === $n) {
            continue;
        }
        $ch[] = $k . ': ' . ($sec ? '(secret changed)' : audit_val($o) . ' → ' . audit_val($n));
    }
    // the handler already wrote its own line (for example "Backup deleted") and nothing else changed: no second line
    if (($GLOBALS['AUDIT_SELF'] ?? 0) > 0 && !$objRes && !$ch) {
        return;
    }
    $act = 'other';
    $joined = implode(' ', $objRes);
    if (strpos($joined, 'DELETED ') !== false) {
        $act = 'deleted';
    } elseif (strpos($joined, 'CREATED ') !== false) {
        $act = 'created';
    } elseif ($objRes || $ch) {
        $act = 'changed';
    } elseif ($a !== '') {
        $act = preg_match('/^(test_|gh_)/', $a) ? 'other' : audit_classify($a);
    }
    $parts = [];
    $txt = audit_action_text($a);
    if ($txt !== '') {
        $parts[] = $txt;
    } elseif ($a !== '') {
        $parts[] = '[' . $a . ']';
    }
    if ($det) {
        $parts[] = implode(' ', $det);
    }
    if ($objRes) {
        $parts[] = implode('; ', $objRes);
    }
    if ($ch) {
        $parts[] = implode('; ', $ch);
    } elseif ($script === 'settings.php' && !$objRes && $txt === '') {
        $parts[] = 'no changes';
    }
    if (!$parts) {
        $parts[] = $a !== '' ? '[' . $a . ']' : '(save)';
    }
    $GLOBALS['AUDIT_META'] = ['act' => $act, 'obj' => $objType, 'target' => $target];
    applog('info', 'audit', mb_substr(implode(' ', $parts), 0, 590));
    unset($GLOBALS['AUDIT_META']);
}
