<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

if (!is_post()) redirect('maintenance.php');

$id = (int)($_POST['id'] ?? 0);
$st = db()->prepare('SELECT m.equipment_id, e.service_id FROM maintenance m JOIN equipment e ON e.id=m.equipment_id WHERE m.id=?');
$st->execute([$id]);
$row = $st->fetch();
if (!$row) abort(404, 'Intervention introuvable.');
if (!can_access_service($row['service_id'] === null ? null : (int)$row['service_id'])) abort(403, 'Accès refusé.');

db()->prepare('DELETE FROM maintenance WHERE id=?')->execute([$id]);
recompute_equipment_status((int)$row['equipment_id']);
flash('Intervention supprimée.');

// Only allow redirecting back to an internal equipment page.
$back = (string)($_POST['back'] ?? '');
redirect(preg_match('/^equipment_view\.php\?id=\d+$/', $back) ? $back : 'maintenance.php');
