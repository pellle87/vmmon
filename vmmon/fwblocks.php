<?php
// Blocks tab: IP addresses that VM Monitor has blocked (or wants to block) on a firewall, see fwblock_lib.php.
require 'config.php';
require 'lib.php';
need_login();
track_user();
csrf_check();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !is_admin()) {
    http_response_code(403);
    exit(t('Du har bara läsbehörighet.', 'You have read-only access.'));
}
$adm = is_admin();
$ok = true;
try {
    db()->query('SELECT 1 FROM fw_blocks LIMIT 1');
} catch (Throwable $e) {
    $ok = false;
}

if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['a'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($a === 'approve' && $id) {
        $done = fwb_apply($id);
        $_SESSION['flash'] = $done
        ? t('Adressen blockerades.', 'The address was blocked.')
        : t('Blockeringen utfördes inte: ', 'The block was not carried out: ') . (fwb_row($id)['error'] ?? '');
    }
    if ($a === 'reject' && $id) {
        db()->prepare("UPDATE fw_blocks SET status='rejected' WHERE id=? AND status='pending'")->execute([$id]);
        $_SESSION['flash'] = t('Förslaget avvisades.', 'The proposal was rejected.');
    }
    if ($a === 'remove' && $id) {
        $_SESSION['flash'] = fwb_remove($id, 'removed by ' . ($_SESSION['u']['username'] ?? 'user'))
        ? t('Blockeringen togs bort från brandväggen.', 'The block was removed from the firewall.')
        : t('Kunde inte ta bort blockeringen: ', 'Could not remove the block: ') . (fwb_row($id)['error'] ?? '');
    }
    if ($a === 'manual') {
        $ip = trim((string)($_POST['ip'] ?? ''));
        $sid = (int)($_POST['server_id'] ?? 0);
        $ttl = (int)($_POST['ttl'] ?? 86400);
        if (!array_key_exists($ttl, fwb_ttl_options())) {
            $ttl = 86400;
        }
        $res = fwb_request($sid, $ip, null, 'auto', $ttl, 'manual: ' . ($_SESSION['u']['username'] ?? 'user'));
        if ($res === '') {
            $_SESSION['flash'] = t('Adressen är redan blockerad eller väntar på godkännande.', 'The address is already blocked or waiting for approval.');
        } elseif ($res === 'active') {
            $_SESSION['flash'] = t('Adressen blockerades.', 'The address was blocked.');
        } else {
            $row = db()->query('SELECT status,error,reason FROM fw_blocks ORDER BY id DESC LIMIT 1')->fetch();
            $_SESSION['flash'] = fwb_status_label($row['status'] ?? $res) . ': ' . ($row['error'] ?: $row['reason']);
        }
    }
    if ($a === 'settings') {
        $list = [];
        foreach (preg_split('/[\s,;]+/', (string)($_POST['whitelist'] ?? '')) as $x) {
            $x = trim($x);
            if ($x !== '' && preg_match('~^\d{1,3}(\.\d{1,3}){3}(/\d{1,2})?$~', $x)) {
                $list[] = $x;
            }
        }
        set_setting('fwb_whitelist', implode("\n", array_unique($list)));
        set_setting('fwb_max_hour', (string)max(1, min(500, (int)($_POST['max_hour'] ?? 10))));
        $_SESSION['flash'] = t('Inställningarna sparades.', 'Settings saved.');
    }
    header('Location: fwblocks.php' . (in_array($_POST['v'] ?? '', ['local', 'history'], true) ? '?v=' . $_POST['v'] : ''));
    exit;
}

top(t('Blockeringar', 'Blocks'));
flash();
?>
<?php if (($_GET['v'] ?? '') === 'history'): ?>
<h2><?= t('Historik', 'History') ?></h2>
<?php hist_tabs('blocks'); ?>
<?php else: ?>
<h2><?= t('Larm', 'Alert') ?></h2>
<?php alert_tabs('blocks'); ?>
<?php endif; ?>
<?php if (!$ok): ?>
    <p class="card badt"><?= t('Tabellen fw_blocks saknas – kör den senaste SQL-filen (Uppdatera-fliken) först.', 'The table fw_blocks is missing – run the latest SQL file (Update tab) first.') ?></p>
<?php
bottom();
exit;
endif;

$devs = fwb_devices();
$view = in_array($_GET['v'] ?? '', ['local', 'history'], true) ? $_GET['v'] : 'ext';
$where = [
    'ext' => "b.status IN ('pending','active','failed')",
    'local' => "b.status='skipped'",
    'history' => "b.status IN ('removed','rejected')",
][$view];
$cnt = [];
foreach (db()->query("SELECT CASE WHEN status IN ('pending','active','failed') THEN 'ext' WHEN status='skipped' THEN 'local' ELSE 'history' END g,COUNT(*) n FROM fw_blocks GROUP BY g") as $x) {
    $cnt[$x['g']] = (int)$x['n'];
}
$order = $view === 'history' ? 'COALESCE(b.removed,b.created) DESC, b.id DESC' : "(b.status='pending') DESC, b.id DESC";
$rows = db()->query("SELECT b.*,s.name dev,r.name rname FROM fw_blocks b LEFT JOIN servers s ON s.id=b.server_id LEFT JOIN alert_rules r ON r.id=b.rule_id WHERE $where ORDER BY $order LIMIT 500")->fetchAll();
?>
<?php if ($view !== 'history'): ?>
<div class="rngn">
    <?php foreach (['ext' => t('Externa adresser', 'External addresses'), 'local' => t('Lokala adresser (hoppade över)', 'Local addresses (skipped)')] as $k => $n): ?>
        <a class="btn sm<?= $view === $k ? ' on' : '' ?>" href="fwblocks.php<?= $k === 'ext' ? '' : '?v=' . $k ?>"><?= h($n) ?> (<?= (int)($cnt[$k] ?? 0) ?>)</a>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($view === 'local'): ?>
    <p class="mut"><small><?= t('Privata adresser, skyddslistan och adresser som överskred gränsen per timme. De blockeras aldrig. Posterna sparas 30 dagar.', 'Private addresses, the whitelist and addresses over the hourly limit. They are never blocked. Entries are kept for 30 days.') ?></small></p>
<?php elseif ($view === 'history'): ?>
    <p class="mut"><small><?= t('Blockeringar vars tid gått ut eller som tagits bort, samt avvisade förslag. Historiken sparas.', 'Blocks that have expired or been removed, and rejected proposals. The history is kept.') ?></small></p>
<?php endif; ?>

<table class="card">
    <tr>
        <th><?= t('Adress', 'Address') ?></th>
        <th><?= t('Status', 'Status') ?></th>
        <th><?= t('Brandvägg', 'Firewall') ?></th>
        <th><?= t('Orsak', 'Reason') ?></th>
        <th><?= t('Skapad', 'Created') ?></th>
        <th><?= $view === 'history' ? t('Borttagen', 'Removed') : t('Går ut', 'Expires') ?></th>
        <th></th>
    </tr>
    <?php
    foreach ($rows as $b):
    $cls = ['active' => 'badt', 'pending' => 'warnt', 'failed' => 'badt', 'removed' => 'mut', 'skipped' => 'mut', 'rejected' => 'mut'][$b['status']] ?? '';
    $note = $b['error'] ?: '';
    ?>
        <tr>
            <td><b><?= h($b['ip']) ?></b></td>
            <td class="<?= $cls ?>"><?= h(fwb_status_label($b['status'])) ?><?= $note !== '' ? '<br><small class="mut">' . h($note) . '</small>' : '' ?></td>
            <td><?= h($b['dev'] ?? '–') ?></td>
            <td><?= h($b['reason'] ?? '') ?><?= $b['rname'] ? '<br><small class="mut">' . h($b['rname']) . '</small>' : '' ?></td>
            <td><?= h($b['created']) ?></td>
            <td><?= $view === 'history' ? h($b['removed'] ?: '–') : ($b['status'] === 'active' ? ($b['expires'] ? h($b['expires']) : t('Permanent', 'Permanent')) : '–') ?></td>
            <td class="inline">
                <?php if ($adm): ?>
                    <?php if ($b['status'] === 'pending'): ?>
                        <?= fwb_btn('approve', $b['id'], t('Blockera', 'Block'), 'danger') ?>
                        <?= fwb_btn('reject', $b['id'], t('Avvisa', 'Reject'), '') ?>
                    <?php elseif ($b['status'] === 'active'): ?>
                        <?= fwb_btn('remove', $b['id'], t('Ta bort blockering', 'Remove block'), 'warn') ?>
                    <?php elseif ($b['status'] === 'failed'): ?>
                        <?= fwb_btn('approve', $b['id'], t('Försök igen', 'Try again'), '') ?>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
        <tr><td colspan="7" class="mut"><?= t('Inga poster.', 'No entries.') ?></td></tr>
    <?php endif; ?>
</table>

<?php if ($adm): ?>
    <h3><?= t('Blockera en adress nu', 'Block an address now') ?></h3>
    <form method="post" class="card inline">
        <?= csrf_field() ?>
        <input type="hidden" name="a" value="manual">
        <input name="ip" size="18" placeholder="203.0.113.7" required>
        <select name="server_id">
            <?php foreach ($devs as $sid => $nm): ?>
                <option value="<?= $sid ?>"><?= h($nm) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="ttl">
            <?php foreach (fwb_ttl_options() as $sec => $nm): ?>
                <option value="<?= $sec ?>"><?= h($nm) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn danger" <?= $devs ? '' : 'disabled' ?>><?= t('Blockera', 'Block') ?></button>
        <?php if (!$devs): ?>
            <span class="mut"><?= t('Ingen OPNsense-, pfSense-, FortiGate- eller UniFi-enhet har något aktivt API ännu.', 'No OPNsense, pfSense, FortiGate or UniFi device has an active API yet.') ?></span>
        <?php endif; ?>
    </form>

    <h3><?= t('Skydd och spärr', 'Protection and limit') ?></h3>
    <form method="post" class="card">
        <?= csrf_field() ?>
        <input type="hidden" name="a" value="settings">
        <label class="f"><?= t('Skyddslista: adresser och nät som aldrig får blockeras (en per rad, till exempel 203.0.113.0/24)', 'Whitelist: addresses and networks that must never be blocked (one per line, for example 203.0.113.0/24)') ?>
            <textarea name="whitelist" rows="4" style="width:100%;max-width:420px"><?= h(implode("\n", fwb_whitelist())) ?></textarea>
        </label>
        <label class="f"><?= t('Högst så många nya blockeringar per timme', 'Maximum new blocks per hour') ?>
            <input name="max_hour" type="number" min="1" max="500" value="<?= (int)setting('fwb_max_hour', '10') ?>" style="width:110px">
        </label>
        <p class="mut"><small><?= t('Privata och reserverade adresser, VM Monitors egen adress och alla övervakade enheter skyddas alltid. Lägg in din egen publika adress här så att du inte kan blockera dig själv.', 'Private and reserved addresses, the VM Monitor address itself and all monitored devices are always protected. Add your own public address here so that you cannot lock yourself out.') ?></small></p>
        <button class="btn"><?= t('Spara', 'Save') ?></button>
    </form>
<?php endif; ?>
<?php
bottom();

// Small button that posts an action for one record.
function fwb_btn($action, $id, $label, $cls)
{
    return '<form method="post" class="inl">' . csrf_field()
    . '<input type="hidden" name="a" value="' . h($action) . '"><input type="hidden" name="id" value="' . (int)$id . '">'
    . '<button class="btn sm ' . h($cls) . '">' . h($label) . '</button></form> ';
}
