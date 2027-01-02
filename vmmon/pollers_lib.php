<?php
// Remote pollers: a small poller at another site runs ping, TCP and URL checks for the devices assigned to it and reports the results
// to api/poller.php over HTTPS with its own key. Devices with servers.poller_id set are skipped by the central worker for those checks.

// Default number of minutes without a report before a poller counts as offline (per poller: pollers.alert_min).
const POLLER_OFFLINE_MIN = 3;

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

// Minutes without a report after which the poller counts as offline (and, if alarms are on, an alarm is sent).
function poller_limit_min($p)
{
    $m = (int)($p['alert_min'] ?? POLLER_OFFLINE_MIN);
    return $m > 0 ? $m : POLLER_OFFLINE_MIN;
}

function poller_online($p)
{
    return !empty($p['last_seen']) && time() - strtotime($p['last_seen']) < poller_limit_min($p) * 60;
}

// Called by the worker: one alarm when a poller has not reported for alert_min minutes, optional reminders
// every repeat_min minutes while it is offline, and one message when it is back. alert_min = 0 switches the alarm off.
function pollers_watch()
{
    static $last = 0;
    if (time() - $last < 30) {
        return;
    }
    $last = time();
    try {
        $rows = db()->query('SELECT * FROM pollers WHERE last_seen IS NOT NULL')->fetchAll();
    } catch (Throwable $e) {
        return;
    }
    foreach ($rows as $p) {
        $k = 'poller_off_' . $p['id'];
        $kt = 'poller_off_ts_' . $p['id'];
        $alarmOn = (int)$p['enabled'] === 1 && (int)($p['alert_min'] ?? POLLER_OFFLINE_MIN) > 0;
        $off = $alarmOn && !poller_online($p);
        $was = setting($k, '0') === '1';
        $mins = (int)floor((time() - strtotime($p['last_seen'])) / 60);
        if ($off && !$was) {
            set_setting($k, '1');
            set_setting($kt, (string)time());
            $msg = sprintf(t('Poller "%s" har inte rapporterat på %d min (senast %s) – dess enheter kontrolleras inte', 'Poller "%s" has not reported for %d min (last %s) – its devices are not checked'), $p['name'], $mins, $p['last_seen']);
            applog('error', 'config', $msg);
            poller_notify('alarm', $p, $msg);
        } elseif ($off && $was) {
            $rep = (int)($p['repeat_min'] ?? 0);
            if ($rep > 0 && time() - (int)setting($kt, '0') >= $rep * 60) {
                set_setting($kt, (string)time());
                $msg = sprintf(t('Poller "%s" är fortfarande offline (%d min sedan senaste rapport)', 'Poller "%s" is still offline (%d min since the last report)'), $p['name'], $mins);
                applog('error', 'config', $msg);
                poller_notify('repeat', $p, $msg);
            }
        } elseif (!$off && $was) {
            set_setting($k, '0');
            if ($alarmOn) {
                $msg = sprintf(t('Poller "%s" rapporterar igen', 'Poller "%s" reports again'), $p['name']);
                applog('info', 'config', $msg);
                poller_notify('ok', $p, $msg);
            }
        }
    }
}

// Sends to every channel that is set up and not switched off. $ev is alarm, repeat or ok. Returns the result per channel.
function poller_notify($ev, $p, $msg)
{
    $ok = $ev === 'ok';
    $subj = ($ok ? '[OK] ' : '[ALARM] ') . 'VM Monitor poller ' . $p['name'];
    $cfg = notify_cfg();
    $res = [];
    $add = function ($label, $e) use (&$res) {
        $res[] = $label . ': ' . ($e ?: 'OK');
    };
    try {
        if (!empty($cfg['email'])) {
            $add('Email', send_mail(setting('alarm_contacts', ''), $subj, $msg));
        }
        if (!empty($cfg['tg'])) {
            $add('Telegram', tg_send(($ok ? '✅ ' : '🚨 ') . $msg));
        }
        if (!empty($cfg['wh'])) {
            $add('Webhook', wh_send(['event' => 'poller', 'subject' => $subj, 'state' => $ok ? 'online' : 'offline', 'poller' => $p['name'], 'time' => date('c')], $msg));
        }
        if (!empty($cfg['signal'])) {
            $add('Signal', signal_send($msg));
        }
        if (!empty($cfg['sms'])) {
            $add('SMS', sms_send($subj));
        }
        if (!empty($cfg['ntfy'])) {
            $add('ntfy', ntfy_send($subj, $msg, $ev));
        }
        if (!empty($cfg['push'])) {
            $add('Push', push_send($subj, $msg, $ev, 'pollers.php'));
        }
        if (!empty($cfg['hd'])) {
            $add('Helpdesk', hd_send('poller-' . (int)$p['id'], $ev, $subj, $msg));
        }
    } catch (Throwable $e) {
        $res[] = 'Error: ' . $e->getMessage();
    }
    $bad = array_filter($res, fn($x) => !preg_match('/: OK$/', $x));
    applog($bad ? 'error' : 'info', 'notify', 'poller ' . $p['name'] . ': ' . ($res ? implode(', ', $res) : 'no channel configured'));
    return $res;
}
