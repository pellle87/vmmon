<?php
// VM Monitor poller: runs ping, TCP and URL checks for the devices assigned to it on the VM Monitor server and reports the results over HTTPS.
// Environment: VMMON_URL (https://monitor.example.com), POLLER_KEY (from the Pollers page), POLLER_VERIFY_TLS=1|0, POLLER_DEBUG=1.
const POLLER_VERSION = '1.0';

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

$url = rtrim((string)getenv('VMMON_URL'), '/');
$key = trim((string)getenv('POLLER_KEY'));
$verify = getenv('POLLER_VERIFY_TLS') !== '0';
$debug = getenv('POLLER_DEBUG') === '1';
$okFile = sys_get_temp_dir() . '/vmmon-poller.ok';

if (in_array('--health', $argv, true)) {
    exit(is_file($okFile) && time() - filemtime($okFile) < 180 ? 0 : 1);
}
if ($url === '' || $key === '') {
    fwrite(STDERR, "VMMON_URL and POLLER_KEY must be set\n");
    exit(2);
}

function plog($m)
{
    fwrite(STDOUT, date('c') . ' poller: ' . $m . "\n");
    fflush(STDOUT);
}

function api($method, $path, $body = null)
{
    global $url, $key, $verify;
    $ch = curl_init($url . '/api/poller.php?' . $path . '&v=' . POLLER_VERSION);
    $h = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
    $o = [
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => 0,
        CURLOPT_SSL_VERIFYPEER => $verify,
        CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
    ];
    if ($method === 'POST') {
        $o[CURLOPT_POST] = 1;
        $o[CURLOPT_POSTFIELDS] = json_encode($body);
        $h[] = 'Content-Type: application/json';
    }
    $o[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $o);
    $r = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$code, json_decode((string)$r, true), $err];
}

function valid_host($h)
{
    return $h !== '' && $h[0] !== '-' && preg_match('/^[A-Za-z0-9._:\-\[\]]+$/', $h) === 1;
}

// Pings many hosts at the same time. Returns id => [ok, detail].
function ping_batch($jobs, $timeout = 2)
{
    $res = [];
    $run = [];
    $queue = $jobs;
    while ($queue || $run) {
        while ($queue && count($run) < 32) {
            $j = array_shift($queue);
            if (!valid_host($j['host'])) {
                $res[$j['id']] = [false, 'invalid address'];
                continue;
            }
            $cmd = 'ping -c 1 -W ' . (int)$timeout . ' ' . escapeshellarg($j['host']) . ' 2>&1';
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($p)) {
                $res[$j['id']] = [false, 'cannot run ping'];
                continue;
            }
            stream_set_blocking($pipes[1], false);
            $run[$j['id']] = [$p, $pipes, microtime(true), ''];
        }
        foreach ($run as $id => &$r) {
            $r[3] .= (string)stream_get_contents($r[1][1]);
            $st = proc_get_status($r[0]);
            if (!$st['running']) {
                $rc = $st['exitcode'];
                $r[3] .= (string)stream_get_contents($r[1][1]);
                fclose($r[1][1]);
                fclose($r[1][2]);
                proc_close($r[0]);
                if ($rc === 0) {
                    $ms = preg_match('/time[=<]([\d.]+)\s*ms/', $r[3], $m) ? round((float)$m[1]) : round((microtime(true) - $r[2]) * 1000);
                    $res[$id] = [true, $ms . ' ms'];
                } else {
                    $res[$id] = [false, 'no reply to ping (rc=' . $rc . ')'];
                }
                unset($run[$id]);
            } elseif (microtime(true) - $r[2] > $timeout + 3) {
                proc_terminate($r[0]);
                fclose($r[1][1]);
                fclose($r[1][2]);
                proc_close($r[0]);
                $res[$id] = [false, 'no reply to ping (timeout)'];
                unset($run[$id]);
            }
        }
        unset($r);
        if ($run) {
            usleep(20000);
        }
    }
    return $res;
}

// TCP connect to many ports at the same time (TLS services get a handshake afterwards). Returns id => [ok, detail].
function tcp_batch($jobs, $timeout = 3)
{
    $res = [];
    $socks = [];
    $t0 = [];
    foreach ($jobs as $j) {
        if (!valid_host($j['host']) || empty($j['port'])) {
            $res[$j['id']] = [false, 'invalid address or port'];
            continue;
        }
        $e = 0;
        $es = '';
        $s = @stream_socket_client('tcp://' . $j['host'] . ':' . (int)$j['port'], $e, $es, $timeout, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if (!$s) {
            $res[$j['id']] = [false, 'port ' . (int)$j['port'] . ': ' . ($es ?: 'connection failed') . ' (errno ' . $e . ')'];
            continue;
        }
        $socks[$j['id']] = $s;
        $t0[$j['id']] = microtime(true);
    }
    $byId = [];
    foreach ($jobs as $j) {
        $byId[$j['id']] = $j;
    }
    $deadline = microtime(true) + $timeout;
    while ($socks && microtime(true) < $deadline) {
        $w = array_values($socks);
        $r = null;
        $x = $w;
        if (@stream_select($r, $w, $x, 0, 200000) === false) {
            break;
        }
        foreach (array_merge($w, $x) as $s) {
            $id = array_search($s, $socks, true);
            if ($id === false) {
                continue;
            }
            $ms = round((microtime(true) - $t0[$id]) * 1000);
            // a refused connection also makes the socket writable: check that the peer exists
            $ok = @stream_socket_get_name($s, true) !== false;
            fclose($s);
            unset($socks[$id]);
            $res[$id] = $ok ? [true, $ms . ' ms'] : [false, 'port ' . (int)$byId[$id]['port'] . ': connection refused'];
        }
    }
    foreach ($socks as $id => $s) {
        fclose($s);
        $res[$id] = [false, 'port ' . (int)$byId[$id]['port'] . ': timeout'];
    }
    foreach ($jobs as $j) {
        if (!empty($j['tls']) && !empty($res[$j['id']][0])) {
            $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
            $t1 = microtime(true);
            $f = @stream_socket_client('ssl://' . $j['host'] . ':' . (int)$j['port'], $e, $es, $timeout, STREAM_CLIENT_CONNECT, $ctx);
            if ($f) {
                fclose($f);
                $res[$j['id']] = [true, round((microtime(true) - $t1) * 1000) . ' ms'];
            } else {
                $res[$j['id']] = [false, 'TLS handshake failed: ' . $es];
            }
        }
    }
    return $res;
}

// HTTP(S) checks at the same time, and certificate checks one by one.
function url_batch($jobs, $certDays)
{
    global $debug;
    $res = [];
    $mh = curl_multi_init();
    $hs = [];
    foreach ($jobs as $j) {
        $t = trim($j['target']);
        if ($j['kind'] === 'ssl') {
            $u = parse_url($t);
            $hh = $u['host'] ?? $t;
            $pp = $u['port'] ?? 443;
            $f = @stream_socket_client('ssl://' . $hh . ':' . $pp, $e, $es, 5, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false]]));
            if (!$f) {
                $res[$j['id']] = [false, 'TLS connection failed: ' . $es];
                continue;
            }
            $x = openssl_x509_parse(stream_context_get_params($f)['options']['ssl']['peer_certificate']);
            fclose($f);
            $dd = (int)floor(($x['validTo_time_t'] - time()) / 86400);
            $res[$j['id']] = [$dd >= $certDays, "valid for $dd more days"];
            continue;
        }
        if (!preg_match('~^https?://~i', $t)) {
            $res[$j['id']] = [false, 'invalid URL'];
            continue;
        }
        $ch = curl_init($t);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => 1, CURLOPT_MAXREDIRS => 5, CURLOPT_SSL_VERIFYPEER => 0, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
        curl_multi_add_handle($mh, $ch);
        $hs[$j['id']] = [$ch, $j];
    }
    do {
        $st = curl_multi_exec($mh, $active);
        if ($active) {
            curl_multi_select($mh, 1.0);
        }
    } while ($active && $st === CURLM_OK);
    foreach ($hs as $id => [$ch, $j]) {
        $b = (string)curl_multi_getcontent($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ms = round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
        $er = curl_error($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $ok = match ($j['kind']) {
            'status200' => $code === 200,
            'contains' => $code >= 200 && $code < 400 && stripos($b, (string)$j['param']) !== false,
            default => $code >= 200 && $code < 400,
        };
        $res[$id] = [$ok, "HTTP $code, $ms ms" . ($er ? " – $er" : '')];
    }
    curl_multi_close($mh);
    return $res;
}

// Runs the checks that are due.
function run_due($due, $cfg)
{
    $pings = [];
    $tcps = [];
    $urls = [];
    foreach ($due as $j) {
        if ($j['source'] === 'url') {
            $urls[] = $j;
        } elseif ($j['kind'] === 'ping') {
            $pings[] = $j;
        } else {
            $tcps[] = $j;
        }
    }
    $res = [];
    if ($pings) {
        $res = ping_batch($pings);
        // a device is reported down only after ping_fail_n missed pings in a row, one second apart
        for ($i = 1; $i < $cfg['ping_fail_n']; $i++) {
            $again = array_values(array_filter($pings, fn($j) => empty($res[$j['id']][0])));
            if (!$again) {
                break;
            }
            sleep(1);
            foreach (ping_batch($again) as $id => $r) {
                $res[$id] = $r;
            }
        }
    }
    if ($tcps) {
        $res += tcp_batch($tcps);
    }
    if ($urls) {
        $res += url_batch($urls, $cfg['cert_days']);
    }
    return $res;
}

plog('starting (version ' . POLLER_VERSION . ', server ' . $url . ')');
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $sg) {
        pcntl_signal($sg, function () use (&$stop) {
            $stop = true;
        });
    }
}

$jobs = [];
$cfg = ['ping_fail_n' => 3, 'cert_days' => 14];
$next = [];
$lastJobs = 0;
$pending = [];
$lastOk = 0;
$errShown = '';

while (!$stop) {
    try {
        if (time() - $lastJobs >= 60 || !$lastJobs) {
            [$code, $j, $err] = api('GET', 'a=jobs');
            if ($code === 200 && is_array($j['checks'] ?? null)) {
                $lastJobs = time();
                $jobs = [];
                foreach ($j['checks'] as $c) {
                    $jobs[$c['id']] = $c;
                }
                $cfg['ping_fail_n'] = max(1, min(10, (int)($j['ping_fail_n'] ?? 3)));
                $cfg['cert_days'] = max(1, (int)($j['cert_days'] ?? 14));
                foreach (array_keys($next) as $id) {
                    if (!isset($jobs[$id])) {
                        unset($next[$id]);
                    }
                }
                touch($okFile);
                if ($errShown !== '') {
                    plog('connected again');
                    $errShown = '';
                }
                plog(count($jobs) . ' checks');
            } else {
                $lastJobs = time() - 50;
                $m = $code === 401 ? 'the key is not accepted (HTTP 401)' : ($err ?: 'HTTP ' . $code);
                if ($m !== $errShown) {
                    plog('ERROR: cannot get the check list: ' . $m);
                    $errShown = $m;
                }
            }
        }
        $due = [];
        foreach ($jobs as $id => $c) {
            if (($next[$id] ?? 0) <= time()) {
                $due[] = $c;
                $next[$id] = time() + max(10, (int)$c['interval']);
            }
        }
        if ($due) {
            foreach (run_due($due, $cfg) as $id => $r) {
                $pending[] = ['id' => $id, 'ok' => (bool)$r[0], 'detail' => (string)$r[1], 'value' => null];
                if ($debug) {
                    plog('check ' . $id . ': ' . ($r[0] ? 'up' : 'down') . ' ' . $r[1]);
                }
            }
        }
        if ($pending) {
            [$code, $j, $err] = api('POST', 'a=results', ['version' => POLLER_VERSION, 'results' => array_slice($pending, 0, 1000)]);
            if ($code === 200) {
                $pending = array_slice($pending, 1000);
                touch($okFile);
            } else {
                // keep the results for the next attempt (at most 5000)
                if (count($pending) > 5000) {
                    $pending = array_slice($pending, -5000);
                }
                $m = $err ?: 'HTTP ' . $code;
                if ($m !== $errShown) {
                    plog('ERROR: cannot send results: ' . $m);
                    $errShown = $m;
                }
            }
        }
    } catch (Throwable $e) {
        plog('ERROR: ' . $e->getMessage());
        sleep(5);
    }
    sleep(1);
}
plog('stopping');
