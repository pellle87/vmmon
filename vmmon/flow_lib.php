<?php
// Flow data (NetFlow v5/v9, IPFIX and sFlow v5): parsing of UDP packets and summary per 5-minute bucket.
// No single flows are saved, only totals per exporter and bucket: top source/destination addresses, services and protocols.
//
// A parsed record is ['src'=>ip,'dst'=>ip,'sp'=>int,'dp'=>int,'pr'=>int,'b'=>bytes,'p'=>packets].
// Byte and packet counts of sampled data (sFlow, NetFlow v5 with sampling) are already multiplied by the sampling rate.

const FLOW_TOP = 100;
const FLOW_MAX_KEYS = 40000;

function fl_u($d, $o, $n)
{
    if ($o < 0 || $o + $n > strlen($d)) {
        throw new RuntimeException('short');
    }
    if ($n === 1) {
        return ord($d[$o]);
    }
    if ($n === 2) {
        return unpack('n', substr($d, $o, 2))[1];
    }
    if ($n === 4) {
        return unpack('N', substr($d, $o, 4))[1];
    }
    $v = 0;
    for ($i = 0; $i < $n; $i++) {
        $v = $v * 256 + ord($d[$o + $i]);
    }
    return $v;
}

function fl_ip($d, $o, $n)
{
    if ($o < 0 || $o + $n > strlen($d)) {
        throw new RuntimeException('short');
    }
    $s = @inet_ntop(substr($d, $o, $n));
    return $s === false ? '' : $s;
}

function fl_proto_name($p)
{
    static $m = [1 => 'icmp', 6 => 'tcp', 17 => 'udp', 47 => 'gre', 50 => 'esp', 51 => 'ah', 58 => 'icmp6', 89 => 'ospf', 112 => 'vrrp', 132 => 'sctp'];
    return $m[$p] ?? (string)$p;
}

// Entry point. Returns [protocol name, records, exporter address or ''].
// $tpl keeps the NetFlow v9 / IPFIX templates per exporter (passed by reference and reused between packets).
function fl_parse($d, $exp, &$tpl)
{
    try {
        if (strlen($d) < 8) {
            return ['', [], ''];
        }
        if (fl_u($d, 0, 2) === 0 && strlen($d) >= 28 && fl_u($d, 0, 4) === 5) {
            [$r, $agent] = fl_sflow($d);
            return ['sflow', $r, $agent];
        }
        $v = fl_u($d, 0, 2);
        if ($v === 5) {
            return ['netflow5', fl_v5($d), ''];
        }
        if ($v === 9) {
            return ['netflow9', fl_tpl_packet($d, $exp, $tpl, false), ''];
        }
        if ($v === 10) {
            return ['ipfix', fl_tpl_packet($d, $exp, $tpl, true), ''];
        }
    } catch (Throwable $e) {
        return ['', [], ''];
    }
    return ['', [], ''];
}

function fl_v5($d)
{
    $n = min(fl_u($d, 2, 2), 30);
    $mul = max(1, fl_u($d, 22, 2) & 0x3fff);
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $o = 24 + 48 * $i;
        if ($o + 48 > strlen($d)) {
            break;
        }
        $out[] = [
            'src' => fl_ip($d, $o, 4),
            'dst' => fl_ip($d, $o + 4, 4),
            'p' => fl_u($d, $o + 16, 4) * $mul,
            'b' => fl_u($d, $o + 20, 4) * $mul,
            'sp' => fl_u($d, $o + 32, 2),
            'dp' => fl_u($d, $o + 34, 2),
            'pr' => fl_u($d, $o + 38, 1),
        ];
    }
    return $out;
}

// NetFlow v9 and IPFIX share the template idea; they differ in the header and the set numbers.
function fl_tpl_packet($d, $exp, &$tpl, $ipfix)
{
    $len = strlen($d);
    if ($ipfix) {
        $dom = fl_u($d, 12, 4);
        $o = 16;
        $len = min($len, max(16, fl_u($d, 2, 2)));
        $tplSet = 2;
        $optSet = 3;
    } else {
        $dom = fl_u($d, 16, 4);
        $o = 20;
        $tplSet = 0;
        $optSet = 1;
    }
    $key = $exp . '|' . $dom;
    $out = [];
    while ($o + 4 <= $len) {
        $id = fl_u($d, $o, 2);
        $sl = fl_u($d, $o + 2, 2);
        if ($sl < 4 || $o + $sl > $len) {
            break;
        }
        $end = $o + $sl;
        $p = $o + 4;
        if ($id === $tplSet) {
            while ($p + 4 <= $end) {
                $tid = fl_u($d, $p, 2);
                $fc = fl_u($d, $p + 2, 2);
                $p += 4;
                $fields = [];
                for ($i = 0; $i < $fc && $p + 4 <= $end; $i++) {
                    $t = fl_u($d, $p, 2);
                    $l = fl_u($d, $p + 2, 2);
                    $p += 4;
                    if ($ipfix && ($t & 0x8000)) {
                        $t = -1;
                        $p += 4;
                    }
                    $fields[] = [$t, $l];
                }
                if (count($fields) === $fc && $tid >= 256) {
                    if (!isset($tpl[$key]) && count($tpl) > 500) {
                        $tpl = [];
                    }
                    $tpl[$key][$tid] = $fields;
                    if (count($tpl[$key]) > 200) {
                        array_shift($tpl[$key]);
                    }
                }
            }
        } elseif ($id >= 256 && isset($tpl[$key][$id])) {
            $fields = $tpl[$key][$id];
            $min = 0;
            foreach ($fields as [$t, $l]) {
                $min += $l === 65535 ? 1 : $l;
            }
            while ($p + max(1, $min) <= $end) {
                $rec = [];
                foreach ($fields as [$t, $l]) {
                    if ($l === 65535) {
                        $l = fl_u($d, $p, 1);
                        $p++;
                        if ($l === 255) {
                            $l = fl_u($d, $p, 2);
                            $p += 2;
                        }
                    }
                    if ($p + $l > $end) {
                        break 2;
                    }
                    fl_field($rec, $t, $d, $p, $l);
                    $p += $l;
                }
                if (isset($rec['src'], $rec['dst'])) {
                    $rec += ['sp' => 0, 'dp' => 0, 'pr' => 0, 'b' => 0, 'p' => 0];
                    $out[] = $rec;
                }
                if (count($out) >= 2000) {
                    break 2;
                }
            }
        }
        $o = $end;
    }
    return $out;
}

function fl_field(&$rec, $t, $d, $p, $l)
{
    switch ($t) {
        case 8:
            if ($l === 4) {
                $rec['src'] = fl_ip($d, $p, 4);
            }
            break;
        case 12:
            if ($l === 4) {
                $rec['dst'] = fl_ip($d, $p, 4);
            }
            break;
        case 27:
            if ($l === 16) {
                $rec['src'] = fl_ip($d, $p, 16);
            }
            break;
        case 28:
            if ($l === 16) {
                $rec['dst'] = fl_ip($d, $p, 16);
            }
            break;
        case 7:
            $rec['sp'] = fl_u($d, $p, min($l, 2));
            break;
        case 11:
            $rec['dp'] = fl_u($d, $p, min($l, 2));
            break;
        case 4:
            $rec['pr'] = fl_u($d, $p, 1);
            break;
        case 1:
        case 85:
            $rec['b'] = fl_u($d, $p, min($l, 8));
            break;
        case 2:
        case 86:
            $rec['p'] = fl_u($d, $p, min($l, 8));
            break;
    }
}

// sFlow v5: samples of packet headers. Returns [records, agent address].
function fl_sflow($d)
{
    $at = fl_u($d, 4, 4);
    $o = 8;
    $agent = '';
    if ($at === 1) {
        $agent = fl_ip($d, $o, 4);
        $o += 4;
    } elseif ($at === 2) {
        $agent = fl_ip($d, $o, 16);
        $o += 16;
    } else {
        return [[], ''];
    }
    $o += 8;
    $o += 4;
    $n = min(fl_u($d, $o, 4), 64);
    $o += 4;
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $tag = fl_u($d, $o, 4);
        $sl = fl_u($d, $o + 4, 4);
        $body = substr($d, $o + 8, $sl);
        $o += 8 + $sl;
        if (strlen($body) < $sl) {
            break;
        }
        $fmt = $tag & 0xfff;
        if (($tag >> 12) !== 0 || ($fmt !== 1 && $fmt !== 3)) {
            continue;
        }
        if ($fmt === 1) {
            $rate = fl_u($body, 8, 4);
            $nr = fl_u($body, 28, 4);
            $p = 32;
        } else {
            $rate = fl_u($body, 12, 4);
            $nr = fl_u($body, 40, 4);
            $p = 44;
        }
        $rate = max(1, $rate);
        for ($j = 0; $j < min($nr, 32); $j++) {
            $rt = fl_u($body, $p, 4);
            $rl = fl_u($body, $p + 4, 4);
            $rb = substr($body, $p + 8, $rl);
            $p += 8 + $rl;
            if ($rt !== 1 || strlen($rb) < 16 || fl_u($rb, 0, 4) !== 1) {
                continue;
            }
            $frame = fl_u($rb, 4, 4);
            $hs = fl_u($rb, 12, 4);
            $rec = fl_eth(substr($rb, 16, $hs));
            if ($rec) {
                $rec['b'] = $frame * $rate;
                $rec['p'] = $rate;
                $out[] = $rec;
            }
        }
    }
    return [$out, $agent];
}

// Ethernet header (with VLAN tags) + IPv4 or IPv6.
function fl_eth($h)
{
    try {
        $et = fl_u($h, 12, 2);
        $p = 14;
        while (($et === 0x8100 || $et === 0x88a8) && $p + 4 <= strlen($h)) {
            $et = fl_u($h, $p + 2, 2);
            $p += 4;
        }
        if ($et === 0x0800) {
            $ihl = (fl_u($h, $p, 1) & 15) * 4;
            $pr = fl_u($h, $p + 9, 1);
            $r = ['src' => fl_ip($h, $p + 12, 4), 'dst' => fl_ip($h, $p + 16, 4), 'pr' => $pr, 'sp' => 0, 'dp' => 0];
            $q = $p + $ihl;
        } elseif ($et === 0x86dd) {
            $pr = fl_u($h, $p + 6, 1);
            $r = ['src' => fl_ip($h, $p + 8, 16), 'dst' => fl_ip($h, $p + 24, 16), 'pr' => $pr, 'sp' => 0, 'dp' => 0];
            $q = $p + 40;
        } else {
            return null;
        }
        if (($pr === 6 || $pr === 17) && $q + 4 <= strlen($h)) {
            $r['sp'] = fl_u($h, $q, 2);
            $r['dp'] = fl_u($h, $q + 2, 2);
        }
        return $r;
    } catch (Throwable $e) {
        return null;
    }
}

// Adds records to the in-memory summary. $agg key: "bucket|exporter|kind|value" => [bytes, packets, flows].
// kinds: s = source address, d = destination address, p = service (protocol/port), r = protocol, t = total.
function fl_add(&$agg, $bk, $exp, $recs)
{
    foreach ($recs as $r) {
        $b = (int)$r['b'];
        $p = (int)$r['p'];
        $pn = fl_proto_name((int)$r['pr']);
        $svc = $pn;
        if ($r['pr'] === 6 || $r['pr'] === 17) {
            $ports = array_filter([(int)$r['sp'], (int)$r['dp']]);
            $svc = $pn . '/' . ($ports ? min($ports) : 0);
        }
        foreach (['s' => $r['src'], 'd' => $r['dst'], 'p' => $svc, 'r' => $pn, 't' => ''] as $k => $v) {
            $key = $bk . '|' . $exp . '|' . $k . '|' . substr((string)$v, 0, 64);
            if (!isset($agg[$key])) {
                if (count($agg) >= FLOW_MAX_KEYS && $k !== 't' && $k !== 'r') {
                    $key = $bk . '|' . $exp . '|' . $k . '|(other)';
                    if (!isset($agg[$key])) {
                        $agg[$key] = [0, 0, 0];
                    }
                } else {
                    $agg[$key] = [0, 0, 0];
                }
            }
            $agg[$key][0] += $b;
            $agg[$key][1] += $p;
            $agg[$key][2]++;
        }
    }
}

// Writes the summary (additive, so it can be called repeatedly). Only the largest FLOW_TOP values per kind are kept, the rest goes to "(other)".
function fl_flush(&$agg)
{
    if (!$agg) {
        return 0;
    }
    $grp = [];
    foreach ($agg as $key => $a) {
        [$bk, $exp, $k, $v] = explode('|', $key, 4);
        $grp[$bk . '|' . $exp . '|' . $k][$v] = $a;
    }
    $agg = [];
    $rows = [];
    foreach ($grp as $g => $vals) {
        [$bk, $exp, $k] = explode('|', $g, 3);
        if (in_array($k, ['s', 'd', 'p'], true) && count($vals) > FLOW_TOP) {
            uasort($vals, fn($x, $y) => $y[0] <=> $x[0]);
            $keep = array_slice($vals, 0, FLOW_TOP, true);
            $rest = array_slice($vals, FLOW_TOP, null, true);
            $o = $keep['(other)'] ?? [0, 0, 0];
            foreach ($rest as $x) {
                $o[0] += $x[0];
                $o[1] += $x[1];
                $o[2] += $x[2];
            }
            $keep['(other)'] = $o;
            $vals = $keep;
        }
        foreach ($vals as $v => $a) {
            $rows[] = [date('Y-m-d H:i:s', (int)$bk), $exp, $k, (string)$v, $a[0], $a[1], $a[2]];
        }
    }
    foreach (array_chunk($rows, 200) as $ch) {
        $ph = implode(',', array_fill(0, count($ch), '(?,?,?,?,?,?,?)'));
        $p = [];
        foreach ($ch as $r) {
            array_push($p, ...$r);
        }
        db()->prepare('INSERT INTO flow_agg(bk,exp,k,v,bytes,pkts,flows) VALUES ' . $ph . ' ON DUPLICATE KEY UPDATE bytes=bytes+VALUES(bytes),pkts=pkts+VALUES(pkts),flows=flows+VALUES(flows)')->execute($p);
    }
    return count($rows);
}

// Exporters that may send: monitored devices (address in the device list) plus addresses listed under flow_allow.
function fl_allowed_ips()
{
    $ok = [];
    foreach (db()->query('SELECT host FROM servers')->fetchAll(PDO::FETCH_COLUMN) as $h) {
        $h = trim((string)$h);
        if (filter_var($h, FILTER_VALIDATE_IP)) {
            $ok[$h] = 1;
        } elseif ($h !== '') {
            $r = @gethostbyname($h);
            if ($r !== $h) {
                $ok[$r] = 1;
            }
        }
    }
    foreach (preg_split('/[\s,;]+/', (string)setting('flow_allow', '')) as $a) {
        if (filter_var($a, FILTER_VALIDATE_IP)) {
            $ok[$a] = 1;
        }
    }
    return $ok;
}

function fl_cfg()
{
    $p = (int)setting('flow_port', 2055);
    $s = (int)setting('sflow_port', 6343);
    $on = setting('flow_on', '0') === '1';
    return [
        'on' => $on,
        'flow_port' => $on && $p > 0 && $p < 65536 ? $p : 0,
        'sflow_port' => $on && $s > 0 && $s < 65536 ? $s : 0,
        'keep' => max(1, min(365, (int)setting('flow_keep', 14))),
    ];
}
