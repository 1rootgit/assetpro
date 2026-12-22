<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

$type   = (string)($_GET['type'] ?? '');
$status = (string)($_GET['status'] ?? '');

[$scope, $params] = scope_sql('e');
$where = "e.status <> 'Archivé' $scope";
if (in_array($type, MAINT_TYPES, true))       { $where .= ' AND m.intervention_type=?'; $params[] = $type; }
if (in_array($status, MAINT_STATUSES, true))  { $where .= ' AND m.status=?';            $params[] = $status; }

$st = db()->prepare("SELECT COUNT(*), COALESCE(SUM(m.cost),0) FROM maintenance m JOIN equipment e ON e.id=m.equipment_id WHERE $where");
$st->execute($params);
[$total, $sumCost] = $st->fetch(PDO::FETCH_NUM);
$total = (int)$total;
[$page, , $offset] = paginate($total);

$st = db()->prepare("SELECT m.*,e.name equipment_name,e.asset_code
    FROM maintenance m JOIN equipment e ON e.id=m.equipment_id
    WHERE $where ORDER BY m.intervention_date DESC, m.id DESC LIMIT " . PER_PAGE . " OFFSET $offset");
$st->execute($params);
$items = $st->fetchAll();

page_start('Maintenance', 'maintenance');
page_header('Suivi technique', 'Maintenance', $total . ' intervention(s) · coût total ' . money($sumCost),
    '<details class="export-menu"><summary class="btn">Exporter</summary><div><a href="export.php?type=maintenance&format=excel">Excel</a><a href="export.php?type=maintenance&format=csv">CSV</a></div></details>'
  . '<a class="btn primary" href="maintenance_form.php">+ Enregistrer une intervention</a>');

echo '<form class="filters" method="get" data-live>'
   . '<select name="type">' . options_list(MAINT_TYPES, $type, 'Tous les types') . '</select>'
   . '<select name="status">' . options_list(MAINT_STATUSES, $status, 'Tous les statuts') . '</select>'
   . '<button class="btn dark">Filtrer</button><a class="btn" href="maintenance.php">Réinitialiser</a></form>';

echo '<div id="live-results"><section class="panel flush"><div class="table-wrap"><table><thead><tr>'
   . '<th>Date</th><th>Équipement</th><th>Type</th><th>Description</th><th class="right">Coût</th><th>Statut</th><th></th></tr></thead><tbody>';
if (!$items) echo '<tr><td colspan="7" class="empty">Aucune intervention enregistrée.</td></tr>';
foreach ($items as $m) {
    echo '<tr><td>' . e(fr_date($m['intervention_date'])) . '</td>'
       . '<td><a class="link" href="equipment_view.php?id=' . (int)$m['equipment_id'] . '">' . e($m['asset_code'] . ' · ' . $m['equipment_name']) . '</a></td>'
       . '<td>' . e($m['intervention_type']) . '</td><td>' . e($m['description']) . '</td>'
       . '<td class="right">' . e(money($m['cost'])) . '</td><td>' . status_badge($m['status']) . '</td>'
       . '<td class="row-actions"><a class="link" href="maintenance_form.php?id=' . (int)$m['id'] . '">Modifier</a>'
       . confirm_form('maintenance_delete.php', ['id' => (int)$m['id']], '<button class="link danger" type="submit">Supprimer</button>', 'Supprimer cette intervention ?')
       . '</td></tr>';
}
echo '</tbody></table></div>';
render_pagination($total, $page);
echo '</section></div>';

page_end();
