<?php
// Include-only file: not meant to be requested directly.
if(!defined('VMMON_VERSION')){
    http_response_code(404);
    exit;
}
// Firewall and router APIs: OPNsense, pfSense (REST API v2 package), OpenWrt (ubus over HTTP) and FortiGate (REST API).
//
// The connection is stored in servers.nw_conn under the key "fw":
//   key    API key / token / user name (encrypted with secret_enc)
//   secret API secret / password (encrypted, only used by OPNsense and OpenWrt)
//   port   TCP port
//   https  1 = HTTPS, 0 = plain HTTP (OpenWrt only)
//   verify 1 = verify the TLS certificate
//   off    1 = the API is paused
//
// The API adds to what SNMP reports (version, uptime, gateways, VPN tunnels, update status) and can also be used
// alone when SNMP is switched off for the device. A failing API never breaks the SNMP poll: it only adds a failed
// "api" row to the health list.

// Definitions of the supported devices. The array key is the device type (servers.nw_type).
function fw_defs()
{
    return [
    'opnsense' => [
        'label' => 'OPNsense API',
            'port' => 443,
            'https' => 1,
            'key_ph' => t('API-nyckel', 'API key'),
            'secret_ph' => t('API-hemlighet', 'API secret'),
            'help' => t(
            'Skapa under System → Åtkomst → Användare → API-nycklar i OPNsense. Användaren behöver behörighet till diagnostik, gateways och firmware.',
                'Create under System → Access → Users → API keys in OPNsense. The user needs access to diagnostics, gateways and firmware.'
            ),
        ],
        'pfsense' => [
        'label' => 'pfSense API',
            'port' => 443,
            'https' => 1,
            'key_ph' => t('API-nyckel (REST API v2)', 'API key (REST API v2)'),
            'secret_ph' => '',
            'help' => t(
            'Kräver paketet pfSense REST API (v2) som är installerat separat i pfSense. Skapa nyckeln under System → REST API → Keys.',
                'Requires the separately installed pfSense REST API (v2) package. Create the key under System → REST API → Keys.'
            ),
        ],
        'openwrt' => [
        'label' => 'OpenWrt API',
            'port' => 80,
            'https' => 0,
            'key_ph' => t('Användare (till exempel root)', 'User (for example root)'),
            'secret_ph' => t('Lösenord', 'Password'),
            'help' => t(
            'Använder ubus över HTTP (LuCI, paketet uhttpd-mod-ubus). Ange port eller https:port, till exempel 80 eller https:443.',
                'Uses ubus over HTTP (LuCI, the uhttpd-mod-ubus package). Enter a port or https:port, for example 80 or https:443.'
            ),
        ],
        'unifi' => [
        'label' => 'UniFi Network API',
            'port' => 443,
            'https' => 1,
            'key_ph' => t('API-nyckel (Network-appen)', 'API key (Network application)'),
            'secret_ph' => '',
            'help' => t(
            'Gäller UniFi Network 9 eller senare. Skapa nyckeln i Network-appen under Settings → Control Plane → Integrations (Create API Key). Ange gatewayens adress (UDM, Cloud Gateway eller kontrollern). Används för att blockera adresser (zonbaserad brandvägg).',
                'For UniFi Network 9 or later. Create the key in the Network application under Settings → Control Plane → Integrations (Create API Key). Enter the address of the gateway (UDM, Cloud Gateway or the controller). Used to block addresses (zone-based firewall).'
            ),
        ],
        'fortigate' => [
        'label' => 'FortiGate API',
            'port' => 443,
            'https' => 1,
            'key_ph' => t('API-token', 'API token'),
            'secret_ph' => '',
            'help' => t(
            'Skapa en REST API-administratör under System → Administrators och kopiera token. Begränsa gärna med Trusted Hosts till VM Monitors adress. Skrivskyddad profil räcker.',
                'Create a REST API administrator under System → Administrators and copy the token. Limit it with Trusted Hosts to the VM Monitor address. A read-only profile is enough.'
            ),
        ],
    ];
}

// Definition for a device type, or null if the type has no API support.
function fw_def($nwType)
{
    return fw_defs()[(string)$nwType] ?? null;
}

// Is the API configured and switched on?
function fw_on($cn)
{
    return !empty($cn['fw']['key']) && empty($cn['fw']['off']);
}

// Reads the "port" field: "443", "https:8443" or "http:8080". Returns [port, https|null].
function fw_parse_port($raw, $def)
{
    $raw = strtolower(trim((string)$raw));
    $https = null;
    if (strpos($raw, 'https:') === 0) {
        $https = 1;
    } elseif (strpos($raw, 'http:') === 0) {
        $https = 0;
    }
    $port = (int)preg_replace('/\D/', '', $raw);
    return [$port ?: (int)$def['port'], $https];
}

function fw_conn_load($id)
{
    $q = db()->prepare('SELECT nw_conn FROM servers WHERE id=?');
    $q->execute([(int)$id]);
    return json_decode((string)$q->fetchColumn(), true) ?: [];
}

function fw_conn_store($id, $cn)
{
    db()->prepare('UPDATE servers SET nw_conn=?,nw_poll=NULL WHERE id=?')->execute([json_encode($cn), (int)$id]);
}

// Saves the connection from the form. Returns false if required fields are missing.
function fw_save_conn($id, $nwType)
{
    $def = fw_def($nwType);
    if (!$def) {
        return false;
    }
    $cn = fw_conn_load($id);
    $c = $cn['fw'] ?? [];
    $key = trim($_POST['fw_key'] ?? '');
    if ($key !== '' && $key !== '********') {
        $c['key'] = secret_enc($key);
    }
    $secret = trim($_POST['fw_secret'] ?? '');
    if ($secret !== '' && $secret !== '********') {
        $c['secret'] = secret_enc($secret);
    }
    [$port, $https] = fw_parse_port($_POST['fw_port'] ?? '', $def);
    $c['port'] = $port;
    $c['https'] = $https ?? (int)$def['https'];
    $c['verify'] = !empty($_POST['fw_verify']) ? 1 : 0;
    $wan = trim((string)($_POST['fw_wan'] ?? ''));
    $c['wan'] = preg_match('/^[A-Za-z0-9_.\-]{1,30}$/', $wan) ? $wan : '';
    if (empty($c['key'])) {
        return false;
    }
    if ($nwType !== 'opnsense' && $nwType !== 'openwrt') {
        unset($c['secret']);
    } elseif (empty($c['secret'])) {
        return false;
    }
    $cn['fw'] = $c;
    fw_conn_store($id, $cn);
    return true;
}

function fw_del_conn($id)
{
    $cn = fw_conn_load($id);
    unset($cn['fw']);
    fw_conn_store($id, $cn);
}

function fw_toggle_conn($id)
{
    $cn = fw_conn_load($id);
    if (!empty($cn['fw'])) {
        if (empty($cn['fw']['off'])) {
            $cn['fw']['off'] = 1;
        } else {
            unset($cn['fw']['off']);
        }
        fw_conn_store($id, $cn);
    }
}

// Logs state changes for the API (gives uptime statistics via check_events, label = name of the API).
function fw_event($s, $state, $err = '')
{
    $label = fw_def($s['nw_type'])['label'] ?? 'API';
    try {
        $q = db()->prepare("SELECT status FROM check_events WHERE server_id=? AND check_id IS NULL AND svc=0 AND label=? ORDER BY id DESC LIMIT 1");
        $q->execute([$s['id'], $label]);
        $old = $q->fetchColumn();
        if ($old === false) {
            if ($state === 'up') {
                return;
            }
        } elseif ($old === $state) {
            return;
        }
        applog(
        $state === 'down' ? 'warning' : 'info',
            'snmp',
            $s['name'] . ' (' . $label . '): ' . ($state === 'down' ? 'not responding – ' . $err : 'responding again')
        );
        db()->prepare("INSERT INTO check_events(check_id,server_id,server_name,svc,label,target,status,detail) VALUES(NULL,?,?,0,?,'',?,?)")
        ->execute([$s['id'], $s['name'], $label, $state, substr((string)$err, 0, 250)]);
    } catch (Throwable $e) {
    }
}

// ---- HTTP -------------------------------------------------------------------------------------------------------

// One request. $o: method (GET, POST, PUT, PATCH, DELETE), headers, body (array, sent as JSON), basic ("user:password"), timeout.
// Returns [decoded JSON | null, error text | null, HTTP status code].
function fw_http($url, $c, $o = [])
{
    $verify = !empty($c['verify']);
    $ch = curl_init($url);
    $headers = array_merge(['Accept: application/json'], $o['headers'] ?? []);
    $opt = [
    CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_TIMEOUT => $o['timeout'] ?? 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => $verify ? 1 : 0,
        CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        CURLOPT_FOLLOWLOCATION => 0,
    ];
    if (!empty($o['basic'])) {
        $opt[CURLOPT_USERPWD] = $o['basic'];
        $opt[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
    }
    $method = strtoupper($o['method'] ?? (isset($o['body']) ? 'POST' : 'GET'));
    if ($method !== 'GET') {
        $opt[CURLOPT_CUSTOMREQUEST] = $method;
    }
    if (isset($o['body'])) {
        $opt[CURLOPT_POSTFIELDS] = json_encode($o['body']);
        $headers[] = 'Content-Type: application/json';
    }
    $opt[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opt);
    $r = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($r === false) {
        return [null, $err ?: 'no response', 0];
    }
    $j = json_decode($r, true);
    if ($code < 200 || $code >= 300) {
        $hint = '';
        if ($code === 401 || $code === 403) {
            $hint = ' (' . t('ogiltiga API-uppgifter eller saknad behörighet', 'invalid API credentials or missing permission') . ')';
        } elseif ($code === 404) {
            $hint = ' (' . t('sökvägen finns inte – kontrollera version och att API:t är aktiverat', 'path not found – check the version and that the API is enabled') . ')';
        }
        $detail = '';
        if (($code === 400 || $code === 409 || $code === 422) && is_string($r) && trim($r) !== '') {
            $detail = ': ' . substr(preg_replace('/\s+/', ' ', trim($r)), 0, 300);
        }
        return [null, "HTTP $code" . $hint . $detail, $code];
    }
    if ($j === null) {
        return [null, t('svaret är inte JSON', 'the response is not JSON'), $code];
    }
    return [$j, null, $code];
}

function fw_base($h, $c, $def)
{
    $https = isset($c['https']) ? !empty($c['https']) : !empty($def['https']);
    $port = (int)($c['port'] ?? 0) ?: (int)$def['port'];
    return ($https ? 'https' : 'http') . '://' . $h . ':' . $port;
}

// ---- Helpers ----------------------------------------------------------------------------------------------------

// Empty result. info/cpu/mem are filled by the vendor functions.
function fw_result()
{
    return [
    'ok' => false,
        'error' => null,
        'info' => ['version' => '', 'hostname' => '', 'model' => '', 'serial' => '', 'uptime' => null],
        'cpu' => null,
        'mem' => null,
        'health' => [],
        'extra' => [],
    ];
}

// "3 days, 02:07:49", "1 day, 2:04:05" or "02:07:49" -> seconds.
function fw_parse_uptime($s)
{
    $s = trim((string)$s);
    if ($s === '') {
        return null;
    }
    if (is_numeric($s)) {
        return (int)$s;
    }
    $sec = 0;
    if (preg_match('/(\d+)\s*(?:days?|d)\b/i', $s, $m)) {
        $sec += (int)$m[1] * 86400;
    }
    if (preg_match('/(\d+):(\d+)(?::(\d+))?/', $s, $m)) {
        $sec += (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)($m[3] ?? 0);
    }
    return $sec ?: null;
}

// Gateway state ("online", "down", "loss", "delay", ...) -> ok / warn / fail.
function fw_gw_state($state)
{
    $state = strtolower((string)$state);
    if ($state === '' || in_array($state, ['none', 'online', 'up', 'ok'], true)) {
        return 'ok';
    }
    if (in_array($state, ['down', 'force_down', 'offline'], true)) {
        return 'fail';
    }
    return 'warn';
}

// First existing value among several keys.
function fw_pick($a, $keys)
{
    foreach ($keys as $k) {
        if (is_array($a) && isset($a[$k]) && $a[$k] !== '' && $a[$k] !== null) {
            return $a[$k];
        }
    }
    return null;
}

// ---- OPNsense ---------------------------------------------------------------------------------------------------

function fw_opnsense($h, $c)
{
    $def = fw_def('opnsense');
    $base = fw_base($h, $c, $def);
    $o = ['basic' => secret_dec($c['key'] ?? '') . ':' . secret_dec($c['secret'] ?? '')];
    $r = fw_result();

    [$si, $e] = fw_http($base . '/api/diagnostics/system/systemInformation', $c, $o);
    if (!is_array($si)) {
        $r['error'] = $e;
        return $r;
    }
    $r['ok'] = true;
    $r['info']['hostname'] = (string)($si['name'] ?? '');
    foreach ($si['versions'] ?? [] as $v) {
        if (stripos((string)$v, 'OPNsense') === 0) {
            $r['info']['version'] = trim((string)$v);
        }
    }

    [$res] = fw_http($base . '/api/diagnostics/system/systemResources', $c, $o);
    $mem = $res['memory'] ?? null;
    if (is_array($mem) && (float)($mem['total'] ?? 0) > 0) {
        $r['mem'] = round((float)($mem['used'] ?? 0) / (float)$mem['total'] * 100, 1);
    }

    [$tm] = fw_http($base . '/api/diagnostics/system/systemTime', $c, $o);
    $r['info']['uptime'] = fw_parse_uptime($tm['uptime'] ?? '');

    [$gw] = fw_http($base . '/api/routes/gateway/status', $c, $o);
    foreach ($gw['items'] ?? [] as $g) {
        $state = fw_gw_state($g['status'] ?? '');
        $txt = trim(($g['status_translated'] ?? ($g['status'] ?? '')) . ' ' . ($g['delay'] ?? '') . ' ' . (isset($g['loss']) ? 'loss ' . $g['loss'] : ''));
        $r['health'][] = st_row('Gateway ' . ($g['name'] ?? '?'), $state, $txt, 'gateway');
    }

    [$fw] = fw_http($base . '/api/core/firmware/status', $c, $o);
    if (is_array($fw)) {
        $status = (string)($fw['status'] ?? '');
        if ($r['info']['version'] === '' && !empty($fw['product_version'])) {
            $r['info']['version'] = 'OPNsense ' . $fw['product_version'];
        }
        if (in_array($status, ['update', 'upgrade'], true)) {
            $r['health'][] = st_row(t('Uppdatering', 'Update'), 'warn', (string)($fw['status_msg'] ?? t('Uppdatering tillgänglig', 'Update available')), 'update');
        }
        if (!empty($fw['needs_reboot']) && (string)$fw['needs_reboot'] !== '0') {
            $r['health'][] = st_row(t('Omstart', 'Reboot'), 'warn', t('Omstart krävs', 'Reboot required'), 'update');
        }
    }
    return $r;
}

// ---- pfSense (REST API v2 package) ------------------------------------------------------------------------------

function fw_pfsense($h, $c)
{
    $def = fw_def('pfsense');
    $base = fw_base($h, $c, $def);
    $o = ['headers' => ['X-API-Key: ' . secret_dec($c['key'] ?? '')]];
    $r = fw_result();

    [$sy, $e] = fw_http($base . '/api/v2/status/system', $c, $o);
    if (!is_array($sy)) {
        $r['error'] = $e;
        return $r;
    }
    $r['ok'] = true;
    $d = $sy['data'] ?? [];
    $cpu = fw_pick($d, ['cpu_usage']);
    $mem = fw_pick($d, ['mem_usage']);
    $r['cpu'] = $cpu !== null ? round((float)$cpu, 1) : null;
    $r['mem'] = $mem !== null ? round((float)$mem, 1) : null;
    $r['info']['model'] = (string)fw_pick($d, ['platform', 'cpu_model']);
    $r['info']['serial'] = (string)fw_pick($d, ['netgate_id']);
    $r['info']['uptime'] = fw_parse_uptime(fw_pick($d, ['uptime_seconds', 'uptime']));
    $temp = fw_pick($d, ['temp_c']);
    if ($temp !== null && (float)$temp >= 80) {
        $r['health'][] = st_row(t('Temperatur', 'Temperature'), (float)$temp >= 90 ? 'fail' : 'warn', round((float)$temp) . ' °C', 'system');
    }
    $disk = fw_pick($d, ['disk_usage']);
    if ($disk !== null && (float)$disk >= 90) {
        $r['health'][] = st_row(t('Disk', 'Disk'), (float)$disk >= 95 ? 'fail' : 'warn', round((float)$disk) . ' %', 'system');
    }

    [$ver] = fw_http($base . '/api/v2/system/version', $c, $o);
    $vd = $ver['data'] ?? [];
    $version = (string)fw_pick($vd, ['version']);
    if ($version !== '') {
        $r['info']['version'] = 'pfSense ' . $version . (!empty($vd['patch']) ? ' p' . $vd['patch'] : '');
    }

    [$gw] = fw_http($base . '/api/v2/status/gateways', $c, $o);
    foreach ($gw['data'] ?? [] as $g) {
        $state = fw_gw_state($g['status'] ?? '');
        $txt = trim(($g['status'] ?? '') . ' ' . ($g['delay'] ?? '') . ' ' . (isset($g['loss']) ? 'loss ' . $g['loss'] : ''));
        $r['health'][] = st_row('Gateway ' . ($g['name'] ?? '?'), $state, $txt, 'gateway');
    }
    return $r;
}

// ---- OpenWrt (ubus JSON-RPC) ------------------------------------------------------------------------------------

// One ubus call. $sid = session ID ("0000…" before login). Returns the data array or null.
function fw_ubus($url, $c, $sid, $obj, $method, $args = [])
{
    [$j, $e] = fw_http($url, $c, [
    'body' => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'call', 'params' => [$sid, $obj, $method, (object)$args]],
        ]);
    if (!is_array($j)) {
        return [null, $e];
    }
    $res = $j['result'] ?? null;
    if (!is_array($res) || ($res[0] ?? 1) !== 0) {
        return [null, t('åtkomst nekad av ubus (ACL) eller okänt anrop', 'access denied by ubus (ACL) or unknown call')];
    }
    return [$res[1] ?? [], null];
}

function fw_openwrt($h, $c)
{
    $def = fw_def('openwrt');
    $url = fw_base($h, $c, $def) . '/ubus';
    $r = fw_result();

    [$login, $e] = fw_ubus($url, $c, str_repeat('0', 32), 'session', 'login', [
    'username' => secret_dec($c['key'] ?? ''),
            'password' => secret_dec($c['secret'] ?? ''),
        ]);
    $sid = is_array($login) ? ($login['ubus_rpc_session'] ?? '') : '';
    if ($sid === '') {
        $r['error'] = $e ?: t('inloggningen misslyckades', 'login failed');
        return $r;
    }

    [$board, $e] = fw_ubus($url, $c, $sid, 'system', 'board');
    if (!is_array($board)) {
        $r['error'] = $e;
        return $r;
    }
    $r['ok'] = true;
    $r['info']['hostname'] = (string)($board['hostname'] ?? '');
    $r['info']['model'] = (string)($board['model'] ?? ($board['board_name'] ?? ''));
    $r['info']['version'] = (string)($board['release']['description'] ?? trim(($board['release']['distribution'] ?? '') . ' ' . ($board['release']['version'] ?? '')));

    [$info] = fw_ubus($url, $c, $sid, 'system', 'info');
    if (is_array($info)) {
        $r['info']['uptime'] = isset($info['uptime']) ? (int)$info['uptime'] : null;
        $m = $info['memory'] ?? [];
        $total = (float)($m['total'] ?? 0);
        if ($total > 0) {
            $avail = (float)($m['available'] ?? (($m['free'] ?? 0) + ($m['buffered'] ?? 0)));
            $r['mem'] = round(max(0, $total - $avail) / $total * 100, 1);
        }
        // load[0] is the 1-minute load average multiplied by 65536
        $r['extra']['load'] = isset($info['load'][0]) ? round($info['load'][0] / 65536, 2) : null;
    }

    [$dump] = fw_ubus($url, $c, $sid, 'network.interface', 'dump');
    foreach ($dump['interface'] ?? [] as $i) {
        $name = (string)($i['interface'] ?? '');
        if ($name === '' || $name === 'loopback') {
            continue;
        }
        $up = !empty($i['up']);
        $r['health'][] = st_row('Interface ' . $name, $up ? 'ok' : 'warn', $up ? 'up' : 'down', 'link');
    }

    // Wi-Fi clients (only if the device has wireless interfaces)
    [$dev] = fw_ubus($url, $c, $sid, 'iwinfo', 'devices');
    $clients = 0;
    foreach ($dev['devices'] ?? [] as $d) {
        [$al] = fw_ubus($url, $c, $sid, 'iwinfo', 'assoclist', ['device' => $d]);
        $clients += count($al['results'] ?? []);
    }
    if (!empty($dev['devices'])) {
        $r['extra']['clients'] = $clients;
    }
    return $r;
}

// ---- UniFi Network (Integration API, version 9 and later) -------------------------------------------------------

function fw_unifi($h, $c)
{
    $base = fw_base($h, $c, fw_def('unifi'));
    $o = ['headers' => ['X-API-KEY: ' . secret_dec($c['key'] ?? '')]];
    $r = fw_result();

    [$info, $e] = fw_http($base . '/proxy/network/integration/v1/info', $c, $o);
    if (!is_array($info)) {
        $r['error'] = $e;
        return $r;
    }
    $r['ok'] = true;
    $r['info']['version'] = trim('UniFi Network ' . (string)($info['applicationVersion'] ?? ''));
    return $r;
}

// ---- FortiGate (REST API) ---------------------------------------------------------------------------------------

function fw_fortigate($h, $c)
{
    $def = fw_def('fortigate');
    $base = fw_base($h, $c, $def);
    $o = ['headers' => ['Authorization: Bearer ' . secret_dec($c['key'] ?? '')]];
    $r = fw_result();

    [$st, $e] = fw_http($base . '/api/v2/monitor/system/status', $c, $o);
    if (!is_array($st)) {
        $r['error'] = $e;
        return $r;
    }
    $r['ok'] = true;
    $d = $st['results'] ?? [];
    $r['info']['hostname'] = (string)($d['hostname'] ?? '');
    $r['info']['model'] = trim((string)($d['model_name'] ?? '') . ' ' . (string)($d['model_number'] ?? ''));
    $r['info']['serial'] = (string)($st['serial'] ?? '');
    $r['info']['version'] = trim('FortiOS ' . ltrim((string)($st['version'] ?? ''), 'v') . (!empty($st['build']) ? ' build ' . $st['build'] : ''));
    if (!empty($d['utc_last_reboot'])) {
        $r['info']['uptime'] = max(0, time() - (int)round((float)$d['utc_last_reboot'] / (((float)$d['utc_last_reboot']) > 1e12 ? 1000 : 1)));
    }

    [$us] = fw_http($base . '/api/v2/monitor/system/resource/usage?interval=1-min&resource=cpu,mem,session', $c, $o);
    $u = $us['results'] ?? [];
    if (isset($u['cpu'][0]['current'])) {
        $r['cpu'] = round((float)$u['cpu'][0]['current'], 1);
    }
    if (isset($u['mem'][0]['current'])) {
        $r['mem'] = round((float)$u['mem'][0]['current'], 1);
    }
    if (isset($u['session'][0]['current'])) {
        $r['extra']['sessions'] = (int)$u['session'][0]['current'];
    }

    [$if] = fw_http($base . '/api/v2/monitor/system/interface?include_vlan=false', $c, $o);
    foreach ($if['results'] ?? [] as $name => $i) {
        // only physical ports that have an address, so unused ports do not show up as problems
        if (empty($i['ip']) || $i['ip'] === '0.0.0.0') {
            continue;
        }
        $up = !empty($i['link']);
        $r['health'][] = st_row('Interface ' . $name, $up ? 'ok' : 'fail', $up ? 'up' : 'down', 'link');
    }

    [$vpn] = fw_http($base . '/api/v2/monitor/vpn/ipsec', $c, $o);
    foreach ($vpn['results'] ?? [] as $t) {
        $up = false;
        foreach ($t['proxyid'] ?? [] as $p) {
            if (($p['status'] ?? '') === 'up') {
                $up = true;
            }
        }
        $r['health'][] = st_row('IPsec ' . ($t['name'] ?? '?'), $up ? 'ok' : 'warn', $up ? 'up' : 'down', 'vpn');
    }
    return $r;
}

// ---- Entry points -----------------------------------------------------------------------------------------------

// Fetches status from the API for the device type.
function fw_probe($nwType, $h, $cn)
{
    $c = $cn['fw'] ?? [];
    $fn = ['opnsense' => 'fw_opnsense', 'pfsense' => 'fw_pfsense', 'openwrt' => 'fw_openwrt', 'fortigate' => 'fw_fortigate', 'unifi' => 'fw_unifi'][$nwType] ?? null;
    if (!$fn || empty($c['key'])) {
        return array_merge(fw_result(), ['error' => 'no API configured']);
    }
    try {
        return $fn($h, $c);
    } catch (Throwable $e) {
        return array_merge(fw_result(), ['error' => substr($e->getMessage(), 0, 200)]);
    }
}

// Adds the API data to the data array from the SNMP poll. SNMP values are kept; the API fills what is missing.
function fw_merge($s, $cn, $r)
{
    if (empty($r['ok']) || !fw_on($cn) || !fw_def($s['nw_type'])) {
        return $r;
    }
    $label = fw_def($s['nw_type'])['label'];
    $a = fw_probe($s['nw_type'], $s['host'], $cn);
    if (!$a['ok']) {
        $r['data']['health'][] = st_row($label, 'fail', (string)($a['error'] ?: t('inget svar', 'no response')), 'api');
        return $r;
    }
    $d = &$r['data'];
    foreach (['model', 'serial', 'hostname'] as $k) {
        if (trim((string)($d[$k] ?? '')) === '' && $a['info'][$k] !== '') {
            $d[$k] = substr($a['info'][$k], 0, 80);
        }
    }
    if (empty($d['uptime']) && $a['info']['uptime'] !== null) {
        $d['uptime'] = $a['info']['uptime'];
    }
    if (!isset($d['cpu']) && $a['cpu'] !== null) {
        $d['cpu'] = $a['cpu'];
    }
    if (!isset($d['mem']) && $a['mem'] !== null) {
        $d['mem'] = $a['mem'];
    }
    $d['health'] = array_merge($d['health'] ?? [], $a['health']);
    $d['fw'] = ['version' => $a['info']['version'], 'extra' => $a['extra']];
    unset($d);
    return $r;
}

// Poll when SNMP is switched off and only the API is used. Same output as poll_network.
function fw_poll_api_only($s, $cn)
{
    $own = !isset($GLOBALS['force_lang']);
    if ($own) {
        $GLOBALS['force_lang'] = setting('sys_lang', 'sv');
    }
    $a = fw_probe($s['nw_type'], $s['host'], $cn);
    if ($a['ok']) {
        $r = [
        'ok' => true,
            'ifs' => [],
            'data' => [
            'vendor' => $s['nw_type'],
                'role' => $s['nw_role'] ?: 'firewall',
                'model' => substr($a['info']['model'] ?: $a['info']['version'], 0, 80),
                'descr' => '',
                'hostname' => $a['info']['hostname'],
                'serial' => $a['info']['serial'],
                'uptime' => $a['info']['uptime'],
                'location' => '',
                'contact' => '',
                'cpu' => $a['cpu'],
                'mem' => $a['mem'],
                'temp' => null,
                'temps' => [],
                'fans' => [],
                'psu' => [],
                'disks' => [],
                'smart' => [],
                'health' => $a['health'],
                'fw' => ['version' => $a['info']['version'], 'extra' => $a['extra']],
            ],
        ];
    } else {
        $r = ['ok' => false, 'error' => 'API: ' . ($a['error'] ?: t('inget svar', 'no response'))];
    }
    $state = $r['ok'] ? 'up' : 'down';
    db()->prepare('UPDATE servers SET nw_poll=NOW(),nw_status=?,nw_error=?' . ($r['ok'] ? ',nw_data=?' : '') . ' WHERE id=?')
    ->execute(array_merge(
    [$state, $r['ok'] ? null : substr((string)$r['error'], 0, 250)],
            $r['ok'] ? [json_encode($r['data'])] : [],
            [$s['id']]
        ));
    if ($r['ok']) {
        record_load($s['id'], $r['data']['cpu'], $r['data']['mem']);
    }
    fw_event($s, $state, $r['error'] ?? '');
    if ($own) {
        unset($GLOBALS['force_lang']);
    }
    return $r;
}
