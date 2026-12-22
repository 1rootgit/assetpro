<?php
/* CSV exports: equipment, maintenance, vehicles. format=excel → ';' separator (Excel FR), format=csv → ','. */
require __DIR__ . '/inc/bootstrap.php';
require_login();

$type  = (string)($_GET['type'] ?? 'equipment');
$delim = (($_GET['format'] ?? '') === 'excel') ? ';' : ',';
[$scope, $params] = scope_sql('e');

switch ($type) {
    case 'equipment':
        $headers = ['Code', 'Nom', 'Catégorie', 'Marque', 'Modèle', 'N° de série', 'Service', 'Emplacement', 'État', 'Date d’acquisition', 'Prix d’acquisition (DA)', 'Prochaine maintenance'];
        $sql = "SELECT e.asset_code,e.name,c.name,e.brand,e.model,e.serial_number,s.name,e.location,e.status,e.acquisition_date,e.acquisition_price,e.next_maintenance_date
                FROM equipment e LEFT JOIN categories c ON c.id=e.category_id LEFT JOIN services s ON s.id=e.service_id
                WHERE e.status <> 'Archivé' $scope ORDER BY e.asset_code";
        break;
    case 'maintenance':
        $headers = ['Date', 'Code', 'Équipement', 'Service', 'Type', 'Description', 'Prestataire', 'Coût (DA)', 'Statut'];
        $sql = "SELECT m.intervention_date,e.asset_code,e.name,s.name,m.intervention_type,m.description,m.provider,m.cost,m.status
                FROM maintenance m JOIN equipment e ON e.id=m.equipment_id LEFT JOIN services s ON s.id=e.service_id
                WHERE e.status <> 'Archivé' $scope ORDER BY m.intervention_date DESC, m.id DESC";
        break;
    case 'vehicles':
        $headers = ['Code', 'Véhicule', 'Immatriculation', 'Service', 'Assureur', 'N° de police', 'Expiration assurance', 'Km actuel',
                    'Dernière vidange (date)', 'Dernière vidange (km)', 'Prochaine vidange (date)', 'Prochaine vidange (km)'];
        $sql = "SELECT e.asset_code,e.name,v.plate,s.name,v.insurance_company,v.insurance_policy,v.insurance_expiry,v.current_km,
                       v.last_oil_date,v.last_oil_km,v.next_oil_date,v.next_oil_km
                FROM vehicles v JOIN equipment e ON e.id=v.equipment_id LEFT JOIN services s ON s.id=e.service_id
                WHERE e.status <> 'Archivé' $scope ORDER BY v.plate";
        break;
    default:
        abort(400, 'Type d’export inconnu.');
}

/** Neutralise spreadsheet formulas (CSV injection). */
$clean = function ($v): string {
    $v = (string)($v ?? '');
    return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v)) ? "'" . $v : $v;
};

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="assetpro_' . $type . '_' . date('Ymd') . '.csv"');
echo "\xEF\xBB\xBF"; // UTF-8 BOM so Excel reads accents correctly

$out = fopen('php://output', 'w');
fputcsv($out, $headers, $delim, '"', '\\');
$st = db()->prepare($sql);
$st->execute($params);
while ($row = $st->fetch(PDO::FETCH_NUM)) {
    fputcsv($out, array_map($clean, $row), $delim, '"', '\\');
}
fclose($out);
