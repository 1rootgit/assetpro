<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

$id       = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$today    = date('Y-m-d');
$errors   = [];
$existing = null;

if ($id) {
    $st = db()->prepare('SELECT m.*,e.service_id FROM maintenance m JOIN equipment e ON e.id=m.equipment_id WHERE m.id=?');
    $st->execute([$id]);
    $existing = $st->fetch();
    if (!$existing) abort(404, 'Intervention introuvable.');
    if (!can_access_service($existing['service_id'] === null ? null : (int)$existing['service_id'])) abort(403, 'Accès refusé.');
}

$equipmentId = (int)($_GET['equipment_id'] ?? $_POST['equipment_id'] ?? ($existing['equipment_id'] ?? 0));

// Equipment the user may choose from
[$scope, $params] = scope_sql('e');
$st = db()->prepare("SELECT e.id,e.name,e.asset_code,(v.id IS NOT NULL) is_vehicle
    FROM equipment e LEFT JOIN vehicles v ON v.equipment_id=e.id
    WHERE e.status <> 'Archivé' $scope ORDER BY e.name");
$st->execute($params);
$equipment = $st->fetchAll();
$allowed   = array_map('intval', array_column($equipment, 'id'));
// A pre-selected equipment must belong to the user's service (and not be archived).
if ($equipmentId && !in_array($equipmentId, $allowed, true)) abort(403, 'Cet équipement est indisponible (archivé ou rattaché à un autre service).');

$type = (string)($_GET['type'] ?? '');
$v = $existing ?: [
    'intervention_date' => $today,
    'intervention_type' => in_array($type, MAINT_TYPES, true) ? $type : 'Corrective',
    'description' => '', 'provider' => '', 'cost' => '', 'status' => 'Terminée', 'equipment_id' => $equipmentId,
];
$mileage = '';

if (is_post()) {
    $equipmentId = (int)($_POST['equipment_id'] ?? 0);
    if (!in_array($equipmentId, $allowed, true)) abort(403, 'Équipement non autorisé.');

    $v = [
        'equipment_id' => $equipmentId, 'intervention_date' => post_str('intervention_date'), 'intervention_type' => post_str('intervention_type'),
        'description' => post_str('description'), 'provider' => post_str('provider'), 'cost' => post_str('cost'), 'status' => post_str('status'),
    ];
    $mileage = post_str('mileage');

    if (!valid_date($v['intervention_date'])) $errors[] = 'Date de l’intervention invalide.';
    elseif ($v['intervention_date'] > $today && $v['status'] === 'Terminée') $errors[] = 'Une intervention terminée ne peut pas avoir une date dans le futur.';
    if (!in_array($v['intervention_type'], MAINT_TYPES, true)) $errors[] = 'Type d’intervention invalide.';
    if (!in_array($v['status'], MAINT_STATUSES, true)) $errors[] = 'Statut invalide.';
    if ($v['description'] === '') $errors[] = 'La description est obligatoire.';
    elseif (mb_strlen($v['description']) > 2000) $errors[] = 'Description trop longue (2000 caractères maximum).';
    if (mb_strlen($v['provider']) > 120) $errors[] = 'Prestataire : 120 caractères maximum.';
    $cost = 0.0;
    if ($v['cost'] !== '') {
        if (!is_numeric($v['cost']) || (float)$v['cost'] < 0 || (float)$v['cost'] > 1e12) $errors[] = 'Coût invalide.';
        else $cost = (float)$v['cost'];
    }
    $km = parse_uint($mileage, 'Le kilométrage', $errors);

    if (!$errors) {
        $pdo = db();
        try {
            $pdo->beginTransaction();
            if ($id) {
                $pdo->prepare('UPDATE maintenance SET equipment_id=?,intervention_date=?,intervention_type=?,description=?,provider=?,cost=?,status=? WHERE id=?')
                    ->execute([$equipmentId, $v['intervention_date'], $v['intervention_type'], $v['description'], nn($v['provider']), $cost, $v['status'], $id]);
                $msg = 'Intervention mise à jour.';
            } else {
                $pdo->prepare('INSERT INTO maintenance(equipment_id,intervention_date,intervention_type,description,provider,cost,status,created_by) VALUES(?,?,?,?,?,?,?,?)')
                    ->execute([$equipmentId, $v['intervention_date'], $v['intervention_type'], $v['description'], nn($v['provider']), $cost, $v['status'], current_user()['id']]);
                $msg = 'Intervention enregistrée.';
            }
            if ($v['intervention_type'] === 'Vidange' && $v['status'] === 'Terminée') {
                apply_oil_change($equipmentId, $v['intervention_date'], $km);
                $msg .= ' Les compteurs de vidange du véhicule ont été remis à jour.';
            } elseif ($km !== null) {
                $pdo->prepare('UPDATE vehicles SET current_km=? WHERE equipment_id=? AND (current_km IS NULL OR current_km<?)')->execute([$km, $equipmentId, $km]);
            }
            $pdo->commit();
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = 'Erreur d’enregistrement. Réessayez.';
        }
        if (!$errors) {
            recompute_equipment_status($equipmentId);
            if ($existing && (int)$existing['equipment_id'] !== $equipmentId) recompute_equipment_status((int)$existing['equipment_id']);
            sync_notifications(true);
            flash($msg);
            redirect('equipment_view.php?id=' . $equipmentId);
        }
    }
}

page_start($id ? 'Modifier une intervention' : 'Nouvelle intervention', 'maintenance');
page_header('Suivi technique', $id ? 'Modifier une intervention' : 'Enregistrer une intervention', '',
    '<a class="btn" href="' . ($equipmentId ? 'equipment_view.php?id=' . $equipmentId : 'maintenance.php') . '">← Retour</a>');

if (!$equipment) {
    echo '<section class="panel"><div class="empty">Aucun équipement accessible. Demandez à un administrateur de vous affecter à un service.</div></section>';
    page_end();
    exit;
}

if ($errors) {
    echo '<div class="notice error"><b>Veuillez corriger :</b><ul>';
    foreach ($errors as $er) echo '<li>' . e($er) . '</li>';
    echo '</ul></div>';
}

echo '<form method="post" class="panel">' . csrf_field();
if ($id) echo '<input type="hidden" name="id" value="' . $id . '">';
echo '<div class="form-grid"><label>Équipement <i class="req">*</i><select name="equipment_id" id="equipment" required>';
foreach ($equipment as $eq) {
    echo '<option value="' . (int)$eq['id'] . '" data-vehicle="' . (int)$eq['is_vehicle'] . '"' . ((int)$eq['id'] === (int)$v['equipment_id'] ? ' selected' : '') . '>'
       . e($eq['asset_code'] . ' · ' . $eq['name'] . ($eq['is_vehicle'] ? ' (véhicule)' : '')) . '</option>';
}
echo '</select></label>'
   . form_field('Date', 'intervention_date', $v['intervention_date'], ['type' => 'date', 'required' => true, 'attrs' => 'min="1990-01-01" max="2100-12-31"'])
   . '<label>Type<select name="intervention_type">' . options_list(MAINT_TYPES, $v['intervention_type']) . '</select></label>'
   . '<label>Statut<select name="status">' . options_list(MAINT_STATUSES, $v['status']) . '</select></label>'
   . form_field('Prestataire / intervenant', 'provider', $v['provider'] ?? '', ['attrs' => 'maxlength="120"'])
   . form_field('Coût (DA)', 'cost', $v['cost'], ['type' => 'number', 'attrs' => 'min="0" step="0.01"'])
   . '<label id="km-field">Kilométrage du véhicule (km)<input type="number" min="0" step="1" inputmode="numeric" name="mileage" value="' . e($mileage) . '" placeholder="Relevé au compteur"></label>'
   . '<label class="wide">Description de l’intervention <i class="req">*</i><textarea name="description" rows="4" maxlength="2000" required>' . e($v['description']) . '</textarea></label>'
   . '</div><p class="hint">Une vidange « Terminée » remet automatiquement à jour la prochaine échéance (date et km) du véhicule.</p>'
   . '<div class="form-actions"><button class="btn primary">' . ($id ? 'Enregistrer les modifications' : 'Enregistrer l’intervention') . '</button></div></form>';

page_end([], <<<'JS'
(function(){
  var sel=document.getElementById('equipment'),km=document.getElementById('km-field');
  function sync(){var o=sel.options[sel.selectedIndex];km.hidden=!(o&&o.dataset.vehicle==='1');}
  sel.addEventListener('change',sync);sync();
})();
JS);
