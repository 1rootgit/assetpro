<?php
/* AJAX endpoint: register one scanned QR code in an open inventory campaign. */
require __DIR__ . '/inc/bootstrap.php';
require_login();
header('Content-Type: application/json; charset=utf-8');

function scan_reply(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!is_post()) scan_reply(['ok' => false, 'message' => 'Méthode invalide.'], 405);

$campaignId = (int)($_POST['campaign_id'] ?? 0);
$raw        = post_str('scan_value');
$campaign   = get_stocktake($campaignId);
if (!$campaign || $campaign['completed_at']) scan_reply(['ok' => false, 'message' => 'Inventaire introuvable ou déjà clôturé.'], 400);
if ($raw === '') scan_reply(['ok' => false, 'message' => 'QR code vide.']);

// The QR holds a URL (…equipment_view.php?id=12); a bare id or an asset code is accepted too.
$equipmentId = 0;
if (preg_match('/[?&]id=(\d+)/', $raw, $m)) $equipmentId = (int)$m[1];
elseif (preg_match('/^\d+$/', $raw))        $equipmentId = (int)$raw;

$st = $equipmentId
    ? db()->prepare("SELECT id,asset_code,name,service_id FROM equipment WHERE id=? AND status<>'Archivé'")
    : db()->prepare("SELECT id,asset_code,name,service_id FROM equipment WHERE asset_code=? AND status<>'Archivé'");
$st->execute([$equipmentId ?: strtoupper($raw)]);
$eq = $st->fetch();
if (!$eq) scan_reply(['ok' => false, 'message' => 'Équipement non reconnu.']);
if (!can_access_service($eq['service_id'] === null ? null : (int)$eq['service_id'])) {
    scan_reply(['ok' => false, 'message' => 'Cet équipement appartient à un autre service.']);
}

$base = ['equipment' => $eq['name'], 'code' => $eq['asset_code']];

$st = db()->prepare('SELECT scanned_at FROM stocktake_items WHERE stocktake_id=? AND equipment_id=?');
$st->execute([$campaignId, $eq['id']]);
$item = $st->fetch();

if (!$item) {
    if (($_POST['add_if_missing'] ?? '') !== '1') {
        scan_reply($base + ['ok' => false, 'can_add' => true, 'message' => $eq['name'] . ' (' . $eq['asset_code'] . ') ne figure pas dans la liste prévue.']);
    }
    db()->prepare('INSERT IGNORE INTO stocktake_items(stocktake_id,equipment_id) VALUES(?,?)')->execute([$campaignId, $eq['id']]);
} elseif ($item['scanned_at']) {
    [$scanned, $total] = stocktake_counts($campaignId);
    scan_reply($base + ['ok' => true, 'duplicate' => true, 'scanned' => $scanned, 'total' => $total, 'message' => 'Déjà scanné.']);
}

db()->prepare('UPDATE stocktake_items SET scanned_at=NOW(), scanned_by=? WHERE stocktake_id=? AND equipment_id=?')
    ->execute([current_user()['id'], $campaignId, $eq['id']]);
[$scanned, $total] = stocktake_counts($campaignId);
scan_reply($base + ['ok' => true, 'scanned' => $scanned, 'total' => $total, 'message' => 'Confirmé.']);
