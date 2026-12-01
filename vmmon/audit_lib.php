<?php
// Audit trail: every state-changing request (POST) of a logged-in user is written to the application log (History > Server Logs)
// with the user name. Specific log lines written by the handlers themselves (source config/settings) are kept as they are;
// this adds a line for everything that did not log anything by itself, with the name of the object as it was BEFORE the request
// (so a deleted device is still named).

const AUDIT_SKIP_SCRIPTS = ['login.php', 'forgot.php', 'reset.php', 'tcols.php', 'discover.php', 'data.php', 'worker.php'];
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

// The object the request is about: [table label, id, name] (name as it is before the request is handled)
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
    foreach ($keys as $k) {
        $id = (int)($_POST[$k] ?? ($_GET[$k] ?? 0));
        if ($id > 0) {
            $name = '';
            try {
                $q = db()->prepare("SELECT $col FROM $tbl WHERE id=?");
                $q->execute([$id]);
                $name = (string)$q->fetchColumn();
            } catch (Throwable $e) {
            }
            return [$label, $id, $name];
        }
    }
    return [$label, 0, ''];
}

// Called by set_setting() during a request by a logged-in user: remembers what a setting was and what it became
function audit_change($k, $new)
{
    if (preg_match('/(_beat|_ts|_cache|_info|_seeded|^upd_latest|^upd_chk|^app_tz$|^vapid_pub$|^recv_|^worker_)/', $k)) {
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

function audit_end()
{
    $A = $GLOBALS['AUDIT'] ?? null;
    if (!$A) {
        return;
    }
    $a = (string)($_POST['a'] ?? '');
    $script = $A['script'];
    $what = $script;
    if (!empty($A['obj'])) {
        [$label, $id, $name] = $A['obj'];
        $what = $label . ($name !== '' ? ' "' . $name . '"' : '') . ($id ? ' (id ' . $id . ')' : '');
    }
    // visible, non-secret details of the request
    $det = [];
    foreach (['name', 'host', 'ip', 'username', 'sect', 'type', 'enabled'] as $k) {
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
    $msg = ($a !== '' ? $a : 'save') . ': ' . $what . ' [' . $script . ']' . ($det ? ' ' . implode(' ', $det) : '');
    if ($ch) {
        $msg .= ' | changed: ' . implode('; ', $ch);
    } elseif ($script === 'settings.php' && !isset($_POST['ajax'])) {
        $msg .= ' | no changes';
    }
    applog('info', 'audit', mb_substr($msg, 0, 590));
}
