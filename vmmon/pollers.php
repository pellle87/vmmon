<?php
require 'config.php';
require 'lib.php';
need_login();
track_user();
csrf_check();
if (!is_admin()) {
    http_response_code(403);
    exit(t('Bara administratörer.', 'Administrators only.'));
}
$pdo = db();
$newToken = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['a'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    try {
        if ($a === 'add') {
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60);
            if ($name !== '') {
                $tok = poller_new_token();
                $pdo->prepare('INSERT INTO pollers(name,token_hash) VALUES(?,?)')->execute([$name, poller_hash($tok)]);
                applog('info', 'config', 'Poller added: ' . $name);
                $newToken = [$name, $tok];
            }
        } elseif ($a === 'rotate' && $id) {
            $tok = poller_new_token();
            $pdo->prepare('UPDATE pollers SET token_hash=? WHERE id=?')->execute([poller_hash($tok), $id]);
            applog('info', 'config', 'Poller key replaced (poller id ' . $id . ')');
            $nm = $pdo->prepare('SELECT name FROM pollers WHERE id=?');
            $nm->execute([$id]);
            $newToken = [(string)$nm->fetchColumn(), $tok];
        } elseif ($a === 'toggle' && $id) {
            $pdo->prepare('UPDATE pollers SET enabled=1-enabled WHERE id=?')->execute([$id]);
        } elseif ($a === 'del' && $id) {
            $pdo->prepare('UPDATE servers SET poller_id=NULL WHERE poller_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM pollers WHERE id=?')->execute([$id]);
            applog('info', 'config', 'Poller removed (id ' . $id . ')');
        } elseif ($a === 'alert_save') {
            $st = $pdo->prepare('UPDATE pollers SET alert_min=?,repeat_min=? WHERE id=?');
            foreach ((array)($_POST['alert'] ?? []) as $pid => $v) {
                $am = max(0, min(1440, (int)$v));
                $rp = max(0, min(10080, (int)($_POST['repeat'][$pid] ?? 0)));
                $st->execute([$am, $rp, (int)$pid]);
            }
            applog('info', 'config', 'Poller alarm settings saved');
            $_SESSION['flash'] = t('Larminställningarna sparades.', 'Alarm settings saved.');
        } elseif ($a === 'alert_test' && $id) {
            $st = $pdo->prepare('SELECT * FROM pollers WHERE id=?');
            $st->execute([$id]);
            $tp = $st->fetch();
            if ($tp) {
                $res = poller_notify('alarm', $tp, '[TEST] ' . sprintf(t('Testlarm för poller "%s"', 'Test alarm for poller "%s"'), $tp['name']));
                $_SESSION['flash'] = $res ? implode(' · ', $res) : t('Ingen notiskanal är inställd (Konfiguration → Notifieringar).', 'No notification channel is set up (Configuration → Notifications).');
            }
        } elseif ($a === 'assign') {
            $valid = array_map('intval', $pdo->query('SELECT id FROM pollers')->fetchAll(PDO::FETCH_COLUMN));
            $st = $pdo->prepare('UPDATE servers SET poller_id=? WHERE id=? AND is_services=0');
            $n = 0;
            foreach ((array)($_POST['p'] ?? []) as $sid => $pid) {
                $pid = (int)$pid;
                $st->execute([$pid > 0 && in_array($pid, $valid, true) ? $pid : null, (int)$sid]);
                $n += $st->rowCount();
            }
            applog('info', 'config', 'Poller assignment saved (' . $n . ' devices changed)');
            $_SESSION['flash'] = sprintf(t('Sparat – %d enheter ändrades.', 'Saved – %d devices changed.'), $n);
        }
    } catch (Throwable $e) {
        $_SESSION['flash'] = t('Fel: ', 'Error: ') . $e->getMessage() . ' (' . t('kör uppdateringarna sql/4.31.sql och sql/4.32.sql', 'run the updates sql/4.31.sql and sql/4.32.sql') . ')';
    }
    if ($newToken === null) {
        header('Location: pollers.php');
        exit;
    }
}

$pollers = [];
$tbl = true;
try {
    $pollers = $pdo->query('SELECT p.*,(SELECT COUNT(*) FROM servers s WHERE s.poller_id=p.id) devs FROM pollers p ORDER BY p.name')->fetchAll();
} catch (Throwable $e) {
    $tbl = false;
}
$servers = [];
if ($tbl) {
    $servers = $pdo->query('SELECT id,name,host,poller_id FROM servers WHERE is_services=0 ORDER BY name')->fetchAll();
}
$base = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'monitor.example.com') . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/x')), '/');

top('Pollers');
flash();
?>
<h2>Pollers</h2>
<p class="mut"><?= t('En poller är en liten container på en annan plats (till exempel ett annat kontor) som kör ping-, TCP- och URL-kontroller för enheterna där och rapporterar resultaten hit över HTTPS med en nyckel. Enheter som tilldelats en poller kontrolleras inte av den här servern för dessa kontroller. SNMP, Zabbix och andra källor läses fortfarande härifrån.', 'A poller is a small container at another location (for example another office) that runs ping, TCP and URL checks for the devices there and reports the results here over HTTPS with a key. Devices assigned to a poller are not checked by this server for those checks. SNMP, Zabbix and other sources are still read from here.') ?></p>
<?php if (!$tbl) : ?>
    <p class="card badt"><?= t('Tabellen pollers saknas – kör uppdateringen (sql/4.31.sql).', 'The pollers table is missing – run the update (sql/4.31.sql).') ?></p>
<?php else : ?>
    <?php if ($newToken) : ?>
        <div class="card" style="border-color:var(--ok)">
            <b><?= t('Nyckel för', 'Key for') ?> <?= h($newToken[0]) ?></b> – <?= t('visas bara nu, kopiera den.', 'shown only now, copy it.') ?><br>
            <code style="user-select:all;word-break:break-all"><?= h($newToken[1]) ?></code>
            <pre style="white-space:pre-wrap;margin:10px 0 0">docker run -d --name vmmon-poller --restart unless-stopped \
  -e VMMON_URL=<?= h($base) ?> \
  -e POLLER_KEY=<?= h($newToken[1]) ?> \
  ghcr.io/pellle87/vmmon-poller:latest</pre>
        </div>
    <?php endif; ?>

    <form method="post" class="card inline"><?= csrf_field() ?><input type="hidden" name="a" value="add">
        <input name="name" placeholder="<?= t('Namn (till exempel Kontor Malmö)', 'Name (for example Office Malmö)') ?>" maxlength="60" required>
        <button class="btn"><?= t('Lägg till poller', 'Add poller') ?></button>
    </form>

    <table class="card"<?= tc_attr('pollers') ?>>
        <tr><th data-k="name"><?= t('Namn', 'Name') ?></th><th data-k="st"><?= t('Status', 'Status') ?></th><th data-k="seen"><?= t('Senast sedd', 'Last seen') ?></th><th data-k="ip"><?= t('Adress', 'Address') ?></th><th data-k="ver"><?= t('Version', 'Version') ?></th><th data-k="dev"><?= t('Enheter', 'Devices') ?></th><th></th></tr>
        <?php foreach ($pollers as $p) : $on = poller_online($p); ?>
            <tr class="<?= $p['enabled'] ? '' : 'dim' ?>">
                <td><b><?= h($p['name']) ?></b></td>
                <td class="<?= !$p['enabled'] ? 'mut' : ($on ? 'okt' : ($p['last_seen'] ? 'badt' : 'mut')) ?>"><?= !$p['enabled'] ? t('avstängd', 'disabled') : ($on ? 'online' : ($p['last_seen'] ? 'offline' : t('har aldrig anslutit', 'never connected'))) ?></td>
                <td><?= h($p['last_seen'] ?: '–') ?></td>
                <td><?= h($p['last_ip'] ?: '–') ?></td>
                <td><?= h($p['version'] ?: '–') ?></td>
                <td><?= (int)$p['devs'] ?></td>
                <td class="inline">
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="toggle"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn"><?= $p['enabled'] ? t('Stäng av', 'Disable') : t('Aktivera', 'Enable') ?></button></form>
                    <form method="post" onsubmit="return confirm('<?= h(t('Byta nyckel? Den gamla slutar fungera direkt.', 'Replace the key? The old one stops working at once.')) ?>')"><?= csrf_field() ?><input type="hidden" name="a" value="rotate"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn"><?= t('Ny nyckel', 'New key') ?></button></form>
                    <form method="post" onsubmit="return confirm('<?= h(t('Ta bort pollern? Dess enheter kontrolleras härifrån igen.', 'Remove the poller? Its devices are checked from here again.')) ?>')"><?= csrf_field() ?><input type="hidden" name="a" value="del"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn danger"><?= t('Ta bort', 'Delete') ?></button></form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>

    <?php if ($pollers) : ?>
        <h3><?= t('Larm när en poller inte rapporterar', 'Alarm when a poller does not report') ?></h3>
        <p class="mut"><?= t('Larmet skickas på alla notiskanaler som är inställda (e-post, Telegram, webhook, Signal, SMS, ntfy, Web Push och Helpdesk) och en gång till när pollern rapporterar igen. Pollern räknas som offline efter antalet minuter nedan. 0 stänger av larmet. Pollers som aldrig har anslutit larmar inte.', 'The alarm is sent on every notification channel that is set up (email, Telegram, webhook, Signal, SMS, ntfy, Web Push and Helpdesk) and once more when the poller reports again. The poller counts as offline after the number of minutes below. 0 switches the alarm off. Pollers that have never connected do not alarm.') ?></p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="alert_save">
            <table class="card"<?= tc_attr('pollers_alarm') ?>>
                <tr><th data-k="name"><?= t('Namn', 'Name') ?></th><th data-k="after"><?= t('Larma efter (minuter)', 'Alarm after (minutes)') ?></th><th data-k="rep"><?= t('Påminn var (minuter, 0 = aldrig)', 'Remind every (minutes, 0 = never)') ?></th></tr>
                <?php foreach ($pollers as $p) : ?>
                    <tr>
                        <td><?= h($p['name']) ?></td>
                        <td><input type="number" name="alert[<?= (int)$p['id'] ?>]" value="<?= (int)$p['alert_min'] ?>" min="0" max="1440" style="width:90px"></td>
                        <td><input type="number" name="repeat[<?= (int)$p['id'] ?>]" value="<?= (int)$p['repeat_min'] ?>" min="0" max="10080" style="width:90px"></td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <button class="btn"><?= t('Spara', 'Save') ?></button>
        </form>
        <form method="post" class="inline" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="a" value="alert_test">
            <select name="id"><?php foreach ($pollers as $p) : ?><option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?></option><?php endforeach; ?></select>
            <button class="btn"><?= t('Skicka testlarm', 'Send test alarm') ?></button>
        </form>
    <?php endif; ?>

    <?php if ($pollers) : ?>
        <h3><?= t('Vilka enheter kontrolleras av vilken poller', 'Which poller checks which device') ?></h3>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="assign">
            <table class="card"<?= tc_attr('pollers_dev') ?>>
                <tr><th data-k="name"><?= t('Enhet', 'Device') ?></th><th data-k="host"><?= t('Adress', 'Address') ?></th><th data-k="p">Poller</th></tr>
                <?php foreach ($servers as $s) : ?>
                    <tr>
                        <td><?= h($s['name']) ?></td>
                        <td><?= h($s['host']) ?></td>
                        <td><select name="p[<?= (int)$s['id'] ?>]"><option value="0"><?= t('Den här servern', 'This server') ?></option><?php foreach ($pollers as $p) : ?><option value="<?= (int)$p['id'] ?>" <?= (int)$s['poller_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?></select></td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <button class="btn"><?= t('Spara', 'Save') ?></button>
        </form>
    <?php endif; ?>
<?php endif; ?>
<?php bottom(); ?>
