<?php
// Include-only file: not meant to be requested directly.
if(!defined('VMMON_VERSION')){
    http_response_code(404);
    exit;
}
// Automatic blocking of IP addresses on a firewall (OPNsense, pfSense, FortiGate, UniFi) through the firewall API.
//
// Flow: an alert rule of type "Trap/syslog event" that groups by source IP (brute force, port scan) finds an offending
// address -> fwb_request() -> the address is added to a block list on the firewall that the device sends its log from.
// The block list is an alias (OPNsense, pfSense) or an address group (FortiGate) that one block rule on the WAN
// interface refers to. VM Monitor creates the list and the rule the first time it blocks something.
//
// Safety:
//  - private, reserved and local addresses, monitored devices, this server and the user's whitelist are never blocked
//  - at most N new blocks per hour (setting fwb_max_hour), further ones are only recorded as "skipped"
//  - every block has an expiry time (24 hours, 7 days or permanent) and is removed again by the worker
//  - per alert rule the action is off, "ask first" (pending until approved on the Blocks page) or automatic
//  - everything is recorded in the table fw_blocks and in the application log
//
// The API user needs write permission for firewall aliases/rules (OPNsense, pfSense) or address objects and policies
// (FortiGate). The same API credentials as for monitoring are used.

const FWB_LIST = 'vmmon_blocklist';
const FWB_RULE = 'VM Monitor block';
const FWB_PLACEHOLDER = '192.0.2.1';
// documentation address, keeps the list non-empty where the firewall requires a member

// Types of firewall that can block.
function fwb_types()
{
    return ['opnsense', 'pfsense', 'fortigate', 'unifi'];
}

function fwb_ttl_options()
{
    return [
    86400 => t('24 timmar', '24 hours'),
        604800 => t('7 dagar', '7 days'),
        0 => t('Permanent', 'Permanent'),
    ];
}

function fwb_status_label($s)
{
    return [
    'pending' => t('Väntar på godkännande', 'Waiting for approval'),
        'active' => t('Blockerad', 'Blocked'),
        'removed' => t('Borttagen', 'Removed'),
        'failed' => t('Misslyckades', 'Failed'),
        'skipped' => t('Hoppades över', 'Skipped'),
        'rejected' => t('Avvisad', 'Rejected'),
    ][$s] ?? $s;
}

// ---- Safety checks ------------------------------------------------------------------------------------------------

// Whitelist from the settings: IP addresses and CIDR ranges separated by comma, space or new line.
function fwb_whitelist()
{
    $raw = (string)setting('fwb_whitelist', '');
    return array_values(array_filter(preg_split('/[\s,;]+/', $raw)));
}

function fwb_in_cidr($ip, $cidr)
{
    if (strpos($cidr, '/') === false) {
        return $ip === $cidr;
    }
    [$net, $bits] = explode('/', $cidr, 2);
    $bits = (int)$bits;
    $a = ip2long($ip);
    $b = ip2long($net);
    if ($a === false || $b === false || $bits < 0 || $bits > 32) {
        return false;
    }
    $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));
    return ($a & $mask) === ($b & $mask);
}

// Returns '' if the address may be blocked, otherwise the reason why it must not be.
function fwb_protected_reason($ip)
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return t('Bara IPv4-adresser stöds', 'Only IPv4 addresses are supported');
    }
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return t('Privat eller reserverad adress', 'Private or reserved address');
    }
    if (fwb_in_cidr($ip, '100.64.0.0/10')) {
        return t('Delad adress (CGNAT)', 'Shared address space (CGNAT)');
    }
    foreach (fwb_whitelist() as $w) {
        if (fwb_in_cidr($ip, $w)) {
            return t('Finns i skyddslistan', 'In the whitelist');
        }
    }
    if ($ip === ($_SERVER['SERVER_ADDR'] ?? '') || $ip === gethostbyname((string)gethostname())) {
        return t('Adressen tillhör VM Monitor', 'The address belongs to VM Monitor');
    }
    try {
        $q = db()->prepare('SELECT COUNT(*) FROM servers WHERE host=?');
        $q->execute([$ip]);
        if ((int)$q->fetchColumn() > 0) {
            return t('Adressen är en övervakad enhet', 'The address is a monitored device');
        }
        $q = db()->prepare("SELECT COUNT(*) FROM net_if WHERE FIND_IN_SET(?, REPLACE(IFNULL(ips,''), ' ', ','))");
        $q->execute([$ip]);
        if ((int)$q->fetchColumn() > 0) {
            return t('Adressen finns på en övervakad enhet', 'The address is on a monitored device');
        }
    } catch (Throwable $e) {
    }
    return '';
}

// Number of blocks created in the last hour (not counting skipped ones).
function fwb_recent_count()
{
    try {
        return (int)db()->query("SELECT COUNT(*) FROM fw_blocks WHERE created>=NOW()-INTERVAL 1 HOUR AND status NOT IN ('skipped','rejected')")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

// ---- Records ------------------------------------------------------------------------------------------------------

function fwb_row($id)
{
    $q = db()->prepare('SELECT * FROM fw_blocks WHERE id=?');
    $q->execute([(int)$id]);
    return $q->fetch() ?: null;
}

// Device row with connection, or null if the device cannot block.
function fwb_device($sid)
{
    $q = db()->prepare('SELECT * FROM servers WHERE id=?');
    $q->execute([(int)$sid]);
    $s = $q->fetch();
    if (!$s || !in_array((string)$s['nw_type'], fwb_types(), true)) {
        return null;
    }
    $cn = json_decode((string)$s['nw_conn'], true) ?: [];
    return fw_on($cn) ? [$s, $cn] : null;
}

// Devices that can block (API configured and on): [id => name].
function fwb_devices()
{
    $o = [];
    foreach (db()->query("SELECT id,name,nw_type,nw_conn FROM servers WHERE nw_type IN ('opnsense','pfsense','fortigate','unifi') ORDER BY name")->fetchAll() as $s) {
        $cn = json_decode((string)$s['nw_conn'], true) ?: [];
        if (fw_on($cn)) {
            $o[(int)$s['id']] = $s['name'];
        }
    }
    return $o;
}

function fwb_log_row($sid, $ip, $ruleId, $status, $reason, $ttl, $mode)
{
    db()->prepare('INSERT INTO fw_blocks(server_id,ip,rule_id,status,reason,mode,ttl) VALUES(?,?,?,?,?,?,?)')
    ->execute([$sid, $ip, $ruleId ?: null, $status, mb_substr($reason, 0, 250), $mode, (int)$ttl]);
    return (int)db()->lastInsertId();
}

// ---- Entry point from the alert engine ----------------------------------------------------------------------------

// Asks for an address to be blocked. $mode: 'auto' (block now) or 'confirm' (wait for approval).
// Returns the status of the record, or '' if nothing was done (already blocked).
function fwb_request($sid, $ip, $ruleId, $mode, $ttl, $reason)
{
    $ip = trim((string)$ip);
    $q = db()->prepare("SELECT status FROM fw_blocks WHERE server_id=? AND ip=? AND (status IN ('pending','active') OR (status IN ('skipped','failed') AND created>=NOW()-INTERVAL 1 HOUR) OR (status='rejected' AND created>=NOW()-INTERVAL 24 HOUR)) LIMIT 1");
    $q->execute([(int)$sid, $ip]);
    if ($q->fetchColumn() !== false) {
        return '';
    }
    $why = fwb_protected_reason($ip);
    if ($why !== '') {
        fwb_log_row($sid, $ip, $ruleId, 'skipped', $why, $ttl, $mode);
        return 'skipped';
    }
    if (!fwb_device($sid)) {
        fwb_log_row($sid, $ip, $ruleId, 'skipped', t('Enheten har inget aktivt API för blockering', 'The device has no active API for blocking'), $ttl, $mode);
        return 'skipped';
    }
    $max = max(1, (int)setting('fwb_max_hour', '10'));
    if (fwb_recent_count() >= $max) {
        fwb_log_row($sid, $ip, $ruleId, 'skipped', t('Spärr: för många blockeringar senaste timmen', 'Limit: too many blocks in the last hour') . " ($max)", $ttl, $mode);
        applog('warning', 'config', "Firewall block of $ip skipped: limit of $max blocks per hour reached");
        return 'skipped';
    }
    $id = fwb_log_row($sid, $ip, $ruleId, 'pending', $reason, $ttl, $mode);
    if ($mode === 'auto') {
        fwb_apply($id);
        return (string)(fwb_row($id)['status'] ?? 'failed');
    }
    return 'pending';
}

// ---- Apply and remove ---------------------------------------------------------------------------------------------

// Blocks the address of a record (status pending or failed) on the firewall.
function fwb_apply($id)
{
    $b = fwb_row($id);
    if (!$b || !in_array($b['status'], ['pending', 'failed'], true)) {
        return false;
    }
    // the checks are repeated here: a record can wait for approval for a long time
    $why = fwb_protected_reason($b['ip']);
    if ($why !== '') {
        db()->prepare("UPDATE fw_blocks SET status='skipped',error=? WHERE id=?")->execute([mb_substr($why, 0, 250), $id]);
        return false;
    }
    $dev = fwb_device($b['server_id']);
    if (!$dev) {
        db()->prepare("UPDATE fw_blocks SET status='failed',error=? WHERE id=?")->execute(['no active API', $id]);
        return false;
    }
    [$s, $cn] = $dev;
    [$ok, $err] = fwb_vendor($s['nw_type'], 'add', $s['host'], $cn['fw'], $b['ip']);
    if ($ok) {
        $exp = (int)$b['ttl'] > 0 ? date('Y-m-d H:i:s', time() + (int)$b['ttl']) : null;
        db()->prepare("UPDATE fw_blocks SET status='active',applied=NOW(),expires=?,error=?,next_try=NULL WHERE id=?")
        ->execute([$exp, $err !== '' ? mb_substr($err, 0, 250) : null, $id]);
        applog('warning', 'config', 'Firewall block: ' . $b['ip'] . ' blocked on ' . $s['name'] . ' (' . $b['reason'] . ')');
        return true;
    }
    db()->prepare("UPDATE fw_blocks SET status='failed',error=? WHERE id=?")->execute([mb_substr((string)$err, 0, 250), $id]);
    applog('error', 'config', 'Firewall block of ' . $b['ip'] . ' on ' . $s['name'] . ' failed: ' . $err);
    return false;
}

// Removes the block from the firewall.
function fwb_remove($id, $why = 'removed')
{
    $b = fwb_row($id);
    if (!$b || $b['status'] !== 'active') {
        return false;
    }
    $dev = fwb_device($b['server_id']);
    if ($dev) {
        [$s, $cn] = $dev;
        [$ok, $err] = fwb_vendor($s['nw_type'], 'remove', $s['host'], $cn['fw'], $b['ip']);
        if (!$ok) {
            // try again in 10 minutes
            db()->prepare("UPDATE fw_blocks SET error=?,next_try=NOW()+INTERVAL 10 MINUTE WHERE id=?")->execute([mb_substr((string)$err, 0, 250), $id]);
            applog('error', 'config', 'Removing the firewall block of ' . $b['ip'] . ' failed: ' . $err);
            return false;
        }
    }
    db()->prepare("UPDATE fw_blocks SET status='removed',removed=NOW(),error=?,next_try=NULL WHERE id=?")->execute([mb_substr((string)$why, 0, 250), $id]);
    applog('info', 'config', 'Firewall block of ' . $b['ip'] . ' removed (' . $why . ')');
    return true;
}

// Called by the worker: removes blocks whose time has run out.
function fwb_expire()
{
    try {
        $rows = db()->query("SELECT id FROM fw_blocks WHERE status='active' AND expires IS NOT NULL AND expires<=NOW() AND (next_try IS NULL OR next_try<=NOW()) ORDER BY id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return;
    }
    foreach ($rows as $id) {
        fwb_remove((int)$id, 'expired');
    }
    // Skipped addresses (private, whitelisted) are only noise: kept for 30 days. Removed blocks stay as history.
    try {
        db()->query("DELETE FROM fw_blocks WHERE status='skipped' AND created<NOW()-INTERVAL 30 DAY");
    } catch (Throwable $e) {
    }
}

// ---- Vendors ------------------------------------------------------------------------------------------------------

// $op: 'add' or 'remove'. Returns [ok, message]. The message can be a warning even when ok is true.
function fwb_vendor($type, $op, $h, $c, $ip)
{
    try {
        if ($type === 'opnsense') {
            return fwb_opnsense($op, $h, $c, $ip);
        }
        if ($type === 'pfsense') {
            return fwb_pfsense($op, $h, $c, $ip);
        }
        if ($type === 'fortigate') {
            return fwb_fortigate($op, $h, $c, $ip);
        }
        if ($type === 'unifi') {
            return fwb_unifi($op, $h, $c, $ip);
        }
    } catch (Throwable $e) {
        return [false, substr($e->getMessage(), 0, 200)];
    }
    return [false, 'unsupported device type'];
}

// ---- OPNsense -----------------------------------------------------------------------------------------------------

function fwb_opnsense($op, $h, $c, $ip)
{
    $base = fw_base($h, $c, fw_def('opnsense'));
    $o = ['basic' => secret_dec($c['key'] ?? '') . ':' . secret_dec($c['secret'] ?? '')];
    $wan = ($c['wan'] ?? '') ?: 'wan';
    $warn = '';

    if ($op === 'add') {
        // 1. the alias that holds the blocked addresses
        [$j, $e] = fw_http($base . '/api/firewall/alias/getAliasUUID/' . FWB_LIST, $c, $o);
        if ($e) {
            return [false, $e];
        }
        if (empty($j['uuid'])) {
            [$j, $e] = fw_http($base . '/api/firewall/alias/addItem', $c, $o + ['body' => [
            'alias' => ['enabled' => '1', 'name' => FWB_LIST, 'type' => 'host', 'content' => '', 'description' => 'VM Monitor block list'],
                    ]]);
            if ($e || ($j['result'] ?? '') !== 'saved') {
                return [false, 'alias: ' . ($e ?: json_encode($j['validations'] ?? $j))];
            }
            fw_http($base . '/api/firewall/alias/reconfigure', $c, $o + ['body' => (object)[]]);
        }
        // 2. the block rule on the WAN interface (the filter API exists from OPNsense 24.1)
        [$j, $e, $code] = fw_http($base . '/api/firewall/filter/searchRule?searchPhrase=' . rawurlencode(FWB_RULE), $c, $o);
        if ($code === 404) {
            $warn = t('Regelverktyget i API:t saknas (kräver OPNsense 24.1 eller senare). Skapa en blockregel på WAN som använder aliaset ' . FWB_LIST . ' själv.', 'The rule API is missing (needs OPNsense 24.1 or later). Create a block rule on WAN that uses the alias ' . FWB_LIST . ' yourself.');
        } elseif (!$e) {
            $found = false;
            foreach ($j['rows'] ?? [] as $r) {
                if (($r['description'] ?? '') === FWB_RULE) {
                    $found = true;
                }
            }
            if (!$found) {
                [$j, $e] = fw_http($base . '/api/firewall/filter/addRule', $c, $o + ['body' => [
                'rule' => [
                            'enabled' => '1', 'sequence' => '1', 'action' => 'block', 'quick' => '1',
                                'interface' => $wan, 'direction' => 'in', 'ipprotocol' => 'inet', 'protocol' => 'any',
                                'source_net' => FWB_LIST, 'destination_net' => 'any', 'description' => FWB_RULE,
                            ],
                        ]]);
                if ($e || ($j['result'] ?? '') !== 'saved') {
                    return [false, 'rule: ' . ($e ?: json_encode($j['validations'] ?? $j))];
                }
                fw_http($base . '/api/firewall/filter/apply', $c, $o + ['body' => (object)[]]);
            }
        }
        // 3. the address
        [$j, $e] = fw_http($base . '/api/firewall/alias_util/add/' . FWB_LIST, $c, $o + ['body' => ['address' => $ip]]);
        if ($e) {
            return [false, $e];
        }
        // open connections from the address are not closed by a new rule, so end them (best effort)
        fw_http($base . '/api/diagnostics/firewall/kill_states', $c, $o + ['body' => ['filter' => $ip]]);
        return [true, $warn];
    }

    // remove: alias_util/delete answers HTTP 200 even when nothing was removed, so the result is checked and the alias is read back
    [$j, $e] = fw_http($base . '/api/firewall/alias_util/delete/' . FWB_LIST, $c, $o + ['body' => ['address' => $ip]]);
    if ($e) {
        return [false, $e];
    }
    $list = fwb_opn_alias($base, $c, $o);
    if ($list === null) {
        $st = (string)($j['status'] ?? 'done');
        return $st === 'done' || $st === 'ok' ? [true, ''] : [false, 'alias_util/delete: ' . json_encode($j)];
    }
    if (!in_array($ip, $list['content'], true)) {
        return [true, ''];
    }
    // still there: rewrite the alias without the address
    $f = $list['fields'];
    $f['content'] = implode("\n", array_values(array_diff($list['content'], [$ip])));
    [$j2, $e2] = fw_http($base . '/api/firewall/alias/setItem/' . $list['uuid'], $c, $o + ['body' => ['alias' => $f]]);
    if ($e2 || ($j2['result'] ?? '') !== 'saved') {
        return [false, 'alias setItem: ' . ($e2 ?: json_encode($j2['validations'] ?? $j2))];
    }
    fw_http($base . '/api/firewall/alias/reconfigure', $c, $o + ['body' => (object)[]]);
    $again = fwb_opn_alias($base, $c, $o);
    if ($again !== null && in_array($ip, $again['content'], true)) {
        return [false, t('Adressen finns kvar i aliaset ' . FWB_LIST . ' efter borttagning', 'The address is still in the alias ' . FWB_LIST . ' after removal')];
    }
    return [true, ''];
}

// Reads the block alias from OPNsense: [uuid, the alias fields as setItem wants them, the addresses]. null if it cannot be read.
function fwb_opn_alias($base, $c, $o)
{
    [$j, $e] = fw_http($base . '/api/firewall/alias/getAliasUUID/' . FWB_LIST, $c, $o);
    if ($e || empty($j['uuid'])) {
        return null;
    }
    $uuid = (string)$j['uuid'];
    [$g, $e] = fw_http($base . '/api/firewall/alias/getItem/' . $uuid, $c, $o);
    if ($e || !is_array($g['alias'] ?? null)) {
        return null;
    }
    $fields = [];
    $content = [];
    foreach ($g['alias'] as $k => $v) {
        if (!is_array($v)) {
            $fields[$k] = $v;
            continue;
        }
        $sel = [];
        foreach ($v as $key => $opt) {
            if (is_array($opt) && !empty($opt['selected'])) {
                $sel[] = (string)$key;
            }
        }
        if ($k === 'content') {
            $content = $sel;
            continue;
        }
        $fields[$k] = implode(',', $sel);
    }
    return ['uuid' => $uuid, 'fields' => $fields, 'content' => $content];
}

// ---- pfSense (REST API v2 package) --------------------------------------------------------------------------------

function fwb_pfsense($op, $h, $c, $ip)
{
    $base = fw_base($h, $c, fw_def('pfsense'));
    $o = ['headers' => ['X-API-Key: ' . secret_dec($c['key'] ?? '')]];
    $wan = ($c['wan'] ?? '') ?: 'wan';

    [$j, $e] = fw_http($base . '/api/v2/firewall/aliases', $c, $o);
    if ($e) {
        return [false, $e];
    }
    $alias = null;
    foreach ($j['data'] ?? [] as $a) {
        if (($a['name'] ?? '') === FWB_LIST) {
            $alias = $a;
        }
    }
    $addr = $alias ? array_values((array)($alias['address'] ?? [])) : [FWB_PLACEHOLDER];
    $detail = $alias ? array_values((array)($alias['detail'] ?? [])) : ['VM Monitor placeholder'];
    while (count($detail) < count($addr)) {
        $detail[] = '';
    }

    if ($op === 'remove') {
        if (!$alias) {
            return [true, ''];
        }
        $keep = [];
        $keepDetail = [];
        foreach ($addr as $i => $a) {
            if ($a !== $ip) {
                $keep[] = $a;
                $keepDetail[] = $detail[$i];
            }
        }
        [$j, $e] = fw_http($base . '/api/v2/firewall/alias', $c, $o + ['method' => 'PATCH', 'body' => ['id' => $alias['id'], 'address' => $keep, 'detail' => $keepDetail]]);
        if ($e) {
            return [false, $e];
        }
        fw_http($base . '/api/v2/firewall/apply', $c, $o + ['body' => (object)[]]);
        return [true, ''];
    }

    if (!in_array($ip, $addr, true)) {
        $addr[] = $ip;
        $detail[] = 'VM Monitor ' . date('Y-m-d H:i');
    }
    if ($alias) {
        [$j, $e] = fw_http($base . '/api/v2/firewall/alias', $c, $o + ['method' => 'PATCH', 'body' => ['id' => $alias['id'], 'address' => $addr, 'detail' => $detail]]);
    } else {
        [$j, $e] = fw_http($base . '/api/v2/firewall/alias', $c, $o + ['body' => [
        'name' => FWB_LIST, 'type' => 'host', 'descr' => 'VM Monitor block list', 'address' => $addr, 'detail' => $detail,
                ]]);
    }
    if ($e) {
        return [false, 'alias: ' . $e];
    }

    [$j, $e] = fw_http($base . '/api/v2/firewall/rules', $c, $o);
    if ($e) {
        return [false, 'rules: ' . $e];
    }
    $found = false;
    foreach ($j['data'] ?? [] as $r) {
        if (($r['descr'] ?? '') === FWB_RULE) {
            $found = true;
        }
    }
    if (!$found) {
        [$j, $e] = fw_http($base . '/api/v2/firewall/rule', $c, $o + ['body' => [
        'type' => 'block', 'interface' => [$wan], 'ipprotocol' => 'inet', 'protocol' => null,
                    'source' => FWB_LIST, 'destination' => 'any', 'descr' => FWB_RULE, 'top' => true,
                ]]);
        if ($e) {
            return [false, 'rule: ' . $e];
        }
    }
    fw_http($base . '/api/v2/firewall/apply', $c, $o + ['body' => (object)[]]);
    return [true, ''];
}

// ---- FortiGate (REST API) -----------------------------------------------------------------------------------------

function fwb_fortigate($op, $h, $c, $ip)
{
    $base = fw_base($h, $c, fw_def('fortigate'));
    $o = ['headers' => ['Authorization: Bearer ' . secret_dec($c['key'] ?? '')]];
    $wan = ($c['wan'] ?? '') ?: 'wan1';
    $cmdb = $base . '/api/v2/cmdb/firewall';
    $name = 'vmmon-' . $ip;

    if ($op === 'remove') {
        [$j, $e, $code] = fw_http($cmdb . '/addrgrp/' . FWB_LIST . '/member/' . rawurlencode($name), $c, $o + ['method' => 'DELETE']);
        if ($e && $code !== 404 && $code !== 424) {
            return [false, 'group: ' . $e];
        }
        [$j, $e, $code] = fw_http($cmdb . '/address/' . rawurlencode($name), $c, $o + ['method' => 'DELETE']);
        if ($e && $code !== 404) {
            return [false, 'address: ' . $e];
        }
        return [true, ''];
    }

    // address objects: the placeholder that keeps the group non-empty, and the address to block
    foreach ([['vmmon-placeholder', FWB_PLACEHOLDER], [$name, $ip]] as [$n, $addr]) {
        [$j, $e, $code] = fw_http($cmdb . '/address/' . rawurlencode($n), $c, $o);
        if ($code === 404 || $code === 424) {
            [$j, $e] = fw_http($cmdb . '/address', $c, $o + ['body' => [
            'name' => $n, 'type' => 'ipmask', 'subnet' => $addr . ' 255.255.255.255', 'comment' => 'VM Monitor',
                    ]]);
        }
        if ($e) {
            return [false, 'address: ' . $e];
        }
    }
    // the group
    [$j, $e, $code] = fw_http($cmdb . '/addrgrp/' . FWB_LIST, $c, $o);
    if ($code === 404 || $code === 424) {
        [$j, $e] = fw_http($cmdb . '/addrgrp', $c, $o + ['body' => [
        'name' => FWB_LIST, 'member' => [['name' => 'vmmon-placeholder'], ['name' => $name]], 'comment' => 'VM Monitor block list',
                ]]);
        if ($e) {
            return [false, 'group: ' . $e];
        }
    } elseif ($e) {
        return [false, 'group: ' . $e];
    } else {
        $members = array_column($j['results'][0]['member'] ?? [], 'name');
        if (!in_array($name, $members, true)) {
            [$j, $e] = fw_http($cmdb . '/addrgrp/' . FWB_LIST . '/member', $c, $o + ['body' => ['name' => $name]]);
            if ($e) {
                return [false, 'group: ' . $e];
            }
        }
    }
    // the deny policy, moved to the top so that it is evaluated first
    [$j, $e] = fw_http($cmdb . '/policy?filter=' . rawurlencode('name==vmmon-block'), $c, $o);
    if ($e) {
        return [false, 'policy: ' . $e];
    }
    if (empty($j['results'])) {
        [$j, $e] = fw_http($cmdb . '/policy', $c, $o + ['body' => [
        'name' => 'vmmon-block',
                    'srcintf' => [['name' => $wan]],
                    'dstintf' => [['name' => 'any']],
                    'srcaddr' => [['name' => FWB_LIST]],
                    'dstaddr' => [['name' => 'all']],
                    'action' => 'deny',
                    'schedule' => 'always',
                    'service' => [['name' => 'ALL']],
                    'logtraffic' => 'all',
                    'comments' => 'VM Monitor block',
                ]]);
        if ($e) {
            return [false, 'policy: ' . $e];
        }
        $newId = $j['mkey'] ?? null;
        [$all] = fw_http($cmdb . '/policy?format=policyid', $c, $o);
        $first = $all['results'][0]['policyid'] ?? null;
        if ($newId !== null && $first !== null && (int)$first !== (int)$newId) {
            fw_http($cmdb . '/policy/' . (int)$newId . '?action=move&before=' . (int)$first, $c, $o + ['method' => 'PUT', 'body' => (object)[]]);
        }
    }
    return [true, ''];
}

// ---- UniFi Network (Integration API v1, zone-based firewall, version 9 and later) ---------------------------------
// One block policy per address and destination zone: source zone External + the address, destination every other zone.
// The policy names are "vmmon-block-<address>-<zone>", which is how they are found again when the block is removed.

function fwb_unifi($op, $h, $c, $ip)
{
    $base = fw_base($h, $c, fw_def('unifi')) . '/proxy/network/integration/v1';
    $o = ['headers' => ['X-API-KEY: ' . secret_dec($c['key'] ?? '')]];

    [$j, $e] = fw_http($base . '/sites', $c, $o);
    $site = $j['data'][0]['id'] ?? '';
    if ($e || $site === '') {
        return [false, 'site: ' . ($e ?: 'no site found')];
    }
    $sb = $base . '/sites/' . rawurlencode($site) . '/firewall';

    if ($op === 'remove') {
        $prefix = 'vmmon-block-' . $ip . '-';
        $offset = 0;
        $errs = [];
        for ($page = 0; $page < 20; $page++) {
            [$j, $e] = fw_http($sb . '/policies?offset=' . $offset . '&limit=100', $c, $o);
            if ($e) {
                return [false, 'policies: ' . $e];
            }
            foreach ($j['data'] ?? [] as $p) {
                if (strpos((string)($p['name'] ?? ''), $prefix) === 0) {
                    [, $e2] = fw_http($sb . '/policies/' . rawurlencode((string)$p['id']), $c, $o + ['method' => 'DELETE']);
                    if ($e2) {
                        $errs[] = $e2;
                    }
                }
            }
            $count = count($j['data'] ?? []);
            $offset += $count;
            if ($count < 100 || $offset >= (int)($j['totalCount'] ?? 0)) {
                break;
            }
        }
        return $errs ? [false, 'policy: ' . $errs[0]] : [true, ''];
    }

    [$z, $e] = fw_http($sb . '/zones', $c, $o);
    if ($e) {
        return [false, 'zones: ' . $e];
    }
    $ext = '';
    $dst = [];
    foreach ($z['data'] ?? [] as $zone) {
        if (strcasecmp((string)($zone['name'] ?? ''), 'External') === 0) {
            $ext = (string)$zone['id'];
        } else {
            $dst[(string)$zone['id']] = (string)($zone['name'] ?? '');
        }
    }
    if ($ext === '' || !$dst) {
        return [false, 'zones: External zone not found (zone-based firewall needed)'];
    }

    // existing policies for this address are not created again
    $have = [];
    [$j, $e] = fw_http($sb . '/policies?offset=0&limit=200', $c, $o);
    if ($e) {
        return [false, 'policies: ' . $e];
    }
    foreach ($j['data'] ?? [] as $p) {
        $have[(string)($p['name'] ?? '')] = 1;
    }
    foreach ($dst as $zid => $zname) {
        $name = 'vmmon-block-' . $ip . '-' . $zname;
        if (isset($have[$name])) {
            continue;
        }
        [, $e] = fw_http($sb . '/policies', $c, $o + ['body' => [
            'enabled' => true,
            'name' => $name,
            'description' => 'VM Monitor block',
            'action' => ['type' => 'BLOCK'],
            'source' => [
                'zoneId' => $ext,
                'trafficFilter' => [
                    'type' => 'IP_ADDRESS',
                    'ipAddressFilter' => [
                        'type' => 'IP_ADDRESSES',
                        'matchOpposite' => false,
                        'items' => [['type' => 'IP_ADDRESS', 'value' => $ip]],
                    ],
                ],
            ],
            'destination' => ['zoneId' => $zid],
            'ipProtocolScope' => ['ipVersion' => 'IPV4'],
            'loggingEnabled' => false,
        ]]);
        if ($e) {
            return [false, 'policy ' . $zname . ': ' . $e];
        }
    }
    return [true, ''];
}
