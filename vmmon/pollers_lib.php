<?php
// Remote pollers: a small poller at another site runs ping, TCP and URL checks for the devices assigned to it and reports the results
// to api/poller.php over HTTPS with its own key. Devices with servers.poller_id set are skipped by the central worker for those checks.

const POLLER_OFFLINE_AFTER = 180;

function poller_hash($t)
{
    return hash('sha256', (string)$t);
}

function poller_new_token()
{
    return 'vmp_' . bin2hex(random_bytes(20));
}

// Seconds between two runs of a check (same defaults as the central worker).
function poller_interval($c)
{
    if (!empty($c['interval_sec'])) {
        return max(10, (int)$c['interval_sec']);
    }
    return $c['source'] === 'tcp' ? max(10, (int)setting('int_tcp', 30)) : max(10, (int)setting('int_url', 60));
}

// Checks that belong to a poller, as sent to it.
function poller_jobs($pid)
{
    $st = db()->prepare("SELECT c.*,IF(s.is_services=1,c.target,s.host) AS host FROM server_checks c JOIN servers s ON s.id=c.server_id WHERE s.poller_id=? AND c.enabled=1 AND s.enabled=1 AND c.source IN ('tcp','url') ORDER BY c.id");
    $st->execute([(int)$pid]);
    $out = [];
    $defs = function_exists('tcp_defs') ? tcp_defs() : [];
    foreach ($st->fetchAll() as $c) {
        $j = [
            'id' => (int)$c['id'],
            'source' => $c['source'],
            'kind' => $c['kind'],
            'host' => (string)$c['host'],
            'target' => (string)$c['target'],
            'param' => (string)$c['param'],
            'interval' => poller_interval($c),
        ];
        if ($c['source'] === 'tcp' && $c['kind'] !== 'ping') {
            $j['port'] = (int)($c['param'] ?: ($defs[$c['kind']][1] ?? 0));
            $j['tls'] = in_array($c['kind'], ['smtps', 'https', 'pop3s', 'imaps', 'ldaps'], true);
            $j['banner'] = in_array($c['kind'], ['ssh', 'ftp', 'smtp', 'pop3', 'imap'], true);
        }
        $out[] = $j;
    }
    return $out;
}

function poller_online($p)
{
    return !empty($p['last_seen']) && time() - strtotime($p['last_seen']) < POLLER_OFFLINE_AFTER;
}

// Called by the worker: one message when a poller goes offline and one when it is back.
function pollers_watch()
{
    static $last = 0;
    if (time() - $last < 30) {
        return;
    }
    $last = time();
    try {
        $rows = db()->query('SELECT id,name,enabled,last_seen FROM pollers WHERE enabled=1 AND last_seen IS NOT NULL')->fetchAll();
    } catch (Throwable $e) {
        return;
    }
    foreach ($rows as $p) {
        $k = 'poller_off_' . $p['id'];
        $off = !poller_online($p);
        $was = setting($k, '0') === '1';
        if ($off === $was) {
            continue;
        }
        set_setting($k, $off ? '1' : '0');
        $msg = $off
            ? 'Poller "' . $p['name'] . '" has not reported since ' . $p['last_seen'] . ' – its devices are not checked'
            : 'Poller "' . $p['name'] . '" reports again';
        applog($off ? 'error' : 'info', 'config', $msg);
        poller_notify($off, $p['name'], $msg);
    }
}

function poller_notify($off, $name, $msg)
{
    $subj = ($off ? '[ALARM] ' : '[OK] ') . 'VM Monitor poller ' . $name;
    try {
        if (notify_on('email')) {
            send_mail(setting('alarm_contacts', ''), $subj, $msg);
        }
        if (notify_on('tg')) {
            tg_send(($off ? '🚨 ' : '✅ ') . $msg);
        }
        if (notify_on('wh')) {
            wh_send(['event' => 'poller', 'subject' => $subj, 'state' => $off ? 'offline' : 'online', 'poller' => $name, 'time' => date('c')], $msg);
        }
        if (notify_on('signal')) {
            signal_send($msg);
        }
    } catch (Throwable $e) {
        applog('warning', 'config', 'Poller notification failed: ' . $e->getMessage());
    }
}
