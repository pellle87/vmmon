<?php
// Include-only file: not meant to be requested directly.
if(!defined('VMMON_VERSION')){
    http_response_code(404);
    exit;
}
// NSClient++ (Windows and Linux) through its REST API (WEBServer module, /api/v2).
//
// The connection is saved per server in the settings table under the key nscp_<server id>.
// zbx() in lib.php sends every Zabbix item key of a server with NSClient++ to nscp_zbx() here,
// which translates the key into REST queries. That way the existing Zabbix agent checks
// (CPU, memory, disks, services, processes, uptime ...) work unchanged against NSClient++.
//
// Documentation used: https://nsclient.org/docs/api/rest/ (queries, metrics).
// Only tested against a simulated server, not against a real NSClient++.

function nscp_conn($sid)
{
    $c = json_decode((string)setting('nscp_' . (int)$sid, ''), true);
    return is_array($c) ? $c : [];
}

function nscp_on($c)
{
    return !empty($c['pw']) && empty($c['off']);
}

// Saves the connection from the add form. An empty or masked password keeps the saved one.
function nscp_save_conn($sid)
{
    $old = nscp_conn($sid);
    $pw = (string)($_POST['nscp_pw'] ?? '');
    if ($pw === '' || $pw === '********') {
        $pw = (string)($old['pw'] ?? '');
    } else {
        $pw = secret_enc($pw);
    }
    if ($pw === '') {
        return false;
    }
    $port = (int)($_POST['nscp_port'] ?? 8443);
    $c = [
        'port' => ($port > 0 && $port < 65536) ? $port : 8443,
        'user' => trim((string)($_POST['nscp_user'] ?? '')) ?: 'admin',
        'pw' => $pw,
        'verify' => !empty($_POST['nscp_verify']) ? 1 : 0,
    ];
    set_setting('nscp_' . (int)$sid, json_encode($c));
    nscp_map(true);
    return true;
}

function nscp_toggle_conn($sid)
{
    $c = nscp_conn($sid);
    if (!$c) {
        return;
    }
    if (empty($c['off'])) {
        $c['off'] = 1;
    } else {
        unset($c['off']);
    }
    set_setting('nscp_' . (int)$sid, json_encode($c));
    nscp_map(true);
}

function nscp_del_conn($sid)
{
    db()->prepare('DELETE FROM settings WHERE k=?')->execute(['nscp_' . (int)$sid]);
    nscp_map(true);
}

// Address of every server that uses NSClient++ -> server id (cached for 30 s).
function nscp_map($reset = false)
{
    static $map = null, $ts = 0;
    if ($reset || $map === null || time() - $ts > 30) {
        $map = [];
        $ts = time();
        try {
            $ids = [];
            foreach (db()->query("SELECT k,v FROM settings WHERE k LIKE 'nscp\\_%'") as $r) {
                $c = json_decode((string)$r['v'], true);
                if (is_array($c) && nscp_on($c)) {
                    $ids[] = (int)substr($r['k'], 5);
                }
            }
            if ($ids) {
                $in = implode(',', array_map('intval', $ids));
                foreach (db()->query("SELECT id,host FROM servers WHERE id IN ($in)") as $r) {
                    $map[strtolower(trim((string)$r['host']))] = (int)$r['id'];
                }
            }
        } catch (Throwable $e) {
        }
    }
    return $map;
}

// One REST call. Returns [decoded json or null, error text, http code].
function nscp_http($host, $c, $path, $query = [])
{
    $url = 'https://' . $host . ':' . (((int)($c['port'] ?? 8443)) ?: 8443) . $path;
    if ($query) {
        $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_USERPWD => ($c['user'] ?? 'admin') . ':' . secret_dec($c['pw'] ?? ''),
        CURLOPT_SSL_VERIFYPEER => !empty($c['verify']),
        CURLOPT_SSL_VERIFYHOST => !empty($c['verify']) ? 2 : 0,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        return [null, t('NSClient++ onåbar: ', 'NSClient++ unreachable: ') . $err, 0];
    }
    if ($code === 401 || $code === 403) {
        return [null, t('NSClient++ nekade inloggningen (fel lösenord eller saknad behörighet)', 'NSClient++ refused the login (wrong password or missing permission)'), $code];
    }
    if ($code >= 400) {
        return [null, 'NSClient++ HTTP ' . $code, $code];
    }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) {
        return [null, t('NSClient++ gav inget JSON-svar', 'NSClient++ did not return JSON'), $code];
    }
    return [$j, '', $code];
}

// Runs a check command. Returns ['state'=>0..3,'msg'=>first message,'lines'=>[...],'perf'=>[name=>[value,min,max,unit]]] or null.
function nscp_query($host, $c, $cmd, $args = [])
{
    [$j, $err] = nscp_http($host, $c, '/api/v2/queries/' . rawurlencode($cmd) . '/commands/execute', $args);
    if ($j === null) {
        lasterr($err);
        return null;
    }
    $state = $j['result'] ?? 3;
    if (!is_numeric($state)) {
        $state = ['OK' => 0, 'WARNING' => 1, 'CRITICAL' => 2][strtoupper((string)$state)] ?? 3;
    }
    $perf = [];
    $lines = [];
    foreach ($j['lines'] ?? [] as $l) {
        $lines[] = (string)($l['message'] ?? '');
        foreach ($l['perf'] ?? [] as $name => $p) {
            if (!is_array($p)) {
                continue;
            }
            $perf[(string)$name] = [
                (float)($p['value'] ?? 0),
                (float)($p['minimum'] ?? 0),
                (float)($p['maximum'] ?? 0),
                (string)($p['unit'] ?? ''),
            ];
        }
    }
    return ['state' => (int)$state, 'msg' => $lines[0] ?? '', 'lines' => $lines, 'perf' => $perf];
}

// Flat metrics (/api/v2/metrics): dotted key -> value.
function nscp_metrics($host, $c)
{
    static $cache = [];
    $k = $host . ':' . ($c['port'] ?? '');
    if (isset($cache[$k]) && $cache[$k][0] > microtime(true) - 5) {
        return $cache[$k][1];
    }
    [$j, $err] = nscp_http($host, $c, '/api/v2/metrics');
    if ($j === null) {
        lasterr($err);
        return null;
    }
    $cache[$k] = [microtime(true), $j];
    return $j;
}

// Bytes from a perf entry: the value is used bytes, the maximum is the total.
function nscp_bytes($p)
{
    $mul = ['KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824, 'TB' => 1099511627776];
    $u = strtoupper($p[3] ?? '');
    return $p[0] * ($mul[$u] ?? 1);
}

// Memory: returns ['total'=>bytes,'used'=>bytes] for "physical" or "committed" (swap/page file).
function nscp_memory($host, $c, $type)
{
    $r = nscp_query($host, $c, 'check_memory', ['type' => $type]);
    if (!$r) {
        return null;
    }
    foreach ($r['perf'] as $name => $p) {
        if (strpos($name, '%') !== false || stripos($name, $type) !== 0) {
            continue;
        }
        $mul = nscp_bytes([1, 0, 0, $p[3]]);
        $total = $p[2] * $mul;
        $used = $p[0] * $mul;
        if ($total > 0) {
            return ['total' => $total, 'used' => $used];
        }
    }
    // Without a maximum: derive the total from the percentage entry.
    foreach ($r['perf'] as $name => $p) {
        if (strpos($name, '%') !== false && stripos($name, $type) === 0 && $p[0] > 0) {
            foreach ($r['perf'] as $n2 => $p2) {
                if (strpos($n2, '%') === false && stripos($n2, $type) === 0) {
                    $used = $p2[0] * nscp_bytes([1, 0, 0, $p2[3]]);
                    return ['total' => $used / $p[0] * 100, 'used' => $used];
                }
            }
        }
    }
    lasterr(t('NSClient++: oväntat svar från check_memory', 'NSClient++: unexpected reply from check_memory'));
    return null;
}

// Drives: list of ['n'=>name,'total'=>bytes,'used'=>bytes].
function nscp_drives($host, $c)
{
    $r = nscp_query($host, $c, 'check_drivesize', ['drive' => '*']);
    if (!$r) {
        return null;
    }
    $out = [];
    foreach ($r['perf'] as $name => $p) {
        if (strpos($name, '%') !== false) {
            continue;
        }
        $mul = nscp_bytes([1, 0, 0, $p[3]]);
        $total = $p[2] * $mul;
        if ($total <= 0) {
            continue;
        }
        $n = trim(preg_replace('/\s+(used|free)$/i', '', $name));
        if (isset($out[$n])) {
            continue;
        }
        $used = $p[0] * $mul;
        if (preg_match('/\s+free$/i', $name)) {
            $used = $total - $used;
        }
        $out[$n] = ['n' => $n, 'total' => $total, 'used' => $used];
    }
    return array_values($out);
}

function nscp_find_drive($drives, $path)
{
    $p = strtolower(rtrim((string)$path, '\\/'));
    foreach ($drives as $d) {
        $n = strtolower(rtrim($d['n'], '\\/'));
        if ($n === $p || $n === rtrim($p, ':') || strtolower(rtrim($d['n'], ':\\/')) === rtrim($p, ':\\/')) {
            return $d;
        }
    }
    return null;
}

// Reads rows from a check command by asking it to print every row between @@ markers, so the
// output can be split reliably whatever the command's own formatting is.
// $fields are the filter keys of the command, for example ['name','received','sent'].
// Returns a list of rows (each a list of strings in the same order) or null on failure.
function nscp_rows($host, $c, $cmd, $args, $fields)
{
    $tpl = '@@' . implode('|', array_map(fn($f) => '${' . $f . '}', $fields)) . '@@';
    $args += [
        'detail-syntax' => $tpl,
        'top-syntax' => '${list}',
        'ok-syntax' => '${list}',
        'empty-state' => 'ok',
    ];
    $r = nscp_query($host, $c, $cmd, $args);
    if (!$r) {
        return null;
    }
    $rows = [];
    foreach ($r['lines'] as $line) {
        if (preg_match_all('/@@(.*?)@@/s', $line, $m)) {
            foreach ($m[1] as $row) {
                $rows[] = explode('|', $row);
            }
        }
    }
    if (!$rows && $r['state'] === 3) {
        lasterr(t('NSClient++: kommandot ', 'NSClient++: the command ') . $cmd . t(' finns inte eller kunde inte köras', ' does not exist or could not run'));
        return null;
    }
    return $rows;
}

// "1.5M", "320 K", "1024" -> number. Plain numbers are returned as they are.
function nscp_num($v)
{
    $v = trim((string)$v);
    if (!preg_match('/^([\d.,]+)\s*([kKmMgGtT]?)i?[bB]?(\/s)?$/', $v, $m)) {
        return is_numeric($v) ? (float)$v : null;
    }
    $n = (float)str_replace(',', '.', $m[1]);
    $mul = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824, 'T' => 1099511627776][strtoupper($m[2])];
    return $n * $mul;
}

// Network interface counters: returns ['received'=>, 'sent'=>] (bytes per second as reported by the check) for the named interface.
function nscp_nic($host, $c, $nic)
{
    $rows = nscp_rows($host, $c, 'check_network', [], ['name', 'received', 'sent']);
    if ($rows === null) {
        return null;
    }
    $want = strtolower(trim((string)$nic));
    foreach ($rows as $r) {
        if (strtolower(trim($r[0] ?? '')) === $want) {
            return ['received' => nscp_num($r[1] ?? ''), 'sent' => nscp_num($r[2] ?? '')];
        }
    }
    foreach ($rows as $r) {
        if ($want !== '' && stripos((string)($r[0] ?? ''), $want) !== false) {
            return ['received' => nscp_num($r[1] ?? ''), 'sent' => nscp_num($r[2] ?? '')];
        }
    }
    lasterr(t('NSClient++: nätkortet finns inte: ', 'NSClient++: no such network interface: ') . $nic);
    return null;
}

// Zabbix wmi.get / wmi.getall: runs the query through NSClient++ check_wmi (Windows only).
// wmi.getall returns a JSON list of rows, wmi.get the first column of the first row.
function nscp_wmi($host, $c, $key)
{
    if (!preg_match('/^wmi\.(get|getall)\[\s*([^,]+?)\s*,\s*"?(.*?)"?\s*\]$/s', $key, $m)) {
        lasterr(t('NSClient++: ogiltig WMI-nyckel', 'NSClient++: invalid WMI key'));
        return null;
    }
    [, $mode, $ns, $query] = $m;
    if (!preg_match('/^\s*select\s+(.+?)\s+from\s/is', $query, $q) || trim($q[1]) === '*') {
        lasterr(t('NSClient++: WMI-frågan måste lista kolumnerna (SELECT a,b FROM ...)', 'NSClient++: the WMI query must list its columns (SELECT a,b FROM ...)'));
        return null;
    }
    $cols = array_map('trim', explode(',', $q[1]));
    $rows = nscp_rows($host, $c, 'check_wmi', ['query' => $query, 'namespace' => $ns], $cols);
    if ($rows === null) {
        return null;
    }
    if ($mode === 'get') {
        return isset($rows[0][0]) ? $rows[0][0] : null;
    }
    $out = [];
    foreach ($rows as $r) {
        $o = [];
        foreach ($cols as $i => $col) {
            $o[$col] = $r[$i] ?? '';
        }
        $out[] = $o;
    }
    return json_encode($out);
}

// Splits "name[a,b]" into [name, [a, b]].
function nscp_key($key)
{
    if (preg_match('/^([^\[]+)\[(.*)\]$/s', $key, $m)) {
        return [$m[1], array_map('trim', explode(',', $m[2]))];
    }
    return [$key, []];
}

// Zabbix item key -> value as the Zabbix agent would return it. Returns null (and sets lasterr) on failure.
function nscp_zbx($sid, $host, $key)
{
    $c = nscp_conn($sid);
    if (!nscp_on($c)) {
        lasterr(t('NSClient++ är inte aktiverat för servern', 'NSClient++ is not enabled for this server'));
        return null;
    }
    if (strpos($key, 'wmi.get') === 0) {
        return nscp_wmi($host, $c, $key);
    }
    [$name, $a] = nscp_key($key);

    switch ($name) {
        case 'agent.ping':
            [$j, $err] = nscp_http($host, $c, '/api/v2/info');
            if ($j === null) {
                lasterr($err);
                return null;
            }
            return '1';

        case 'agent.version':
            [$j, $err] = nscp_http($host, $c, '/api/v2/info');
            if ($j === null) {
                lasterr($err);
                return null;
            }
            return (string)($j['version'] ?? $j['nscp_version'] ?? 'NSClient++');

        case 'agent.hostname':
        case 'system.hostname':
            [$j, $err] = nscp_http($host, $c, '/api/v2/info');
            if ($j === null) {
                lasterr($err);
                return null;
            }
            return (string)($j['hostname'] ?? $j['name'] ?? $host);

        case 'system.uname':
        case 'system.sw.os':
            $r = nscp_query($host, $c, 'check_os_version');
            return $r ? trim(preg_replace('/^(OK|WARNING|CRITICAL|UNKNOWN):\s*/', '', $r['msg'])) : null;

        case 'system.cpu.util':
            $r = nscp_query($host, $c, 'check_cpu', ['time' => '1m']);
            if (!$r) {
                return null;
            }
            foreach ($r['perf'] as $n => $p) {
                if (stripos($n, 'total') === 0) {
                    return (string)round($p[0], 2);
                }
            }
            lasterr(t('NSClient++: oväntat svar från check_cpu', 'NSClient++: unexpected reply from check_cpu'));
            return null;

        case 'system.cpu.num':
            $m = nscp_metrics($host, $c);
            if ($m === null) {
                return null;
            }
            $cores = [];
            foreach ($m as $k => $v) {
                if (preg_match('/^system\.cpu\.(core_?\d+)\./', $k, $x)) {
                    $cores[$x[1]] = 1;
                }
            }
            if (!$cores) {
                lasterr(t('NSClient++: antal kärnor saknas i metrics', 'NSClient++: core count missing in metrics'));
                return null;
            }
            return (string)count($cores);

        case 'system.cpu.load':
            $r = nscp_query($host, $c, 'check_load');
            if (!$r) {
                return null;
            }
            $want = ['avg1' => '1', 'avg5' => '5', 'avg15' => '15'][$a[1] ?? 'avg1'] ?? '1';
            foreach ($r['perf'] as $n => $p) {
                if (preg_match('/\b' . $want . '\b/', $n)) {
                    return (string)$p[0];
                }
            }
            return null;

        case 'system.uptime':
            $m = nscp_metrics($host, $c);
            if ($m !== null && isset($m['system.uptime']) && is_numeric($m['system.uptime'])) {
                return (string)(int)$m['system.uptime'];
            }
            $r = nscp_query($host, $c, 'check_uptime');
            if ($r) {
                foreach ($r['perf'] as $p) {
                    return (string)(int)$p[0];
                }
            }
            return null;

        case 'vm.memory.size':
        case 'system.swap.size':
            $swap = $name === 'system.swap.size';
            $mem = nscp_memory($host, $c, $swap ? 'committed' : 'physical');
            if (!$mem) {
                return null;
            }
            $what = $a[$swap ? 1 : 0] ?? 'total';
            $free = max(0, $mem['total'] - $mem['used']);
            switch ($what) {
                case 'total':
                    return (string)(int)$mem['total'];
                case 'used':
                    return (string)(int)$mem['used'];
                case 'free':
                case 'available':
                    return (string)(int)$free;
                case 'pused':
                    return (string)round($mem['used'] / $mem['total'] * 100, 2);
                case 'pfree':
                case 'pavailable':
                    return (string)round($free / $mem['total'] * 100, 2);
            }
            return null;

        case 'vfs.fs.discovery':
            $d = nscp_drives($host, $c);
            if ($d === null) {
                return null;
            }
            $out = [];
            foreach ($d as $x) {
                $out[] = ['{#FSNAME}' => $x['n'], '{#FSTYPE}' => 'ntfs'];
            }
            return json_encode($out);

        case 'vfs.fs.size':
            $d = nscp_drives($host, $c);
            if ($d === null) {
                return null;
            }
            $x = nscp_find_drive($d, $a[0] ?? '');
            if (!$x) {
                lasterr(t('NSClient++: disken finns inte: ', 'NSClient++: no such drive: ') . ($a[0] ?? ''));
                return null;
            }
            $what = $a[1] ?? 'total';
            $free = max(0, $x['total'] - $x['used']);
            $v = [
                'total' => $x['total'],
                'used' => $x['used'],
                'free' => $free,
                'pused' => $x['used'] / $x['total'] * 100,
                'pfree' => $free / $x['total'] * 100,
            ][$what] ?? null;
            return $v === null ? null : (string)round($v, 2);

        case 'service.info':
            $r = nscp_query($host, $c, 'check_service', ['service' => $a[0] ?? '']);
            if (!$r) {
                return null;
            }
            return $r['state'] === 0 ? '0' : '4';

        case 'systemd.unit.info':
            $r = nscp_query($host, $c, 'check_service', ['service' => $a[0] ?? '']);
            if (!$r) {
                return null;
            }
            return $r['state'] === 0 ? 'active' : 'inactive';

        case 'proc.num':
            $q = ($a[0] ?? '') === '' ? [] : ['process' => $a[0]];
            $r = nscp_query($host, $c, 'check_process', $q + ['empty-state' => 'unknown']);
            if (!$r) {
                return null;
            }
            if (($a[0] ?? '') === '') {
                return (string)max(count($r['lines']), count($r['perf']));
            }
            return $r['state'] === 0 ? '1' : '0';

        case 'net.if.in':
        case 'net.if.out':
            $n = nscp_nic($host, $c, $a[0] ?? '');
            if ($n === null) {
                return null;
            }
            $v = $name === 'net.if.in' ? $n['received'] : $n['sent'];
            return $v === null ? null : (string)round($v);

        case 'system.users.num':
            // Interactive (2) and remote (10) logon sessions. Windows only, through check_wmi.
            $rows = nscp_rows($host, $c, 'check_wmi', [
                'query' => 'SELECT LogonId FROM Win32_LogonSession WHERE LogonType = 2 OR LogonType = 10',
                'namespace' => 'root\\cimv2',
            ], ['LogonId']);
            return $rows === null ? null : (string)count($rows);

        case 'system.localtime':
            // Windows only (Win32_OperatingSystem.LocalDateTime, for example 20261130143300.000000+060). Returned as a unix time.
            $rows = nscp_rows($host, $c, 'check_wmi', [
                'query' => 'SELECT LocalDateTime FROM Win32_OperatingSystem',
                'namespace' => 'root\\cimv2',
            ], ['LocalDateTime']);
            if (!$rows || !preg_match('/^(\d{14})\.\d+([+-]\d+)$/', trim($rows[0][0] ?? ''), $m)) {
                lasterr(t('NSClient++: lokal tid kunde inte läsas (bara Windows)', 'NSClient++: local time could not be read (Windows only)'));
                return null;
            }
            $dt = DateTime::createFromFormat('YmdHis', $m[1], new DateTimeZone('UTC'));
            return $dt ? (string)($dt->getTimestamp() - (int)$m[2] * 60) : null;
    }

    // Own keys: nscp.metric[system.uptime] reads one flat metric, nscp.state[check_x,arg=value,...] returns the check state.
    if ($name === 'nscp.metric') {
        $m = nscp_metrics($host, $c);
        if ($m === null) {
            return null;
        }
        if (!array_key_exists($a[0] ?? '', $m)) {
            lasterr(t('NSClient++: metriken finns inte: ', 'NSClient++: no such metric: ') . ($a[0] ?? ''));
            return null;
        }
        return (string)$m[$a[0]];
    }
    if ($name === 'nscp.state') {
        $cmd = array_shift($a);
        $q = [];
        foreach ($a as $kv) {
            $p = explode('=', $kv, 2);
            $q[$p[0]] = $p[1] ?? '';
        }
        $r = nscp_query($host, $c, (string)$cmd, $q);
        return $r ? (string)$r['state'] : null;
    }

    lasterr(t('NSClient++ stöder inte nyckeln ', 'NSClient++ does not support the key ') . $name);
    return null;
}

// "Test now" in the checks panel: connection, version, OS and a CPU reading.
function nscp_probe($sid, $host)
{
    $c = nscp_conn($sid);
    if (!nscp_on($c)) {
        return [false, t('NSClient++ är inte aktiverat', 'NSClient++ is not enabled')];
    }
    lasterr('');
    $ping = nscp_zbx($sid, $host, 'agent.ping');
    if ($ping === null) {
        return [false, lasterr() ?: t('ingen respons', 'no response')];
    }
    $parts = [];
    if (($v = nscp_zbx($sid, $host, 'agent.version')) !== null) {
        $parts[] = 'NSClient++ ' . $v;
    }
    if (($v = nscp_zbx($sid, $host, 'system.sw.os')) !== null && $v !== '') {
        $parts[] = $v;
    }
    if (($v = nscp_zbx($sid, $host, 'system.cpu.util')) !== null) {
        $parts[] = 'CPU ' . $v . ' %';
    }
    if (($v = nscp_zbx($sid, $host, 'vm.memory.size[pused]')) !== null) {
        $parts[] = t('Minne ', 'Mem ') . $v . ' %';
    }
    $d = nscp_drives($host, $c);
    if ($d !== null) {
        $parts[] = count($d) . t(' diskar', ' disks');
    }
    return [true, implode(' · ', $parts)];
}
