<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

[$scope, $params] = scope_sql('e');
$isManager = !is_admin();
$svcName   = (string)(current_user()['service_name'] ?? '');
$pdo = db();

/* ---------- KPIs + status breakdown (one query) ---------- */
$st = $pdo->prepare("SELECT e.status, COUNT(*) c FROM equipment e WHERE e.status <> 'Archivé' $scope GROUP BY e.status");
$st->execute($params);
$statusCounts = array_fill_keys(EQUIPMENT_STATUSES, 0);
foreach ($st->fetchAll() as $r) $statusCounts[$r['status']] = (int)$r['c'];
$total = array_sum($statusCounts);

/* ---------- Maintenance: total cost, 6-month trend, by type ---------- */
$st = $pdo->prepare("SELECT DATE_FORMAT(m.intervention_date,'%Y-%m') ym, SUM(m.cost) total
    FROM maintenance m JOIN equipment e ON e.id=m.equipment_id
    WHERE e.status <> 'Archivé' $scope GROUP BY ym");
$st->execute($params);
$byMonth = [];
$totalCost = 0.0;
foreach ($st->fetchAll() as $r) { $byMonth[$r['ym']] = (float)$r['total']; $totalCost += (float)$r['total']; }

$monthShort = ['01'=>'Jan','02'=>'Fév','03'=>'Mar','04'=>'Avr','05'=>'Mai','06'=>'Juin','07'=>'Juil','08'=>'Août','09'=>'Sep','10'=>'Oct','11'=>'Nov','12'=>'Déc'];
$trendLabels = $trendData = [];
for ($i = 5; $i >= 0; $i--) {
    $ts = strtotime("first day of -$i month");
    $trendLabels[] = $monthShort[date('m', $ts)] . ' ' . date('y', $ts);
    $trendData[]   = $byMonth[date('Y-m', $ts)] ?? 0;
}

$st = $pdo->prepare("SELECT m.intervention_type t, COUNT(*) c FROM maintenance m JOIN equipment e ON e.id=m.equipment_id
    WHERE e.status <> 'Archivé' $scope GROUP BY m.intervention_type");
$st->execute($params);
$typeCounts = array_fill_keys(MAINT_TYPES, 0);
foreach ($st->fetchAll() as $r) $typeCounts[$r['t']] = (int)$r['c'];

/* ---------- By service (admin) / by category (service manager: one service = one bar, so group by category) ---------- */
if ($isManager) {
    $serviceChartTitle = 'Équipements par catégorie';
    $st = $pdo->prepare("SELECT COALESCE(cat.name,'Sans catégorie') label, COUNT(e.id) c FROM equipment e
        LEFT JOIN categories cat ON cat.id=e.category_id WHERE e.status <> 'Archivé' $scope GROUP BY cat.id, cat.name ORDER BY c DESC, label");
} else {
    $serviceChartTitle = 'Équipements par service';
    $st = $pdo->prepare("SELECT COALESCE(s.name,'Non affecté') label, COUNT(e.id) c FROM equipment e
        LEFT JOIN services s ON s.id=e.service_id WHERE e.status <> 'Archivé' $scope GROUP BY s.id, s.name ORDER BY c DESC, label");
}
$st->execute($params);
$serviceRows = $st->fetchAll();

/* ---------- Recent equipment ---------- */
$st = $pdo->prepare("SELECT e.id,e.asset_code,e.name,e.status,e.location,s.name service_name
    FROM equipment e LEFT JOIN services s ON s.id=e.service_id
    WHERE e.status <> 'Archivé' $scope ORDER BY e.updated_at DESC LIMIT 8");
$st->execute($params);
$recent = $st->fetchAll();

function stat_card(string $label, $value, string $sub, string $tone = '', string $href = ''): string
{
    $tag = $href ? 'a href="' . e($href) . '"' : 'div';
    $end = $href ? 'a' : 'div';
    return "<$tag class=\"stat" . ($tone ? " tone-$tone" : '') . '"><span>' . e($label) . '</span><strong>' . $value . '</strong><small>' . e($sub) . "</small></$end>";
}

page_start('Tableau de bord', 'dashboard');
 echo '<link rel="stylesheet" href="assets/dashboard-theme.css?v=2">';

$first = explode(' ', trim((string)(current_user()['full_name'] ?? '')))[0];
page_header($isManager ? 'Service ' . ($svcName !== '' ? $svcName : '—') : 'Vue d’ensemble', 'Tableau de bord',
    ($first !== '' ? 'Bonjour ' . $first . ' — ' : '')
      . ($isManager ? 'voici l’état du parc de votre service.' : 'voici l’état du parc de tous les services.'),
    '<a class="btn primary" href="equipment_form.php">+ Ajouter un équipement</a>');

echo '<section class="stats">'
   . stat_card('Équipements du parc', $total, 'Hors éléments archivés')
   . stat_card('En maintenance', $statusCounts['En maintenance'], 'Interventions en cours')
   . stat_card('Équipements manquants', $statusCounts['Manquant'], 'À vérifier à l’inventaire')
   . stat_card('Coût cumulé des interventions', money($totalCost), 'Historique enregistré')
   . '</section>';

echo '<section class="charts">'
   . '<div class="panel chart"><h3>Équipements par état</h3><div class="chart-box"><canvas id="chartStatus"></canvas></div></div>'
   . '<div class="panel chart"><h3>' . e($serviceChartTitle) . '</h3><div class="chart-box"><canvas id="chartService"></canvas></div></div>'
   . '<div class="panel chart"><h3>Coût de maintenance · 6 mois</h3><div class="chart-box"><canvas id="chartTrend"></canvas></div></div>'
   . '<div class="panel chart"><h3>Interventions par type</h3><div class="chart-box"><canvas id="chartType"></canvas></div></div>'
   . '</section>';

echo '<section class="panel"><div class="panel-head"><div><h2>Derniers équipements modifiés</h2></div><a class="link" href="equipment.php">Voir tout →</a></div>';
if (!$recent) {
    echo '<div class="empty">Aucun équipement enregistré. Commencez par ajouter le premier.</div>';
} else {
    echo '<div class="table-wrap"><table data-rowlink><thead><tr><th>Code</th><th>Équipement</th><th>Service</th><th>Emplacement</th><th>État</th><th></th></tr></thead><tbody>';
    foreach ($recent as $r) {
        echo '<tr><td><code>' . e($r['asset_code'] ?: '—') . '</code></td><td><b>' . e($r['name']) . '</b></td><td>' . e($r['service_name'] ?: '—')
           . '</td><td>' . e($r['location'] ?: '—') . '</td><td>' . status_badge($r['status'])
           . '</td><td class="right"><a class="link" href="equipment_view.php?id=' . (int)$r['id'] . '">Ouvrir →</a></td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</section>';

echo '<script type="application/json" id="chart-data">' . json_encode([
    'status'  => ['labels' => array_keys($statusCounts), 'data' => array_values($statusCounts)],
    'service' => ['labels' => array_column($serviceRows, 'label'), 'data' => array_map('intval', array_column($serviceRows, 'c'))],
    'trend'   => ['labels' => $trendLabels, 'data' => $trendData],
    'type'    => ['labels' => array_keys($typeCounts), 'data' => array_values($typeCounts)],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';

page_end(['https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js', 'assets/dashboard.js']);
