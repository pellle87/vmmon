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
$obj = trim((string)($_GET['o'] ?? ''));
$nm = trim((string)($_GET['t'] ?? ''));
$ipf = trim((string)($_GET['ip'] ?? ''));
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '';
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '';
$n = in_array((int)($_GET['n'] ?? 0), [100, 250, 500, 1000], true) ? (int)$_GET['n'] : 250;
$pg = max(0, (int)($_GET['p'] ?? 0));
$kind = in_array($_GET['k'] ?? '', ['created', 'deleted', 'changed', 'other'], true) ? $_GET['k'] : '';

// the columns act/obj/target/ip/page exist after sql/4.18.sql; without them the page still works from the message text
$ext = true;
try {
    db()->query('SELECT act,obj,target,ip,page FROM app_log LIMIT 1');
} catch (Throwable $e) {
    $ext = false;
}
if ($usr !== '') {
    $w[] = 'usr=?';
    $p[] = $usr;
}
if ($q !== '') {
    $w[] = 'msg LIKE ?';
    $p[] = '%' . $q . '%';
}
if ($ext && $obj !== '') {
    $w[] = 'obj=?';
    $p[] = $obj;
}
if ($ext && $nm !== '') {
    $w[] = '(target LIKE ? OR msg LIKE ?)';
    $p[] = '%' . $nm . '%';
    $p[] = '%"' . $nm . '%';
}
if ($ext && $ipf !== '') {
    $w[] = 'ip LIKE ?';
    $p[] = $ipf . '%';
}
if ($from !== '') {
    $w[] = 'ts>=?';
    $p[] = $from . ' 00:00:00';
}
if ($to !== '') {
    $w[] = 'ts<=?';
    $p[] = $to . ' 23:59:59';
}
// lines from before 4.18 have no act column: they are sorted by their text
$old = [
    'created' => "(msg LIKE '%CREATED %' OR msg LIKE 'add%' OR msg LIKE 'create%' OR msg LIKE 'new%')",
    'deleted' => "(msg LIKE '%DELETED %' OR msg LIKE 'del%' OR msg LIKE 'remove%' OR msg LIKE '%deleted%')",
    'changed' => "(msg LIKE '%→%' OR msg LIKE '%changed:%' OR msg LIKE '%enabled%' OR msg LIKE 'toggle%')",
    'other' => '0=1',
];
if ($kind !== '') {
    if ($ext) {
        $w[] = '(act=? OR (act IS NULL AND ' . $old[$kind] . '))';
        $p[] = $kind;
    } else {
        $w[] = $old[$kind];
    }
}
$rows = [];
$users = [];
$objs = [];
$tbl = true;
$sel = $ext ? 'ts,usr,msg,act,obj,target,ip' : 'ts,usr,msg';
try {
    $st = db()->prepare('SELECT ' . $sel . ' FROM app_log WHERE ' . implode(' AND ', $w) . ' ORDER BY id DESC LIMIT ' . ($n + 1) . ' OFFSET ' . ($pg * $n));
    $st->execute($p);
    $rows = $st->fetchAll();
    $users = db()->query("SELECT DISTINCT usr FROM app_log WHERE $base AND usr IS NOT NULL ORDER BY usr")->fetchAll(PDO::FETCH_COLUMN);
    if ($ext) {
        $objs = db()->query("SELECT DISTINCT obj FROM app_log WHERE $base AND obj IS NOT NULL AND obj<>'' ORDER BY obj")->fetchAll(PDO::FETCH_COLUMN);
    }
} catch (Throwable $e) {
    $tbl = false;
}
$more = count($rows) > $n;
$rows = array_slice($rows, 0, $n);
$qs = fn($x = []) => 'history.php?' . http_build_query(array_filter(array_merge(['v' => 'audit', 'u' => $usr, 'q' => $q, 'o' => $obj, 't' => $nm, 'ip' => $ipf, 'from' => $from, 'to' => $to, 'k' => $kind, 'n' => $n], $x), fn($z) => $z !== '' && $z !== null));
$kinds = ['created' => t('Tillagt', 'Created'), 'deleted' => t('Borttaget', 'Deleted'), 'changed' => t('Ändrat', 'Changed'), 'other' => t('Övrigt', 'Other')];
$kcol = ['created' => 'okt', 'deleted' => 'badt', 'changed' => '', 'other' => 'mut'];

top(t('Audit', 'Audit'));
flash();
?>
<h2><?= t('Historik', 'History') ?></h2>
<?php hist_tabs('audit'); ?>
<?php if (!$tbl) echo '<p class="card badt">' . t('Tabellen app_log saknas.', 'The app_log table is missing.') . '</p>'; ?>
<p class="mut"><?= t('Vem som lade till, ändrade, inaktiverade eller tog bort något, och när. Raderna rensas enligt loggretentionen under Konfiguration.', 'Who added, changed, disabled or deleted what, and when. Rows are removed according to the log retention under Configuration.') ?></p>
<form method="get" class="card inline"><input type="hidden" name="v" value="audit">
<label class="f"><?= t('Användare', 'User') ?><select name="u"><option value=""><?= t('Alla', 'All') ?></option><?php foreach ($users as $x) echo '<option' . ($x === $usr ? ' selected' : '') . '>' . h($x) . '</option>'; ?></select></label>
<label class="f"><?= t('Åtgärd', 'Action') ?><select name="k"><option value=""><?= t('Alla', 'All') ?></option><?php foreach ($kinds as $k => $lb) echo '<option value="' . $k . '"' . ($k === $kind ? ' selected' : '') . '>' . h($lb) . '</option>'; ?></select></label>
<?php if ($ext) : ?>
<label class="f"><?= t('Objekt', 'Object') ?><select name="o"><option value=""><?= t('Alla', 'All') ?></option><?php foreach ($objs as $x) echo '<option' . ($x === $obj ? ' selected' : '') . '>' . h($x) . '</option>'; ?></select></label>
<label class="f"><?= t('Namn', 'Name') ?><input name="t" value="<?= h($nm) ?>" placeholder="<?= h(t('enhet, regel, användare…', 'device, rule, user…')) ?>"></label>
<label class="f"><?= t('IP-adress', 'IP address') ?><input name="ip" value="<?= h($ipf) ?>" placeholder="10.0." style="width:9em"></label>
<?php endif; ?>
<label class="f"><?= t('Sök i detaljer', 'Search details') ?><input name="q" value="<?= h($q) ?>" placeholder="<?= h(t('fält, värde…', 'field, value…')) ?>"></label>
<label class="f"><?= t('Från', 'From') ?><input type="date" name="from" value="<?= h($from) ?>"></label>
<label class="f"><?= t('Till', 'To') ?><input type="date" name="to" value="<?= h($to) ?>"></label>
<label class="f"><?= t('Antal rader', 'Rows') ?><select name="n"><?php foreach ([100, 250, 500, 1000] as $x) echo '<option' . ($x === $n ? ' selected' : '') . '>' . $x . '</option>'; ?></select></label>
<button class="btn"><?= t('Visa', 'Show') ?></button>
<?php if ($usr . $q . $obj . $nm . $ipf . $from . $to . $kind !== '') echo '<a class="btn sm" href="history.php?v=audit">' . t('Rensa filter', 'Clear filters') . '</a>'; ?></form>
<div class="sc5" style="max-height:none"><table class="card"><tr><th><?= t('Tid', 'Time') ?></th><th><?= t('Användare', 'User') ?></th><?php if ($ext) : ?><th>IP</th><?php endif; ?><th><?= t('Åtgärd', 'Action') ?></th><?php if ($ext) : ?><th><?= t('Objekt', 'Object') ?></th><th><?= t('Namn', 'Name') ?></th><?php endif; ?><th><?= t('Detaljer', 'Details') ?></th></tr>
<?php foreach ($rows as $r) :
    $k = $ext && !empty($r['act']) ? $r['act'] : audit_classify((string)$r['msg']);
    if (!isset($kinds[$k])) {
        $k = 'other';
    }
    ?><tr><td style="white-space:nowrap"><?= h($r['ts']) ?></td><td><b><?= h($r['usr']) ?></b></td><?php if ($ext) : ?><td style="white-space:nowrap"><?= h((string)($r['ip'] ?? '')) ?></td><?php endif; ?><td style="white-space:nowrap" class="<?= $kcol[$k] ?>"><?= h($kinds[$k]) ?></td><?php if ($ext) : ?><td style="white-space:nowrap"><?= h((string)($r['obj'] ?? '')) ?></td><td><?= h((string)($r['target'] ?? '')) ?></td><?php endif; ?><td class="det"><?= h($r['msg']) ?></td></tr>
<?php endforeach;
if (!$rows) echo '<tr><td colspan="' . ($ext ? 7 : 3) . '" class="mut">' . t('Inga händelser för valda filter.', 'No events for the selected filters.') . '</td></tr>';
?></table></div>
<p class="inline"><?php
if ($pg > 0) echo '<a class="btn sm" href="' . h($qs(['p' => $pg - 1])) . '">← ' . t('Nyare', 'Newer') . '</a>';
if ($more) echo '<a class="btn sm" href="' . h($qs(['p' => $pg + 1])) . '">' . t('Äldre', 'Older') . ' →</a>';
?></p>
<?php bottom();
