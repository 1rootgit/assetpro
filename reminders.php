<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

[$scope, $params] = scope_sql('e');

if (is_post()) {
    $action = post_str('action');
    if ($action === 'mark_read') {
        db()->prepare("UPDATE notifications n JOIN equipment e ON e.id=n.equipment_id SET n.read_at=NOW() WHERE n.id=? AND n.read_at IS NULL $scope")
            ->execute(array_merge([(int)($_POST['id'] ?? 0)], $params));
    } elseif ($action === 'mark_all') {
        db()->prepare("UPDATE notifications n JOIN equipment e ON e.id=n.equipment_id SET n.read_at=NOW() WHERE n.read_at IS NULL $scope")->execute($params);
        flash('Toutes les notifications sont marquées comme lues.');
    }
    redirect('reminders.php');
}

sync_notifications(true);
$alerts = get_alerts();

$st = db()->prepare("SELECT n.*,e.name equipment_name,e.asset_code,v.plate
    FROM notifications n JOIN equipment e ON e.id=n.equipment_id LEFT JOIN vehicles v ON v.equipment_id=e.id
    WHERE e.status <> 'Archivé' $scope
    ORDER BY (n.read_at IS NOT NULL), n.created_at DESC, n.id DESC LIMIT 50");
$st->execute($params);
$notes = $st->fetchAll();

page_start('Rappels', 'reminders');
page_header('Échéances', 'Rappels et notifications', 'Assurance, vidange et maintenance préventive : ce qui est en retard ou à traiter bientôt.',
    '<a class="btn" href="export.php?type=vehicles&format=excel">Véhicules (Excel)</a>');

echo '<section class="panel"><div class="panel-head"><div><h2>À traiter (' . count($alerts) . ')</h2>'
   . '<p class="sub">Alerte à ' . ALERT_SOON_DAYS . ' jours, urgent à ' . ALERT_URGENT_DAYS . ' jours, puis en retard.</p></div></div>';
if ($alerts) render_alerts($alerts);
else echo '<div class="empty">Rien à signaler pour le moment.</div>';
echo '</section>';

echo '<section class="panel"><div class="panel-head"><div><h2>Historique des notifications</h2>'
   . '<p class="sub">Générées automatiquement ; les rappels résolus sont archivés comme lus.</p></div>'
   . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="mark_all"><button class="btn sm">Tout marquer comme lu</button></form></div>';
if (!$notes) {
    echo '<div class="empty">Aucune notification.</div>';
} else {
    echo '<ul class="notif-list">';
    foreach ($notes as $n) {
        echo '<li class="notif lvl-' . e($n['level']) . ($n['read_at'] ? ' is-read' : '') . '"><div>'
           . '<span class="badge b-' . e($n['level']) . '">' . e(level_label($n['level'])) . '</span> <b>' . e(alert_kind_label($n['kind'])) . '</b> · '
           . '<a class="link" href="equipment_view.php?id=' . (int)$n['equipment_id'] . '">' . e(($n['plate'] ?: $n['asset_code']) . ' · ' . $n['equipment_name']) . '</a>'
           . '<div class="muted">' . e($n['message']) . '</div>'
           . '<small class="muted">' . e(fr_datetime($n['created_at'])) . ($n['read_at'] ? ' · lu' : ' · non lu') . '</small></div>';
        if (!$n['read_at']) {
            echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="mark_read"><input type="hidden" name="id" value="' . (int)$n['id'] . '">'
               . '<button class="link">Marquer comme lu</button></form>';
        }
        echo '</li>';
    }
    echo '</ul>';
}
echo '</section>';

page_end();
