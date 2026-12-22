<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

$q          = trim((string)($_GET['q'] ?? ''));
$status     = (string)($_GET['status'] ?? '');
$categoryId = (int)($_GET['category'] ?? 0);
$serviceId  = is_admin() ? (int)($_GET['service'] ?? 0) : 0;

[$scope, $params] = scope_sql('e');
$where = "e.status <> 'Archivé' $scope";

if ($q !== '') {
    $where .= ' AND (e.name LIKE ? OR e.asset_code LIKE ? OR e.serial_number LIKE ? OR e.brand LIKE ? OR e.model LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if (in_array($status, EQUIPMENT_STATUSES, true)) { $where .= ' AND e.status=?';      $params[] = $status; }
if ($categoryId)                                 { $where .= ' AND e.category_id=?'; $params[] = $categoryId; }
if ($serviceId)                                  { $where .= ' AND e.service_id=?';  $params[] = $serviceId; }

$st = db()->prepare("SELECT COUNT(*) FROM equipment e WHERE $where");
$st->execute($params);
$total = (int)$st->fetchColumn();
[$page, , $offset] = paginate($total);

$st = db()->prepare("SELECT e.id,e.asset_code,e.name,e.brand,e.model,e.location,e.status,s.name service_name,c.name category_name
    FROM equipment e
    LEFT JOIN services s ON s.id=e.service_id
    LEFT JOIN categories c ON c.id=e.category_id
    WHERE $where ORDER BY e.updated_at DESC LIMIT " . PER_PAGE . " OFFSET $offset");
$st->execute($params);
$items = $st->fetchAll();

page_start('Équipements', 'equipment');
page_header('Registre du parc', 'Équipements', $total . ' équipement(s) · recherchez, consultez et mettez à jour les fiches.',
    '<details class="export-menu"><summary class="btn">Exporter</summary><div><a href="export.php?type=equipment&format=excel">Excel</a><a href="export.php?type=equipment&format=csv">CSV</a></div></details>'
  . '<a class="btn" href="equipment_labels.php">Étiquettes QR</a>'
  . '<a class="btn primary" href="equipment_form.php">+ Nouvel équipement</a>');

echo '<form class="filters" method="get" data-live>'
   . '<input type="search" name="q" value="' . e($q) . '" autocomplete="off" aria-label="Rechercher un équipement" placeholder="Nom, code, marque, modèle ou n° de série…  ( / )">'
   . '<select name="status">' . options_list(EQUIPMENT_STATUSES, $status, 'Tous les états') . '</select>'
   . '<select name="category">' . options(array_column(get_categories(), 'name', 'id'), $categoryId, 'Toutes catégories') . '</select>';
if (is_admin()) {
    echo '<select name="service">' . options(array_column(get_services(), 'name', 'id'), $serviceId, 'Tous services') . '</select>';
}
echo '<button class="btn dark">Filtrer</button><a class="btn" href="equipment.php">Réinitialiser</a></form>';

echo '<div id="live-results"><section class="panel flush"><div class="table-wrap"><table data-rowlink><thead><tr>'
   . '<th>Code</th><th>Équipement</th><th>Catégorie</th><th>Service</th><th>Emplacement</th><th>État</th><th></th></tr></thead><tbody>';
if (!$items) echo '<tr><td colspan="7" class="empty">Aucun résultat.</td></tr>';
foreach ($items as $it) {
    $sub = trim(($it['brand'] ?? '') . ' ' . ($it['model'] ?? ''));
    echo '<tr><td><code>' . e($it['asset_code'] ?: '—') . '</code></td>'
       . '<td><b>' . e($it['name']) . '</b>' . ($sub !== '' ? '<small class="subline">' . e($sub) . '</small>' : '') . '</td>'
       . '<td>' . e($it['category_name'] ?: '—') . '</td><td>' . e($it['service_name'] ?: '—') . '</td>'
       . '<td>' . e($it['location'] ?: '—') . '</td><td>' . status_badge($it['status']) . '</td>'
       . '<td class="right"><a class="link" href="equipment_view.php?id=' . (int)$it['id'] . '">Consulter →</a></td></tr>';
}
echo '</tbody></table></div>';
render_pagination($total, $page);
echo '</section></div>';

page_end();
