<?php
// History > Audit: who added, changed, disabled or deleted what, and when (written by audit_lib.php and by the handlers themselves)
if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'audit_page.php') {
    header('Location: history.php?v=audit');
    exit;
}
require_once 'config.php';
require_once 'lib.php';
need_login(true);
track_user();

// Lines of the audit trail: source audit, or configuration lines written by a logged-in user
$base = "(src='audit' OR (src IN ('config','settings') AND usr IS NOT NULL))";
$w = [$base];
$p = [];
$usr = trim((string)($_GET['u'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '';
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '';
$n = in_array((int)($_GET['n'] ?? 0), [100, 250, 500, 1000], true) ? (int)$_GET['n'] : 250;
$pg = max(0, (int)($_GET['p'] ?? 0));
$kind = in_array($_GET['k'] ?? '', ['created', 'deleted', 'changed'], true) ? $_GET['k'] : '';
if ($usr !== '') {
    $w[] = 'usr=?';
    $p[] = $usr;
}
if ($q !== '') {
    $w[] = 'msg LIKE ?';
    $p[] = '%' . $q . '%';
}
if ($from !== '') {
    $w[] = 'ts>=?';
    $p[] = $from . ' 00:00:00';
}
if ($to !== '') {
    $w[] = 'ts<=?';
    $p[] = $to . ' 23:59:59';
}
if ($kind === 'created') {
    $w[] = "(msg LIKE '%CREATED %' OR msg LIKE 'add%' OR msg LIKE 'create%' OR msg LIKE 'new%')";
} elseif ($kind === 'deleted') {
    $w[] = "(msg LIKE '%DELETED %' OR msg LIKE 'del%' OR msg LIKE 'remove%' OR msg LIKE '%deleted%')";
} elseif ($kind === 'changed') {
    $w[] = "(msg LIKE '%→%' OR msg LIKE '%changed:%' OR msg LIKE '%enabled%' OR msg LIKE 'toggle%')";
}
$rows = [];
$users = [];
$tbl = true;
try {
    $st = db()->prepare('SELECT ts,usr,msg FROM app_log WHERE ' . implode(' AND ', $w) . ' ORDER BY id DESC LIMIT ' . ($n + 1) . ' OFFSET ' . ($pg * $n));
    $st->execute($p);
    $rows = $st->fetchAll();
    $users = db()->query("SELECT DISTINCT usr FROM app_log WHERE $base AND usr IS NOT NULL ORDER BY usr")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $tbl = false;
}
$more = count($rows) > $n;
$rows = array_slice($rows, 0, $n);
$qs = fn($x = []) => 'history.php?' . http_build_query(array_filter(array_merge(['v' => 'audit', 'u' => $usr, 'q' => $q, 'from' => $from, 'to' => $to, 'k' => $kind, 'n' => $n], $x), fn($z) => $z !== '' && $z !== null));

top(t('Audit', 'Audit'));
flash();
?>
<h2><?= t('Historik', 'History') ?></h2>
<?php hist_tabs('audit'); ?>
<?php if (!$tbl) echo '<p class="card badt">' . t('Tabellen app_log saknas.', 'The app_log table is missing.') . '</p>'; ?>
<p class="mut"><?= t('Vem som lade till, ändrade, inaktiverade eller tog bort något, och när. Raderna rensas enligt loggretentionen under Konfiguration.', 'Who added, changed, disabled or deleted what, and when. Rows are removed according to the log retention under Configuration.') ?></p>
<form method="get" class="card inline"><input type="hidden" name="v" value="audit">
<label class="f"><?= t('Användare', 'User') ?><select name="u"><option value=""><?= t('Alla', 'All') ?></option><?php foreach ($users as $x) echo '<option' . ($x === $usr ? ' selected' : '') . '>' . h($x) . '</option>'; ?></select></label>
<label class="f"><?= t('Typ', 'Type') ?><select name="k"><option value=""><?= t('Alla', 'All') ?></option><?php foreach (['created' => t('Tillagt', 'Created'), 'deleted' => t('Borttaget', 'Deleted'), 'changed' => t('Ändrat / inaktiverat', 'Changed / disabled')] as $k => $nm) echo '<option value="' . $k . '"' . ($k === $kind ? ' selected' : '') . '>' . h($nm) . '</option>'; ?></select></label>
<label class="f"><?= t('Sök', 'Search') ?><input name="q" value="<?= h($q) ?>" placeholder="<?= h(t('enhet, regel, fält…', 'device, rule, field…')) ?>"></label>
<label class="f"><?= t('Från', 'From') ?><input type="date" name="from" value="<?= h($from) ?>"></label>
<label class="f"><?= t('Till', 'To') ?><input type="date" name="to" value="<?= h($to) ?>"></label>
<label class="f"><?= t('Antal rader', 'Rows') ?><select name="n"><?php foreach ([100, 250, 500, 1000] as $x) echo '<option' . ($x === $n ? ' selected' : '') . '>' . $x . '</option>'; ?></select></label>
<button class="btn"><?= t('Visa', 'Show') ?></button></form>
<div class="sc5" style="max-height:none"><table class="card"><tr><th><?= t('Tid', 'Time') ?></th><th><?= t('Användare', 'User') ?></th><th><?= t('Åtgärd', 'Action') ?></th></tr>
<?php foreach ($rows as $r) : ?><tr><td style="white-space:nowrap"><?= h($r['ts']) ?></td><td><b><?= h($r['usr']) ?></b></td><td class="det"><?= h($r['msg']) ?></td></tr>
<?php endforeach;
if (!$rows) echo '<tr><td colspan="3" class="mut">' . t('Inga händelser för valda filter.', 'No events for the selected filters.') . '</td></tr>';
?></table></div>
<p class="inline"><?php
if ($pg > 0) echo '<a class="btn sm" href="' . h($qs(['p' => $pg - 1])) . '">← ' . t('Nyare', 'Newer') . '</a>';
if ($more) echo '<a class="btn sm" href="' . h($qs(['p' => $pg + 1])) . '">' . t('Äldre', 'Older') . ' →</a>';
?></p>
<?php bottom();
