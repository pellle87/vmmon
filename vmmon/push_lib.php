<?php
// Notification channels ntfy and Web Push (browser/phone push without an app).
//
// ntfy: https://ntfy.sh (public) and/or your own ntfy server. Messages are published as JSON to the server root.
// Web Push: RFC 8030 (protocol), RFC 8291 (message encryption, aes128gcm) and RFC 8292 (VAPID). The phone or browser registers a subscription
// (assets/push.js + sw.js), the subscription is stored in the table push_subs and every alert is encrypted and sent to the push service of the browser.

function b64u($s)
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64u_dec($s)
{
    return base64_decode(strtr((string)$s, '-_', '+/') . str_repeat('=', (4 - strlen((string)$s) % 4) % 4));
}

// ---- ntfy ----------------------------------------------------------------------------------------------------------

// The servers a message goes to: ntfy.sh and/or the own server, each with its own topic and optional access token.
function ntfy_targets()
{
    $o = [];
    if (setting('ntfy_pub', '0') === '1' && trim((string)setting('ntfy_pub_topic', '')) !== '') {
        $o[] = ['label' => 'ntfy.sh', 'url' => 'https://ntfy.sh', 'topic' => trim((string)setting('ntfy_pub_topic', '')), 'token' => (string)secret('ntfy_pub_token')];
    }
    if (setting('ntfy_own', '0') === '1' && trim((string)setting('ntfy_own_url', '')) !== '' && trim((string)setting('ntfy_own_topic', '')) !== '') {
        $o[] = ['label' => t('egen server', 'own server'), 'url' => rtrim(trim((string)setting('ntfy_own_url', '')), '/'), 'topic' => trim((string)setting('ntfy_own_topic', '')), 'token' => (string)secret('ntfy_own_token')];
    }
    return $o;
}

// $level: alarm, repeat or ok. Returns null if every configured server accepted the message, otherwise the error text.
function ntfy_send($title, $body, $level = 'alarm', $click = '')
{
    $tg = ntfy_targets();
    if (!$tg) {
        return t('ntfy är inte konfigurerat (Inställningar → Notifieringar → ntfy)', 'ntfy is not configured (Settings → Notifications → ntfy)');
    }
    $prio = $level === 'ok' ? 3 : 4;
    $tags = $level === 'ok' ? ['white_check_mark'] : ($level === 'repeat' ? ['warning'] : ['rotating_light']);
    $errs = [];
    foreach ($tg as $x) {
        $msg = ['topic' => $x['topic'], 'title' => mb_substr((string)$title, 0, 250), 'message' => mb_substr((string)$body, 0, 3500), 'priority' => $prio, 'tags' => $tags];
        if ($click !== '') {
            $msg['click'] = $click;
        }
        $hd = ['Content-Type: application/json'];
        $tok = trim($x['token']);
        if ($tok !== '') {
            $hd[] = 'Authorization: ' . (strpos($tok, ':') !== false ? 'Basic ' . base64_encode($tok) : 'Bearer ' . $tok);
        }
        $c = curl_init($x['url'] . '/');
        curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode($msg, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => $hd, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 10]);
        $r = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $er = curl_error($c);
        curl_close($c);
        if ($code < 200 || $code >= 300) {
            $errs[] = $x['label'] . ': ' . ($er ?: 'HTTP ' . $code . ' ' . substr(trim((string)$r), 0, 100));
        }
    }
    return $errs ? implode('; ', $errs) : null;
}

// ---- Web Push ------------------------------------------------------------------------------------------------------

function ec_pub_raw($pkey)
{
    $d = openssl_pkey_get_details($pkey);
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

// The server's VAPID key pair (created on first use). Returns [private key PEM, public key base64url] or null.
function vapid_keys()
{
    $pub = (string)setting('vapid_pub', '');
    $pem = (string)secret('vapid_priv');
    if ($pub !== '' && $pem !== '') {
        return [$pem, $pub];
    }
    $k = @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$k) {
        return null;
    }
    openssl_pkey_export($k, $pem);
    $pub = b64u(ec_pub_raw($k));
    set_setting('vapid_pub', $pub);
    set_secret('vapid_priv', $pem);
    return [$pem, $pub];
}

// DER ECDSA signature -> raw r||s (64 bytes) as JWT ES256 wants it
function ecdsa_der_to_raw($der)
{
    $o = 2;
    if (ord($der[1]) & 0x80) {
        $o += ord($der[1]) & 0x7f;
    }
    $rl = ord($der[$o + 1]);
    $r = substr($der, $o + 2, $rl);
    $o2 = $o + 2 + $rl;
    $sl = ord($der[$o2 + 1]);
    $s = substr($der, $o2 + 2, $sl);
    return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
}

function vapid_jwt($pem, $aud, $sub)
{
    $in = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $sub]));
    openssl_sign($in, $der, $pem, OPENSSL_ALGO_SHA256);
    return $in . '.' . b64u(ecdsa_der_to_raw($der));
}

function ec_pem_from_raw($raw)
{
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

// Encrypts a payload for a subscription (RFC 8291, aes128gcm). $asKey/$salt can be given for tests, otherwise they are random.
function webpush_encrypt($payload, $uaPublic, $authSecret, $asKey = null, $salt = null)
{
    if ($asKey === null) {
        $asKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    }
    $salt = $salt ?? random_bytes(16);
    $asPub = ec_pub_raw($asKey);
    $peer = openssl_pkey_get_public(ec_pem_from_raw($uaPublic));
    if (!$peer) {
        return null;
    }
    $secret = openssl_pkey_derive($peer, $asKey, 32);
    if ($secret === false) {
        return null;
    }
    $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $uaPublic . $asPub, $authSecret);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $tag = '';
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ct === false) {
        return null;
    }
    return $salt . pack('N', 4096) . chr(strlen($asPub)) . $asPub . $ct . $tag;
}

// Sends one message to one subscription. Returns [ok, http code, error text]. 404/410 mean that the subscription is gone.
function webpush_send_one($sub, $payload, $urgency = 'high')
{
    $keys = vapid_keys();
    if (!$keys) {
        return [false, 0, 'no VAPID key (is the PHP openssl extension available?)'];
    }
    $body = webpush_encrypt($payload, b64u_dec($sub['p256dh']), b64u_dec($sub['auth']));
    if ($body === null) {
        return [false, 0, 'encryption failed'];
    }
    $p = parse_url($sub['endpoint']);
    $aud = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    $from = trim((string)setting('smtp_from', ''));
    $subj = filter_var($from, FILTER_VALIDATE_EMAIL) ? 'mailto:' . $from : 'https://' . ($_SERVER['HTTP_HOST'] ?? 'vm-monitor.com');
    $jwt = vapid_jwt($keys[0], $aud, $subj);
    $c = curl_init($sub['endpoint']);
    curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => [
        'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: ' . $urgency,
        'Authorization: vapid t=' . $jwt . ', k=' . $keys[1],
    ]]);
    $r = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    $er = curl_error($c);
    curl_close($c);
    return [$code >= 200 && $code < 300, $code, $code >= 200 && $code < 300 ? '' : ($er ?: 'HTTP ' . $code . ' ' . substr(trim((string)$r), 0, 120))];
}

function push_has_subs()
{
    try {
        return (int)db()->query('SELECT COUNT(*) FROM push_subs')->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

// Sends to every registered device. Returns null if at least one device got it (or there is none and $needOne is false), otherwise the error text.
function push_send($title, $body, $level = 'alarm', $url = '')
{
    try {
        $subs = db()->query('SELECT * FROM push_subs')->fetchAll();
    } catch (Throwable $e) {
        return t('Tabellen push_subs saknas (kör uppdateringen)', 'The table push_subs is missing (run the update)');
    }
    if (!$subs) {
        return t('Ingen enhet är registrerad för push (Inställningar → Notifieringar → Push)', 'No device is registered for push (Settings → Notifications → Push)');
    }
    $payload = json_encode(['title' => mb_substr((string)$title, 0, 120), 'body' => mb_substr((string)$body, 0, 400), 'level' => $level, 'url' => $url ?: './', 'tag' => 'vmmon-' . substr(md5((string)$title), 0, 8)], JSON_UNESCAPED_UNICODE);
    $okN = 0;
    $errs = [];
    foreach ($subs as $s) {
        [$ok, $code, $err] = webpush_send_one($s, $payload, $level === 'ok' ? 'normal' : 'high');
        if ($ok) {
            $okN++;
            db()->prepare('UPDATE push_subs SET last_ok=NOW(),last_err=NULL WHERE id=?')->execute([$s['id']]);
        } elseif ($code === 404 || $code === 410) {
            db()->prepare('DELETE FROM push_subs WHERE id=?')->execute([$s['id']]);
            applog('info', 'notify', 'Push device removed (the subscription has expired): ' . ($s['label'] ?: '#' . $s['id']));
        } else {
            db()->prepare('UPDATE push_subs SET last_err=? WHERE id=?')->execute([mb_substr($err, 0, 250), $s['id']]);
            $errs[] = ($s['label'] ?: '#' . $s['id']) . ': ' . $err;
        }
    }
    return $okN > 0 || !$errs ? null : implode('; ', $errs);
}
