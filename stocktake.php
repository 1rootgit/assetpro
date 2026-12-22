<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

$user = current_user();
$pdo  = db();

/* ---------- Actions ---------- */
if (is_post()) {
    $action = post_str('action');
    $cid    = (int)($_POST['campaign_id'] ?? 0);

    if ($action === 'start') {
        $title     = post_str('title') ?: 'Inventaire du ' . date('d/m/Y');
        $serviceId = is_admin() ? (post_str('service_id') !== '' ? (int)post_str('service_id') : null) : (int)($user['service_id'] ?? 0);
        if (!is_admin() && !$serviceId) { flash('Votre compte n’est associé à aucun service.', 'error'); redirect('stocktake.php'); }

        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO stocktakes(title,service_id,started_by) VALUES(?,?,?)')->execute([mb_substr($title, 0, 150), $serviceId ?: null, $user['id']]);
        $cid = (int)$pdo->lastInsertId();
        // Freeze the expected list in one statement.
        $sql = "INSERT INTO stocktake_items(stocktake_id,equipment_id) SELECT ?, id FROM equipment WHERE status<>'Archivé'" . ($serviceId ? ' AND service_id=?' : '');
        $pdo->prepare($sql)->execute($serviceId ? [$cid, $serviceId] : [$cid]);
        $pdo->commit();
        flash('Inventaire démarré. Scannez les QR codes un par un.');
        redirect('stocktake.php?id=' . $cid);
    }

    $campaign = get_stocktake($cid) ?? abort(403, 'Accès refusé.');

    switch ($action) {
        case 'finish':
            $pdo->prepare('UPDATE stocktakes SET completed_at=NOW() WHERE id=? AND completed_at IS NULL')->execute([$cid]);
            flash('Inventaire clôturé.');
            break;

        case 'unscan':
            if ($campaign['completed_at']) abort(403, 'Inventaire clos.');
            $pdo->prepare('UPDATE stocktake_items SET scanned_at=NULL,scanned_by=NULL WHERE stocktake_id=? AND equipment_id=?')->execute([$cid, (int)($_POST['equipment_id'] ?? 0)]);
            flash('Scan annulé.');
            break;

        case 'add_item':
            if ($campaign['completed_at']) abort(403, 'Inventaire clos.');
            $eid = (int)($_POST['equipment_id'] ?? 0);
            $st  = $pdo->prepare("SELECT service_id FROM equipment WHERE id=? AND status<>'Archivé'");
            $st->execute([$eid]);
            $svc = $st->fetchColumn();
            if ($svc === false || !can_access_service($svc === null ? null : (int)$svc)) { flash('Équipement non autorisé.', 'error'); break; }
            $n = $pdo->prepare('INSERT IGNORE INTO stocktake_items(stocktake_id,equipment_id) VALUES(?,?)');
            $n->execute([$cid, $eid]);
            flash($n->rowCount() ? 'Équipement ajouté à la liste attendue.' : 'Cet équipement est déjà dans la liste.', $n->rowCount() ? 'success' : 'error');
            break;

        case 'mark_missing':
            if (!$campaign['completed_at']) abort(403, 'Clôturez d’abord l’inventaire.');
            // A manager can only flag equipment of their own service (even if an item was moved after the campaign started).
            [$svcSql, $svcParams] = is_admin() ? ['', []] : [' AND service_id = ?', [(int)($user['service_id'] ?? 0)]];
            $st = $pdo->prepare("UPDATE equipment SET status='Manquant', updated_by=?
                WHERE status IN ('En service','En maintenance') $svcSql
                  AND id IN (SELECT equipment_id FROM stocktake_items WHERE stocktake_id=? AND scanned_at IS NULL)");
            $st->execute(array_merge([$user['id']], $svcParams, [$cid]));
            flash($st->rowCount() . ' équipement(s) marqué(s) comme manquant(s).');
            break;

        case 'cancel':
            $pdo->prepare('DELETE FROM stocktakes WHERE id=?')->execute([$cid]);
            flash('Inventaire supprimé.');
            redirect('stocktake.php');
    }
    redirect('stocktake.php?id=' . $cid);
}

/* ---------- View ---------- */
$id       = (int)($_GET['id'] ?? 0);
$campaign = $id ? get_stocktake($id) : null;
if ($id && !$campaign) abort(404, 'Inventaire introuvable.');

page_start('Inventaire physique', 'stocktake');
page_header('Contrôle du parc', 'Inventaire physique', 'Scannez les QR codes des équipements attendus et repérez ceux qui n’ont pas été retrouvés.',
    $campaign ? '<a class="btn" href="stocktake.php">Toutes les campagnes</a>' : '');

/* ---------- List + start form ---------- */
if (!$campaign) {
    echo '<section class="panel"><h2>Démarrer un inventaire</h2><p class="sub">La liste des équipements attendus est figée au démarrage.</p>'
       . '<form method="post" class="form-grid">' . csrf_field() . '<input type="hidden" name="action" value="start">'
       . form_field('Nom de la campagne', 'title', '', ['attrs' => 'maxlength="150" placeholder="Ex. Inventaire annuel ' . date('Y') . '"']);
    if (is_admin()) {
        echo '<label>Service à inventorier<select name="service_id">' . options(array_column(get_services(), 'name', 'id'), '', 'Tous les services') . '</select></label>';
    }
    echo '<div class="form-actions"><button class="btn primary">Démarrer l’inventaire</button></div></form></section>';

    [$scope, $params] = stocktake_scope();
    $st = $pdo->prepare("SELECT st.*,s.name service_name,COUNT(si.id) total,COALESCE(SUM(si.scanned_at IS NOT NULL),0) scanned
        FROM stocktakes st LEFT JOIN services s ON s.id=st.service_id LEFT JOIN stocktake_items si ON si.stocktake_id=st.id
        WHERE 1=1 $scope GROUP BY st.id ORDER BY st.started_at DESC LIMIT 20");
    $st->execute($params);
    $list = $st->fetchAll();

    echo '<section class="panel flush"><div class="panel-head pad"><h2>Campagnes précédentes</h2></div><div class="table-wrap"><table><thead><tr>'
       . '<th>Campagne</th><th>Service</th><th>Date</th><th>Progression</th><th>État</th><th></th></tr></thead><tbody>';
    if (!$list) echo '<tr><td colspan="6" class="empty">Aucun inventaire enregistré.</td></tr>';
    foreach ($list as $r) {
        echo '<tr><td><b>' . e($r['title']) . '</b></td><td>' . e($r['service_name'] ?: 'Tous les services') . '</td><td>' . e(fr_datetime($r['started_at']))
           . '</td><td>' . (int)$r['scanned'] . ' / ' . (int)$r['total'] . '</td><td>'
           . ($r['completed_at'] ? '<span class="badge b-muted">Clôturé</span>' : '<span class="badge b-warn">En cours</span>')
           . '</td><td class="right"><a class="link" href="stocktake.php?id=' . (int)$r['id'] . '">Consulter →</a></td></tr>';
    }
    echo '</tbody></table></div></section>';
    page_end();
    exit;
}

/* ---------- One campaign ---------- */
[$scanned, $total] = stocktake_counts($id);
$open    = !$campaign['completed_at'];
$percent = $total ? (int)round($scanned * 100 / $total) : 0;

echo '<section class="panel"><div class="panel-head"><div><p class="eyebrow">' . ($open ? 'Inventaire en cours' : 'Inventaire clôturé') . '</p>'
   . '<h2>' . e($campaign['title']) . '</h2><p class="sub">Service : ' . e($campaign['service_name'] ?: 'Tous les services') . ' · Démarré le ' . e(fr_datetime($campaign['started_at']))
   . (!$open ? ' · Clôturé le ' . e(fr_datetime($campaign['completed_at'])) : '') . '</p></div></div>'
   . '<div class="stats">'
   . '<div class="stat"><span>Attendus</span><strong id="stat-total">' . $total . '</strong></div>'
   . '<div class="stat tone-ok"><span>Retrouvés</span><strong id="stat-scanned">' . $scanned . '</strong></div>'
   . '<div class="stat"><span>Non scannés</span><strong id="stat-missing">' . ($total - $scanned) . '</strong></div>'
   . '<div class="stat"><span>Progression</span><strong id="stat-progress">' . $percent . '%</strong></div></div>'
   . '<div class="progress"><span id="progress-bar" style="width:' . $percent . '%"></span></div>';

if ($open) {
    echo '<div class="scan-layout" id="scan-app" data-campaign="' . $id . '" data-csrf="' . e(csrf_token()) . '">'
       . '<div><h3>Scanner les QR codes</h3>'
       . '<div id="scan-feedback" class="scan-feedback ready" aria-live="polite"><span id="scan-icon">📷</span><div><strong id="scan-title">Prêt à scanner</strong><small id="scan-sub">Visez le QR code : le scan est automatique.</small></div></div>'
       . '<div id="reader-wrap"><div id="reader"></div></div>'
       . '<div class="scan-tools"><button type="button" class="btn sm" id="btn-torch" hidden>🔦 Lampe</button>'
       . '<button type="button" class="btn sm" id="btn-switch" hidden>🔄 Caméra</button>'
       . '<button type="button" class="btn sm" id="btn-sound">🔊 Son</button>'
       . '<label class="check"><input type="checkbox" id="opt-pause"><span>Pause après chaque scan</span></label></div>'
       . '<button type="button" id="resume-scan" class="btn primary block" hidden>Suivant — scanner un autre équipement</button>'
       . '<div id="add-prompt" class="add-prompt" hidden><span id="add-text"></span><button type="button" class="btn dark sm" id="add-confirm">Ajouter à la liste et valider</button></div>'
       . '<div class="manual"><label>Code ou contenu du QR (si la caméra ne marche pas)'
       . '<input id="manual-code" placeholder="AP-00001" autocapitalize="characters" autocomplete="off" enterkeyhint="done"></label>'
       . '<button class="btn dark" type="button" id="manual-submit">Valider</button></div></div>'
       . '<div><h3>Derniers scans</h3><ul id="recent-scans" class="recent" data-empty="1"><li class="muted">Les scans apparaîtront ici.</li></ul></div></div>';

    echo '<div class="form-actions between">'
       . confirm_form('stocktake.php', ['action' => 'finish', 'campaign_id' => $id], '<button class="btn primary">Terminer et afficher les résultats</button>', 'Clôturer cet inventaire ?')
       . confirm_form('stocktake.php', ['action' => 'cancel', 'campaign_id' => $id], '<button class="btn danger">Annuler l’inventaire</button>', 'Annuler et supprimer cet inventaire ? Action irréversible.')
       . '</div>';

    $availScope = '';
    $availParams = [$id];
    if (!is_admin()) { $availScope = ' AND e.service_id = ?'; $availParams[] = (int)($user['service_id'] ?? 0); }
    $st = $pdo->prepare("SELECT e.id,e.asset_code,e.name FROM equipment e
        WHERE e.status <> 'Archivé' AND e.id NOT IN (SELECT equipment_id FROM stocktake_items WHERE stocktake_id=?) $availScope ORDER BY e.name LIMIT 500");
    $st->execute($availParams);
    if ($available = $st->fetchAll()) {
        echo '<details class="details-box"><summary>Ajouter un équipement oublié à la liste attendue</summary>'
           . '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="add_item"><input type="hidden" name="campaign_id" value="' . $id . '">'
           . '<select name="equipment_id" required><option value="">— Choisir un équipement —</option>';
        foreach ($available as $a) echo '<option value="' . (int)$a['id'] . '">' . e($a['asset_code'] . ' · ' . $a['name']) . '</option>';
        echo '</select><button class="btn dark">Ajouter</button></form></details>';
    }
} else {
    echo '<div class="form-actions between">'
       . confirm_form('stocktake.php', ['action' => 'mark_missing', 'campaign_id' => $id], '<button class="btn danger">Marquer les non-scannés comme manquants</button>',
                      'Marquer tous les équipements non scannés comme MANQUANTS dans le registre ?')
       . confirm_form('stocktake.php', ['action' => 'cancel', 'campaign_id' => $id], '<button class="btn">Supprimer l’inventaire</button>', 'Supprimer définitivement cet inventaire ?')
       . '</div>';
}
echo '</section>';

/* ---------- Results ---------- */
$filter = ($_GET['show'] ?? 'all') === 'missing' ? 'missing' : 'all';
$sql = 'SELECT e.id equipment_id,e.asset_code,e.name,e.location,si.scanned_at,u.full_name scanner
        FROM stocktake_items si JOIN equipment e ON e.id=si.equipment_id LEFT JOIN users u ON u.id=si.scanned_by
        WHERE si.stocktake_id=?' . ($filter === 'missing' ? ' AND si.scanned_at IS NULL' : '') . ' ORDER BY si.scanned_at IS NOT NULL, e.name';
$st = $pdo->prepare($sql);
$st->execute([$id]);
$rows = $st->fetchAll();

echo '<section class="panel flush"><div class="panel-head pad"><h2>' . ($open ? 'Liste de l’inventaire' : 'Résultats') . '</h2>'
   . '<div class="actions"><a class="btn sm' . ($filter === 'all' ? ' dark' : '') . '" href="stocktake.php?id=' . $id . '">Tous</a>'
   . '<a class="btn sm' . ($filter === 'missing' ? ' dark' : '') . '" href="stocktake.php?id=' . $id . '&show=missing">Non scannés</a></div></div>'
   . '<div class="table-wrap"><table><thead><tr><th>Code</th><th>Équipement</th><th>Emplacement</th><th>Résultat</th><th>Date du scan</th><th>Scanné par</th><th></th></tr></thead><tbody>';
if (!$rows) echo '<tr><td colspan="7" class="empty">Aucun équipement dans cette liste.</td></tr>';
foreach ($rows as $r) {
    echo '<tr><td><code>' . e($r['asset_code']) . '</code></td><td>' . e($r['name']) . '</td><td>' . e($r['location'] ?: '—') . '</td><td>'
       . ($r['scanned_at'] ? '<span class="badge b-ok">Retrouvé</span>' : '<span class="badge b-muted">Non scanné</span>')
       . '</td><td>' . e(fr_datetime($r['scanned_at'])) . '</td><td>' . e($r['scanner'] ?: '—') . '</td><td class="row-actions">';
    if ($r['scanned_at'] && $open) {
        echo confirm_form('stocktake.php', ['action' => 'unscan', 'campaign_id' => $id, 'equipment_id' => (int)$r['equipment_id']],
                          '<button class="link danger">Annuler le scan</button>', 'Annuler ce scan ?');
    }
    echo '</td></tr>';
}
echo '</tbody></table></div></section>';

page_end($open ? ['https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js', 'assets/stocktake.js'] : []);
