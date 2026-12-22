<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

$serviceId = is_admin() ? (int)($_GET['service'] ?? 0) : 0;
[$scope, $params] = scope_sql('e');
if ($serviceId) { $scope .= ' AND e.service_id = ?'; $params[] = $serviceId; }

$st = db()->prepare("SELECT e.id,e.asset_code,e.name,s.name service_name
    FROM equipment e LEFT JOIN services s ON s.id=e.service_id
    WHERE e.status <> 'Archivé' $scope ORDER BY s.name, e.name");
$st->execute($params);
$items = $st->fetchAll();

// Make sure every label carries a code.
foreach ($items as &$it) {
    if (trim((string)$it['asset_code']) === '') {
        $it['asset_code'] = asset_code_for((int)$it['id']);
        db()->prepare("UPDATE equipment SET asset_code=? WHERE id=? AND (asset_code IS NULL OR asset_code='')")->execute([$it['asset_code'], $it['id']]);
    }
}
unset($it);

$base = app_base_url();
page_start('Étiquettes QR', 'equipment');

$filter = '';
if (is_admin()) {
    $filter = '<form method="get" class="inline"><select name="service" onchange="this.form.submit()">'
            . options(array_column(get_services(), 'name', 'id'), $serviceId, 'Tous les services') . '</select></form>';
}
page_header('Impression', 'Étiquettes QR', count($items) . ' étiquette(s) — imprimez puis découpez.',
    $filter . '<a class="btn" href="equipment.php">← Registre</a><button class="btn primary" type="button" onclick="window.print()">Imprimer</button>');

if (!$items) {
    echo '<section class="panel"><div class="empty">Aucun équipement à imprimer.</div></section>';
} else {
    echo '<section class="labels">';
    foreach ($items as $it) {
        echo '<div class="label"><div class="qr-box" data-qr="' . e($base . '/equipment_view.php?id=' . (int)$it['id']) . '" data-size="110"></div>'
           . '<div class="label-info"><div class="label-code">' . e($it['asset_code']) . '</div>'
           . '<div class="label-name">' . e($it['name']) . '</div>'
           . '<div class="label-service">' . e($it['service_name'] ?: 'Non affecté') . '</div></div></div>';
    }
    echo '</section>';
}

page_end(['https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js']);
