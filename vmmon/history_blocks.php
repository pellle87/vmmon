<?php
// History -> Blocks: blocks that have expired or been removed, and rejected proposals (kept). Included by history.php (v=blocks).
if (!function_exists('top') || !isset($_SESSION['u'])) {
    http_response_code(403);
    exit;
}
$ok = true;
try {
    db()->query('SELECT 1 FROM fw_blocks LIMIT 1');
} catch (Throwable $e) {
    $ok = false;
}
$fs = in_array($_GET['s'] ?? '', ['active', 'expired', 'removed', 'rejected'], true) ? $_GET['s'] : '';
$lim = in_array((int)($_GET['n'] ?? 0), [200, 500, 1000, 2000], true) ? (int)$_GET['n'] : 500;
top(t('Historik', 'History'));
flash();
?>
<h2><?= t('Historik', 'History') ?></h2>
<?php hist_tabs('blocks'); ?>
<?php
if (!$ok) {
    echo '<p class="card badt">' . t('Tabellen fw_blocks saknas.', 'The table fw_blocks is missing.') . '</p>';
    bottom();
    exit;
}
$where = [
    '' => "b.status IN ('pending','active','failed','removed','rejected')",
    'active' => "b.status IN ('pending','active','failed')",
    'expired' => "b.status='removed' AND b.error='expired'",
    'removed' => "b.status='removed' AND (b.error IS NULL OR b.error<>'expired')",
    'rejected' => "b.status='rejected'",
][$fs];
$cnt = ['' => 0, 'active' => 0, 'expired' => 0, 'removed' => 0, 'rejected' => 0];
foreach (db()->query("SELECT CASE WHEN status IN ('pending','active','failed') THEN 'active' WHEN status='rejected' THEN 'rejected' WHEN error='expired' THEN 'expired' ELSE 'removed' END g,COUNT(*) n FROM fw_blocks WHERE status<>'skipped' GROUP BY g") as $x) {
    $cnt[$x['g']] = (int)$x['n'];
    $cnt[''] += (int)$x['n'];
}
$rows = db()->query("SELECT b.*,s.name dev,r.name rname FROM fw_blocks b LEFT JOIN servers s ON s.id=b.server_id LEFT JOIN alert_rules r ON r.id=b.rule_id WHERE $where ORDER BY GREATEST(b.created, COALESCE(b.removed,b.created)) DESC, b.id DESC LIMIT $lim")->fetchAll();
$names = ['' => t('Alla', 'All'), 'active' => t('Aktiva', 'Active'), 'expired' => t('Utgångna', 'Expired'), 'removed' => t('Borttagna', 'Removed'), 'rejected' => t('Avvisade', 'Rejected')];
?>
<p class="mut"><small><?= t('Aktiva, utgångna och borttagna blockeringar samt avvisade förslag. Historiken sparas. Fler kolumner kan läggas till med Kolumner-knappen.', 'Active, expired and removed blocks, and rejected proposals. The history is kept. More columns can be added with the Columns button.') ?></small></p>
<div class="stabs">
    <?php foreach ($names as $k => $n): ?>
        <a class="btn sm<?= $fs === $k ? ' on' : '' ?>" href="history.php?v=blocks<?= $k !== '' ? '&amp;s=' . $k : '' ?>"><?= h($n) ?> (<?= (int)$cnt[$k] ?>)</a>
    <?php endforeach; ?>
</div>
<table class="card"<?= tc_attr('fwhist') ?>>
    <tr>
        <th data-k="ip"><?= t('Adress', 'Address') ?></th>
        <th data-k="st"><?= t('Status', 'Status') ?></th>
        <th data-k="fw"><?= t('Brandvägg', 'Firewall') ?></th>
        <th data-k="rs"><?= t('Orsak', 'Reason') ?></th>
        <th data-k="cr"><?= t('Skapad', 'Created') ?></th>
        <th data-k="ex"><?= t('Går ut', 'Expires') ?></th>
        <th data-k="rm"><?= t('Borttagen', 'Removed') ?></th>
        <?= tc_th('ap', t('Blockerad', 'Blocked at')) ?>
        <?= tc_th('du', t('Blockerad i', 'Blocked for')) ?>
        <?= tc_th('rl', t('Larmregel', 'Alert rule')) ?>
        <?= tc_th('dt', t('Detalj', 'Detail')) ?>
        <th></th>
    </tr>
    <?php
    foreach ($rows as $b):
        $exp = $b['status'] === 'removed' && $b['error'] === 'expired';
        $lab = $exp ? t('Utgången', 'Expired') : fwb_status_label($b['status']);
        $dur = ($b['applied'] && $b['removed']) ? max(0, strtotime($b['removed']) - strtotime($b['applied'])) : null;
        $ds = $dur === null ? null : ($dur < 3600 ? floor($dur / 60) . ' min' : ($dur < 86400 ? floor($dur / 3600) . ' h ' . floor($dur % 3600 / 60) . ' min' : floor($dur / 86400) . ' d ' . floor($dur % 86400 / 3600) . ' h'));
        ?>
        <tr>
            <td><b><?= h($b['ip']) ?></b></td>
            <td class="<?= $b['status'] === 'active' ? 'badt' : ($b['status'] === 'pending' ? 'warnt' : ($exp ? 'okt' : 'mut')) ?>"><?= h($lab) ?></td>
            <td><?= h($b['dev'] ?? '–') ?></td>
            <td><?= h($b['reason'] ?? '') ?></td>
            <td><?= h($b['created']) ?></td>
            <?= tc_td($b['expires'] ?: (in_array($b['status'], ['active', 'pending'], true) ? t('Permanent', 'Permanent') : null)) ?>
            <td><?= h($b['removed'] ?: '–') ?></td>
            <?= tc_td($b['applied']) ?>
            <?= tc_td($ds, (int)$dur) ?>
            <?= tc_td($b['rname']) ?>
            <?= tc_td($b['error'] && $b['error'] !== 'expired' ? $b['error'] : null) ?>
            <td></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
        <tr><td colspan="12" class="mut"><?= t('Inga poster.', 'No entries.') ?></td></tr>
    <?php endif; ?>
</table>
<?php bottom();
