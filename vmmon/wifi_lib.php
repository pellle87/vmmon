<?php
// Wireless clients and per-SSID statistics for several vendors (SNMP).
// Every driver returns the same shape as nw_wifi():
//   ['clients'=>int,'ssids'=>[['n'=>ssid,'c'=>clients,'r'=>'','ch'=>null]],'radios'=>[],'cl'=>[client, ...]]
// A client is ['m'=>mac,'ip'=>ip,'n'=>name,'s'=>ssid,'ap'=>ap name,'sig'=>dBm|null,'rx'=>bytes|null,'tx'=>bytes|null].

const WIFI_MAX_CLIENTS = 1500;

// Turns an SNMP value or an OID suffix into a MAC address (aa:bb:cc:dd:ee:ff). '' when it is not a MAC address.
function wf_mac($v)
{
    $v = trim((string)$v, "\" \r\n\t");
    if (preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/', $v, $m)) {
        $o = [];
        for ($i = 1; $i <= 6; $i++) {
            if ((int)$m[$i] > 255) {
                return '';
            }
            $o[] = sprintf('%02x', (int)$m[$i]);
        }
        return implode(':', $o);
    }
    $x = strtolower(preg_replace('/[^0-9a-f]/i', '', (string)preg_replace('/^Hex-STRING:/i', '', $v)));
    if (strlen($x) !== 12) {
        return '';
    }
    return implode(':', str_split($x, 2));
}

// The first six sub-identifiers of an index as a MAC address.
function wf_idx_mac($idx)
{
    $p = explode('.', (string)$idx);
    return count($p) >= 6 ? wf_mac(implode('.', array_slice($p, 0, 6))) : '';
}

function wf_str($v)
{
    $v = trim((string)$v, "\" \r\n\t");
    return mb_substr(preg_replace('/[\x00-\x1f]/', '', $v), 0, 64);
}

function wf_num($v)
{
    $v = trim((string)$v, "\" \r\n\t");
    return is_numeric($v) ? (float)$v : null;
}

// Reads one column: index (suffix after the column OID) => value.
function wf_col($h, $g, $oid)
{
    $r = bmc_tbl($h, $g, $oid);
    return is_array($r) ? $r : [];
}

// Builds the common result from a finished client list and, optionally, SSID names that have no clients.
function wf_build($clients, $ssidNames = [])
{
    $cnt = [];
    foreach ($ssidNames as $n) {
        $cnt[$n] = 0;
    }
    foreach ($clients as $c) {
        $k = (string)$c['s'];
        $cnt[$k] = ($cnt[$k] ?? 0) + 1;
    }
    arsort($cnt);
    $ss = [];
    foreach ($cnt as $n => $c) {
        $ss[] = ['n' => (string)$n, 'c' => $c, 'r' => '', 'ch' => null];
    }
    return ['clients' => count($clients), 'ssids' => $ss, 'radios' => [], 'cl' => array_slice($clients, 0, WIFI_MAX_CLIENTS)];
}

// Aruba Instant (virtual controller), AI-AP-MIB 1.3.6.1.4.1.14823.2.3.3.1
function wf_aruba($h, $g)
{
    $b = '1.3.6.1.4.1.14823.2.3.3.1.';
    $cm = wf_col($h, $g, $b . '2.4.1.1');
    if (!$cm) {
        return null;
    }
    $bssid = wf_col($h, $g, $b . '2.4.1.2');
    $ip = wf_col($h, $g, $b . '2.4.1.3');
    $apip = wf_col($h, $g, $b . '2.4.1.4');
    $nm = wf_col($h, $g, $b . '2.4.1.5');
    $snr = wf_col($h, $g, $b . '2.4.1.7');
    $tx = wf_col($h, $g, $b . '2.4.1.9');
    $rx = wf_col($h, $g, $b . '2.4.1.13');
    // BSSID => ESSID
    $essid = [];
    $wb = wf_col($h, $g, $b . '2.3.1.4');
    $we = wf_col($h, $g, $b . '2.3.1.3');
    foreach ($wb as $i => $bs) {
        $mac = wf_mac($bs);
        if ($mac !== '' && isset($we[$i])) {
            $essid[$mac] = wf_str($we[$i]);
        }
    }
    // AP IP => AP name
    $apn = [];
    $ai = wf_col($h, $g, $b . '2.1.1.3');
    $an = wf_col($h, $g, $b . '2.1.1.2');
    foreach ($ai as $i => $a) {
        $apn[trim((string)$a)] = wf_str($an[$i] ?? '');
    }
    $cl = [];
    foreach ($cm as $i => $x) {
        $bs = wf_mac($bssid[$i] ?? '');
        $api = trim((string)($apip[$i] ?? ''), "\" ");
        $cl[] = [
            'm' => wf_mac($x) ?: wf_idx_mac($i),
            'ip' => wf_str($ip[$i] ?? ''),
            'n' => wf_str($nm[$i] ?? ''),
            's' => $essid[$bs] ?? '',
            'ap' => $apn[$api] ?? $api,
            'sig' => null,
            'snr' => wf_num($snr[$i] ?? null),
            'rx' => wf_num($rx[$i] ?? null),
            'tx' => wf_num($tx[$i] ?? null),
        ];
    }
    $names = array_values(array_unique(array_filter($essid, fn($x) => $x !== '')));
    return wf_build($cl, $names);
}

// Ruckus ZoneDirector / Unleashed, RUCKUS-ZD-WLAN-MIB 1.3.6.1.4.1.25053.1.2.2.1.1
function wf_ruckus($h, $g)
{
    $b = '1.3.6.1.4.1.25053.1.2.2.1.1.';
    $sm = wf_col($h, $g, $b . '3.1.1.1');
    if (!$sm) {
        return null;
    }
    $apm = wf_col($h, $g, $b . '3.1.1.2');
    $ss = wf_col($h, $g, $b . '3.1.1.4');
    $us = wf_col($h, $g, $b . '3.1.1.5');
    $ip = wf_col($h, $g, $b . '3.1.1.8');
    $rx = wf_col($h, $g, $b . '3.1.1.11');
    $tx = wf_col($h, $g, $b . '3.1.1.13');
    $sg = wf_col($h, $g, $b . '3.1.1.81');
    // AP MAC => name
    $apn = [];
    $am = wf_col($h, $g, $b . '2.1.1.1');
    $an = wf_col($h, $g, $b . '2.1.1.2');
    foreach ($am as $i => $m) {
        $apn[wf_mac($m)] = wf_str($an[$i] ?? '');
    }
    $cl = [];
    foreach ($sm as $i => $x) {
        $ap = wf_mac($apm[$i] ?? '');
        $sig = wf_num($sg[$i] ?? null);
        $cl[] = [
            'm' => wf_mac($x) ?: wf_idx_mac($i),
            'ip' => wf_str($ip[$i] ?? ''),
            'n' => wf_str($us[$i] ?? ''),
            's' => wf_str($ss[$i] ?? ''),
            'ap' => ($apn[$ap] ?? '') !== '' ? $apn[$ap] : $ap,
            'sig' => $sig !== null && $sig < 0 ? $sig : null,
            'rx' => wf_num($rx[$i] ?? null),
            'tx' => wf_num($tx[$i] ?? null),
        ];
    }
    $names = array_values(array_filter(wf_col($h, $g, $b . '1.1.1.1.1'), fn($x) => trim((string)$x) !== ''));
    return wf_build($cl, array_map('wf_str', $names));
}

// Cisco AireOS controller, AIRESPACE-WIRELESS-MIB 1.3.6.1.4.1.14179.2
function wf_cisco($h, $g)
{
    $b = '1.3.6.1.4.1.14179.2.';
    $ip = wf_col($h, $g, $b . '1.4.1.2');
    $us = wf_col($h, $g, $b . '1.4.1.3');
    $ap = wf_col($h, $g, $b . '1.4.1.4');
    $ss = wf_col($h, $g, $b . '1.4.1.7');
    if (!$ss && !$ap) {
        return null;
    }
    $apn = [];
    foreach (wf_col($h, $g, $b . '2.1.1.3') as $i => $n) {
        $apn[wf_idx_mac($i)] = wf_str($n);
    }
    $keys = array_keys($ss ?: $ap);
    $cl = [];
    foreach ($keys as $i) {
        $a = wf_mac($ap[$i] ?? '');
        $cl[] = [
            'm' => wf_idx_mac($i),
            'ip' => wf_str($ip[$i] ?? ''),
            'n' => wf_str($us[$i] ?? ''),
            's' => wf_str($ss[$i] ?? ''),
            'ap' => ($apn[$a] ?? '') !== '' ? $apn[$a] : $a,
            'sig' => null,
            'rx' => null,
            'tx' => null,
        ];
    }
    $names = array_map('wf_str', wf_col($h, $g, $b . '1.1.1.2'));
    return wf_build($cl, array_values(array_filter($names, fn($x) => $x !== '')));
}

// Drivers in the order they are tried for a vendor. Other vendors (for example Ruckus, which has no type of its own) try all of them once.
function wf_drivers($vendor)
{
    $all = ['aruba', 'ruckus', 'cisco'];
    $map = ['hp' => ['aruba'], 'aosc' => ['aruba'], 'cisco' => ['cisco']];
    return $map[$vendor] ?? $all;
}

// Returns the wireless data of a controller or access point, or null when no driver gets an answer.
// $known is the driver that worked last time (it is tried first and the others are only tried again when $retry is true).
function wf_collect($h, $g, $vendor, $known = '', $retry = true)
{
    snmp_set_valueretrieval(SNMP_VALUE_PLAIN);
    snmp_set_quick_print(true);
    $fn = ['aruba' => 'wf_aruba', 'ruckus' => 'wf_ruckus', 'cisco' => 'wf_cisco'];
    $order = wf_drivers($vendor);
    if ($known !== '' && isset($fn[$known])) {
        $order = $retry ? array_values(array_unique(array_merge([$known], $order))) : [$known];
    } elseif (!$retry) {
        return null;
    }
    foreach ($order as $d) {
        try {
            $r = $fn[$d]($h, $g);
        } catch (Throwable $e) {
            $r = null;
        }
        if (is_array($r)) {
            $r['drv'] = $d;
            return $r;
        }
    }
    return null;
}

// Writes a 5-minute bucket per SSID ('' = all clients on the device).
function wf_hist($serverId, $wifi)
{
    if (!is_array($wifi) || !isset($wifi['clients'])) {
        return;
    }
    $rows = [['', (int)$wifi['clients']]];
    foreach ($wifi['ssids'] ?? [] as $x) {
        if (($x['n'] ?? '') !== '') {
            $rows[] = [mb_substr((string)$x['n'], 0, 64), (int)$x['c']];
        }
    }
    try {
        $st = db()->prepare('INSERT INTO wifi_hist(server_id,ssid,bk,n,c_sum,c_max) VALUES(?,?,FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP()/300)*300),1,?,?) ON DUPLICATE KEY UPDATE n=n+1,c_sum=c_sum+VALUES(c_sum),c_max=GREATEST(c_max,VALUES(c_max))');
        foreach ($rows as [$ssid, $c]) {
            $st->execute([(int)$serverId, $ssid, $c, $c]);
        }
    } catch (Throwable $e) {
        // the table is missing until the 4.28 SQL has run
    }
}

// ---- UniFi client list through the controller API ---------------------------------------------------------------
// Settings: unifi_on, unifi_url (host or host:port), unifi_site, unifi_verify, unifi_key (API key, encrypted) or
// unifi_user + unifi_pass (encrypted). The result is cached in the table wifi_cache under the key 'unifi'.

function wf_unifi_cfg()
{
    $u = trim((string)setting('unifi_url', ''));
    if (setting('unifi_on', '0') !== '1' || $u === '') {
        return null;
    }
    $u = preg_replace('~^https?://~i', '', $u);
    $u = rtrim(explode('/', $u)[0], '/');
    if ($u === '' || !preg_match('/^[A-Za-z0-9._:\[\]-]+$/', $u)) {
        return null;
    }
    $site = preg_replace('/[^A-Za-z0-9_-]/', '', (string)setting('unifi_site', 'default')) ?: 'default';
    return [
        'base' => 'https://' . $u,
        'site' => $site,
        'verify' => setting('unifi_verify', '0') === '1',
        'key' => secret('unifi_key'),
        'user' => (string)setting('unifi_user', ''),
        'pass' => secret('unifi_pass'),
    ];
}

// One request. $ch is reused so that the login cookie is kept. Returns [http code, decoded JSON|null, error].
function wf_http($ch, &$cfg, $path, $body = null, $headers = [])
{
    if (!empty($cfg['_ck'])) {
        $pairs = [];
        foreach ($cfg['_ck'] as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        $headers[] = 'Cookie: ' . implode('; ', $pairs);
    }
    if (!empty($cfg['_csrf'])) {
        $headers[] = 'X-CSRF-Token: ' . $cfg['_csrf'];
    }
    curl_setopt_array($ch, [
        CURLOPT_URL => $cfg['base'] . $path,
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => 0,
        CURLOPT_SSL_VERIFYPEER => $cfg['verify'] ? 1 : 0,
        CURLOPT_SSL_VERIFYHOST => $cfg['verify'] ? 2 : 0,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$cfg) {
            if (preg_match('/^set-cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) {
                $cfg['_ck'][$m[1]] = $m[2];
            } elseif (preg_match('/^x-(?:updated-)?csrf-token:\s*(\S+)/i', $line, $m)) {
                $cfg['_csrf'] = $m[1];
            }
            return strlen($line);
        },
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers, $body !== null ? ['Content-Type: application/json'] : []),
        CURLOPT_POST => $body !== null,
        CURLOPT_POSTFIELDS => $body !== null ? json_encode($body) : null,
    ]);
    if ($body === null) {
        curl_setopt($ch, CURLOPT_HTTPGET, true);
    }
    $r = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($r === false) {
        return [0, null, curl_error($ch) ?: 'no response'];
    }
    return [$code, json_decode($r, true), null];
}

// Converts rows from the legacy endpoint stat/sta.
function wf_unifi_rows($rows, $apn)
{
    $cl = [];
    foreach ($rows as $x) {
        if (!is_array($x) || !empty($x['is_wired'])) {
            continue;
        }
        $ap = strtolower((string)($x['ap_mac'] ?? ''));
        $sig = isset($x['signal']) ? (float)$x['signal'] : (isset($x['rssi']) ? (float)$x['rssi'] - 95 : null);
        $cl[] = [
            'm' => wf_mac($x['mac'] ?? ''),
            'ip' => wf_str($x['ip'] ?? ($x['last_ip'] ?? '')),
            'n' => wf_str($x['name'] ?? ($x['hostname'] ?? '')),
            's' => wf_str($x['essid'] ?? ''),
            'ap' => $apn[$ap] ?? $ap,
            'sig' => $sig !== null && $sig < 0 ? $sig : null,
            'rx' => isset($x['tx_bytes']) ? (float)$x['tx_bytes'] : null,
            'tx' => isset($x['rx_bytes']) ? (float)$x['rx_bytes'] : null,
        ];
    }
    return $cl;
}

// Returns [clients, error].
function wf_unifi_fetch($cfg)
{
    if (!function_exists('curl_init')) {
        return [[], 'PHP curl missing'];
    }
    $ch = curl_init();
    try {
        $site = $cfg['site'];
        $prefix = '/proxy/network';
        $hdr = [];
        if ($cfg['user'] !== '' && $cfg['pass'] !== '') {
            [$c, $j, $e] = wf_http($ch, $cfg, '/api/auth/login', ['username' => $cfg['user'], 'password' => $cfg['pass'], 'rememberMe' => false]);
            if ($c === 404) {
                // classic controller (not UniFi OS)
                [$c, $j, $e] = wf_http($ch, $cfg, '/api/login', ['username' => $cfg['user'], 'password' => $cfg['pass']]);
                $prefix = '';
            }
            if ($c < 200 || $c >= 300) {
                return [[], $e ?: 'login HTTP ' . $c];
            }
        } elseif ($cfg['key'] !== '') {
            $hdr = ['X-API-KEY: ' . $cfg['key']];
        } else {
            return [[], 'no API key or user'];
        }
        // The legacy API wants the internal site name (often "default"), not the name shown in the interface.
        [$cs, $js] = wf_http($ch, $cfg, $prefix . '/api/self/sites', null, $hdr);
        if ($cs === 200 && is_array($js['data'] ?? null) && $js['data']) {
            $pick = null;
            foreach ($js['data'] as $x) {
                if (strcasecmp((string)($x['name'] ?? ''), $site) === 0 || strcasecmp((string)($x['desc'] ?? ''), $site) === 0) {
                    $pick = $x;
                }
            }
            if ($pick === null && count($js['data']) === 1) {
                $pick = $js['data'][0];
            }
            if ($pick !== null) {
                $site = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$pick['name']) ?: $site;
            }
        }
        [$c, $j, $e] = wf_http($ch, $cfg, $prefix . '/api/s/' . $site . '/stat/sta', null, $hdr);
        if ($c === 200 && isset($j['data']) && is_array($j['data'])) {
            $apn = [];
            [$c2, $j2] = wf_http($ch, $cfg, $prefix . '/api/s/' . $site . '/stat/device', null, $hdr);
            foreach (($c2 === 200 && is_array($j2['data'] ?? null)) ? $j2['data'] : [] as $d) {
                $apn[strtolower((string)($d['mac'] ?? ''))] = wf_str($d['name'] ?? '');
            }
            return [wf_unifi_rows($j['data'], $apn), ''];
        }
        if ($e !== null) {
            return [[], $e];
        }
        if ($hdr === []) {
            return [[], 'stat/sta HTTP ' . $c . (!empty($j['meta']['msg']) ? ' (' . wf_str($j['meta']['msg']) . ')' : '') . ' [site ' . $site . ', ' . ($prefix === '' ? 'classic' : 'UniFi OS') . ']'];
        }
        // API key without access to the legacy endpoint: the Integration API has the client list, but without SSID and signal.
        [$c, $j, $e] = wf_http($ch, $cfg, '/proxy/network/integration/v1/sites', null, $hdr);
        if ($c !== 200 || !is_array($j['data'] ?? null) || !$j['data']) {
            return [[], 'Integration API HTTP ' . $c . ($e ? ' ' . $e : '')];
        }
        $sid = (string)$j['data'][0]['id'];
        foreach ($j['data'] as $s) {
            if (strcasecmp((string)($s['internalReference'] ?? ''), $site) === 0 || strcasecmp((string)($s['name'] ?? ''), $cfg['site']) === 0) {
                $sid = (string)$s['id'];
            }
        }
        $cl = [];
        for ($off = 0; $off < WIFI_MAX_CLIENTS; $off += 200) {
            [$c, $j, $e] = wf_http($ch, $cfg, '/proxy/network/integration/v1/sites/' . rawurlencode($sid) . '/clients?limit=200&offset=' . $off, null, $hdr);
            if ($c !== 200 || !is_array($j['data'] ?? null)) {
                return [$cl, 'clients HTTP ' . $c];
            }
            foreach ($j['data'] as $x) {
                if (strtoupper((string)($x['type'] ?? '')) !== 'WIRELESS') {
                    continue;
                }
                $cl[] = ['m' => wf_mac($x['macAddress'] ?? ''), 'ip' => wf_str($x['ipAddress'] ?? ''), 'n' => wf_str($x['name'] ?? ''), 's' => '', 'ap' => '', 'sig' => null, 'rx' => null, 'tx' => null];
            }
            if (count($j['data']) < 200) {
                break;
            }
        }
        return [$cl, ''];
    } catch (Throwable $e) {
        return [[], substr($e->getMessage(), 0, 150)];
    } finally {
        curl_close($ch);
    }
}

function wf_cache_get($k)
{
    try {
        $st = db()->prepare('SELECT v FROM wifi_cache WHERE k=?');
        $st->execute([$k]);
        $v = json_decode((string)$st->fetchColumn(), true);
        return is_array($v) ? $v : null;
    } catch (Throwable $e) {
        return null;
    }
}

function wf_cache_set($k, $v)
{
    db()->prepare('INSERT INTO wifi_cache(k,v,ts) VALUES(?,?,UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE v=VALUES(v),ts=VALUES(ts)')->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
}

// Called by the worker: reads the client list every two minutes (or at once with $force).
function wf_unifi_auto($force = false)
{
    $cfg = wf_unifi_cfg();
    if ($cfg === null) {
        return null;
    }
    $old = wf_cache_get('unifi');
    if (!$force && $old && time() - (int)($old['ts'] ?? 0) < 120) {
        return null;
    }
    [$cl, $err] = wf_unifi_fetch($cfg);
    $res = ['ts' => time(), 'err' => $err, 'cl' => array_slice($cl, 0, WIFI_MAX_CLIENTS)];
    wf_cache_set('unifi', $res);
    if ($err !== '' && (($old['err'] ?? '') === '')) {
        applog('warning', 'snmp', 'UniFi client list: ' . $err);
    }
    return $res;
}
