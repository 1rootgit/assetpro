<?php
require __DIR__ . '/inc/bootstrap.php';
require_admin();

if (!is_post()) redirect('equipment.php');

$id = (int)($_POST['id'] ?? 0);
db()->prepare("UPDATE equipment SET status='Archivé', updated_by=? WHERE id=?")->execute([current_user()['id'], $id]);
sync_notifications(true);
flash('Équipement archivé. Il reste conservé dans la base.');
redirect('equipment.php');
