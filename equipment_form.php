<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

$id     = (int)($_GET['id'] ?? 0);
$today  = date('Y-m-d');
$errors = [];

$cols = ['name','category_id','brand','model','serial_number','acquisition_date','acquisition_price','next_maintenance_date','status','service_id','location','description'];
$item = array_fill_keys($cols, '');
$item['status']     = 'En service';
$item['service_id'] = is_admin() ? '' : (string)(current_user()['service_id'] ?? '');

$veh = ['plate'=>'','insurance_company'=>'','insurance_policy'=>'','insurance_expiry'=>'','current_km'=>'','last_oil_date'=>'','last_oil_km'=>'',
        'oil_interval_km'=>'10000','oil_interval_months'=>'6','next_oil_date'=>'','next_oil_km'=>''];
$isVehicle = false;

/* ---------- Load existing ---------- */
if ($id) {
    $row = load_equipment($id);
    foreach ($cols as $c) $item[$c] = $row[$c] === null ? '' : (string)$row[$c];
    $st = db()->prepare('SELECT * FROM vehicles WHERE equipment_id=?');
    $st->execute([$id]);
    if ($v = $st->fetch()) {
        $isVehicle = true;
        foreach ($veh as $k => $_) $veh[$k] = $v[$k] === null ? '' : (string)$v[$k];
    }
}

$services   = get_services();
$categories = get_categories();

/* ---------- Save ---------- */
if (is_post()) {
    foreach ($cols as $c) $item[$c] = post_str($c);
    $isVehicle = isset($_POST['is_vehicle']);
    if ($isVehicle) foreach ($veh as $k => $_) $veh[$k] = post_str($k);

    $serviceId = is_admin()
        ? ($item['service_id'] !== '' ? (int)$item['service_id'] : null)
        : (current_user()['service_id'] ?? null);
    if (!is_admin() && !$serviceId) abort(403, 'Votre compte n’est associé à aucun service.');
    if (!can_access_service($serviceId)) abort(403, 'Vous ne pouvez gérer que votre service.');
    $item['service_id'] = $serviceId === null ? '' : (string)$serviceId;

    // ---- Equipment validation ----
    $categoryId = $item['category_id'] !== '' ? (int)$item['category_id'] : null;
    if ($item['name'] === '') $errors[] = 'Le nom de l’équipement est obligatoire.';
    if ($categoryId === null) $errors[] = 'La catégorie est obligatoire.';
    elseif (!in_array($categoryId, array_map('intval', array_column($categories, 'id')), true)) $errors[] = 'Catégorie invalide.';
    if (!in_array($item['status'], EQUIPMENT_STATUSES, true)) $errors[] = 'État invalide.';
    if (is_admin() && $serviceId !== null && !in_array($serviceId, array_map('intval', array_column($services, 'id')), true)) $errors[] = 'Service invalide.';

    foreach ([['Nom',$item['name'],150],['Marque',$item['brand'],100],['Modèle',$item['model'],100],['Numéro de série',$item['serial_number'],100],
              ['Emplacement',$item['location'],150],['Description',$item['description'],2000]] as [$label, $val, $max]) {
        if (mb_strlen($val) > $max) $errors[] = "$label : $max caractères maximum.";
    }

    $acq = $item['acquisition_date'];
    $acqOk = false;
    if ($acq !== '') {
        if (!valid_date($acq)) $errors[] = 'Date d’acquisition invalide.';
        elseif ($acq > $today) $errors[] = 'La date d’acquisition ne peut pas être dans le futur.';
        else $acqOk = true;
    }
    $next = $item['next_maintenance_date'];
    if ($next !== '') {
        if (!valid_date($next)) $errors[] = 'Date de prochaine maintenance invalide.';
        elseif ($acqOk && $next < $acq) $errors[] = 'La prochaine maintenance ne peut pas précéder la date d’acquisition.';
    }
    $price = 0.0;
    if ($item['acquisition_price'] !== '') {
        if (!is_numeric($item['acquisition_price']) || (float)$item['acquisition_price'] < 0 || (float)$item['acquisition_price'] > 1e12) $errors[] = 'Prix d’acquisition invalide.';
        else $price = (float)$item['acquisition_price'];
    }
    if ($item['serial_number'] !== '') {
        $st = db()->prepare("SELECT asset_code, service_id FROM equipment WHERE serial_number=? AND id<>? AND status<>'Archivé' LIMIT 1");
        $st->execute([$item['serial_number'], $id]);
        if ($dup = $st->fetch()) {
            // Do not reveal another service's inventory code.
            $visible = can_access_service($dup['service_id'] === null ? null : (int)$dup['service_id']);
            $errors[] = 'Ce numéro de série existe déjà' . ($visible ? ' (' . ($dup['asset_code'] ?: 'autre équipement') . ')' : ' dans un autre service') . '.';
        }
    }

    // ---- Vehicle validation ----
    if ($isVehicle) {
        if (!preg_match('/^[\p{L}\p{N} \-\/.]{3,30}$/u', $veh['plate'])) {
            $errors[] = 'Immatriculation obligatoire (3 à 30 caractères : lettres, chiffres, espaces, tirets).';
        } else {
            $st = db()->prepare('SELECT 1 FROM vehicles WHERE plate=? AND equipment_id<>?');
            $st->execute([$veh['plate'], $id]);
            if ($st->fetchColumn()) $errors[] = 'Cette immatriculation est déjà enregistrée pour un autre véhicule.';
        }
        if ($veh['insurance_expiry'] === '') $errors[] = 'La date d’expiration de l’assurance est obligatoire pour un véhicule.';
        elseif (!valid_date($veh['insurance_expiry'])) $errors[] = 'Date d’expiration de l’assurance invalide.';
        if (mb_strlen($veh['insurance_company']) > 120) $errors[] = 'Assureur : 120 caractères maximum.';
        if (mb_strlen($veh['insurance_policy']) > 80)   $errors[] = 'N° de police : 80 caractères maximum.';

        $curKm  = parse_uint($veh['current_km'], 'Le kilométrage actuel', $errors);
        $lastKm = parse_uint($veh['last_oil_km'], 'Le kilométrage de la dernière vidange', $errors);
        parse_uint($veh['next_oil_km'], 'Le kilométrage de la prochaine vidange', $errors);
        $intKm  = parse_uint($veh['oil_interval_km'], 'L’intervalle de vidange (km)', $errors);
        if ($intKm === null || $intKm < 1) { $errors[] = 'L’intervalle de vidange (km) doit être supérieur à 0.'; $intKm = 10000; }
        $months = ctype_digit($veh['oil_interval_months']) ? (int)$veh['oil_interval_months'] : 0;
        if ($months < 1 || $months > 60) $errors[] = 'L’intervalle de vidange (mois) doit être compris entre 1 et 60.';

        $lastOk = false;
        if ($veh['last_oil_date'] !== '') {
            if (!valid_date($veh['last_oil_date'])) $errors[] = 'Date de dernière vidange invalide.';
            elseif ($veh['last_oil_date'] > $today) $errors[] = 'La dernière vidange ne peut pas être dans le futur.';
            else $lastOk = true;
        }
        if ($veh['next_oil_date'] !== '') {
            if (!valid_date($veh['next_oil_date'])) $errors[] = 'Date de prochaine vidange invalide.';
            elseif ($lastOk && $veh['next_oil_date'] < $veh['last_oil_date']) $errors[] = 'La prochaine vidange ne peut pas précéder la dernière.';
        }
        if ($curKm !== null && $lastKm !== null && $curKm < $lastKm) $errors[] = 'Le kilométrage actuel ne peut pas être inférieur à celui de la dernière vidange.';

        if (!$errors) { // fill the blanks automatically
            if ($veh['next_oil_date'] === '' && $lastOk)     $veh['next_oil_date'] = add_months($veh['last_oil_date'], $months);
            if ($veh['next_oil_km'] === '' && $lastKm !== null) $veh['next_oil_km'] = (string)($lastKm + $intKm);
        }
    }

    // ---- Persist ----
    if (!$errors) {
        $pdo  = db();
        $uid  = current_user()['id'];
        $data = [$item['name'], $categoryId, nn($item['brand']), nn($item['model']), nn($item['serial_number']), nn($acq), $price,
                 nn($next), $item['status'], $serviceId, nn($item['location']), nn($item['description'])];
        try {
            $pdo->beginTransaction();
            if ($id) {
                $pdo->prepare('UPDATE equipment SET name=?,category_id=?,brand=?,model=?,serial_number=?,acquisition_date=?,acquisition_price=?,next_maintenance_date=?,status=?,service_id=?,location=?,description=?,updated_by=? WHERE id=?')
                    ->execute([...$data, $uid, $id]);
                $eid = $id;
                $msg = 'Fiche équipement mise à jour.';
            } else {
                $pdo->prepare('INSERT INTO equipment(name,category_id,brand,model,serial_number,acquisition_date,acquisition_price,next_maintenance_date,status,service_id,location,description,created_by,updated_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([...$data, $uid, $uid]);
                $eid  = (int)$pdo->lastInsertId();
                $code = asset_code_for($eid);
                $pdo->prepare('UPDATE equipment SET asset_code=? WHERE id=?')->execute([$code, $eid]);
                $msg = 'Équipement ajouté avec le code ' . $code . '.';
            }
            if ($isVehicle) save_vehicle($eid, $veh);
            elseif ($id)    $pdo->prepare('DELETE FROM vehicles WHERE equipment_id=?')->execute([$eid]);
            $pdo->commit();
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = $ex->getCode() === '23000'
                ? 'Doublon détecté (code, numéro de série ou immatriculation déjà utilisé).'
                : 'Erreur d’enregistrement. Réessayez.';
        }
        if (!$errors) {
            sync_notifications(true);
            flash($msg);
            redirect('equipment_view.php?id=' . $eid);
        }
    }
}

/* ---------- View ---------- */
$back = $id ? 'equipment_view.php?id=' . $id : 'equipment.php';
page_start($id ? 'Modifier un équipement' : 'Nouvel équipement', 'equipment');
page_header('Fiche matériel', $id ? 'Modifier l’équipement' : 'Ajouter un équipement', 'Les champs marqués * sont obligatoires.',
    '<a class="btn" href="' . e($back) . '">← Retour</a>');

if ($errors) {
    echo '<div class="notice error"><b>Veuillez corriger :</b><ul>';
    foreach ($errors as $er) echo '<li>' . e($er) . '</li>';
    echo '</ul></div>';
}

echo '<form method="post" class="panel">' . csrf_field() . '<div class="form-grid">';
echo form_field('Nom de l’équipement', 'name', $item['name'], ['required' => true, 'attrs' => 'maxlength="150"']);

echo '<label>Catégorie <i class="req">*</i><select name="category_id" id="category" required><option value="">— Choisir —</option>';
foreach ($categories as $c) {
    echo '<option value="' . (int)$c['id'] . '" data-vehicle="' . (int)$c['is_vehicle'] . '"' . ((string)$item['category_id'] === (string)$c['id'] ? ' selected' : '') . '>' . e($c['name']) . '</option>';
}
echo '</select></label>';

echo form_field('Marque', 'brand', $item['brand'], ['attrs' => 'maxlength="100"'])
   . form_field('Modèle', 'model', $item['model'], ['attrs' => 'maxlength="100"'])
   . form_field('Numéro de série', 'serial_number', $item['serial_number'], ['attrs' => 'maxlength="100"'])
   . form_field('Date d’acquisition', 'acquisition_date', $item['acquisition_date'], ['type' => 'date', 'attrs' => 'min="1990-01-01" max="' . $today . '"'])
   . form_field('Prix d’acquisition (DA)', 'acquisition_price', $item['acquisition_price'], ['type' => 'number', 'attrs' => 'min="0" step="0.01"'])
   . form_field('Prochaine maintenance prévue', 'next_maintenance_date', $item['next_maintenance_date'], ['type' => 'date', 'attrs' => 'min="1990-01-01" max="2100-12-31"']);

echo '<label>État<select name="status">' . options_list(EQUIPMENT_STATUSES, $item['status']) . '</select></label>';
if (is_admin()) {
    echo '<label>Service<select name="service_id">' . options(array_column($services, 'name', 'id'), $item['service_id'], '— Non affecté —') . '</select></label>';
} else {
    echo '<label>Service affecté<input value="' . e(current_user()['service_name'] ?? 'Aucun service') . '" disabled></label>';
}
echo form_field('Emplacement', 'location', $item['location'], ['attrs' => 'maxlength="150"']);
echo '<label class="wide">Description / observations<textarea name="description" rows="3" maxlength="2000">' . e($item['description']) . '</textarea></label>';

/* ---- Vehicle block ---- */
echo '<label class="check wide"><input type="checkbox" name="is_vehicle" id="is_vehicle" value="1"' . ($isVehicle ? ' checked' : '') . '>'
   . '<span>Ce matériel est un véhicule (suivi de l’assurance et de la vidange)</span></label>';
echo '<fieldset id="vehicle-fields" class="wide fieldset"' . ($isVehicle ? '' : ' hidden') . '><legend>Véhicule — assurance et vidange</legend>'
   . '<p class="hint">Une alerte est générée ' . ALERT_SOON_DAYS . ' jours avant chaque échéance, puis à ' . ALERT_URGENT_DAYS . ' jours et à l’échéance.</p><div class="form-grid">'
   . form_field('Immatriculation', 'plate', $veh['plate'], ['attrs' => 'data-vreq maxlength="30"'])
   . form_field('Assureur', 'insurance_company', $veh['insurance_company'], ['attrs' => 'maxlength="120"'])
   . form_field('N° de police', 'insurance_policy', $veh['insurance_policy'], ['attrs' => 'maxlength="80"'])
   . form_field('Expiration de l’assurance', 'insurance_expiry', $veh['insurance_expiry'], ['type' => 'date', 'attrs' => 'data-vreq min="1990-01-01" max="2100-12-31"'])
   . form_field('Kilométrage actuel', 'current_km', $veh['current_km'], ['type' => 'number', 'attrs' => 'min="0" step="1" inputmode="numeric"'])
   . form_field('Dernière vidange (date)', 'last_oil_date', $veh['last_oil_date'], ['type' => 'date', 'attrs' => 'min="1990-01-01" max="' . $today . '"'])
   . form_field('Dernière vidange (km)', 'last_oil_km', $veh['last_oil_km'], ['type' => 'number', 'attrs' => 'min="0" step="1" inputmode="numeric"'])
   . form_field('Intervalle de vidange (km)', 'oil_interval_km', $veh['oil_interval_km'], ['type' => 'number', 'attrs' => 'min="1" step="1" inputmode="numeric"'])
   . form_field('Intervalle de vidange (mois)', 'oil_interval_months', $veh['oil_interval_months'], ['type' => 'number', 'attrs' => 'min="1" max="60" step="1" inputmode="numeric"'])
   . form_field('Prochaine vidange (date) — auto si vide', 'next_oil_date', $veh['next_oil_date'], ['type' => 'date', 'attrs' => 'min="1990-01-01" max="2100-12-31"'])
   . form_field('Prochaine vidange (km) — auto si vide', 'next_oil_km', $veh['next_oil_km'], ['type' => 'number', 'attrs' => 'min="0" step="1" inputmode="numeric"'])
   . '</div></fieldset></div>';

echo '<div class="form-actions"><button class="btn primary">Enregistrer</button><a class="btn" href="' . e($back) . '">Annuler</a></div></form>';

page_end([], <<<'JS'
(function(){
  var cb=document.getElementById('is_vehicle'),box=document.getElementById('vehicle-fields'),cat=document.getElementById('category');
  function sync(){box.hidden=!cb.checked;box.querySelectorAll('[data-vreq]').forEach(function(i){i.required=cb.checked;});}
  cb.addEventListener('change',sync);sync();
  cat.addEventListener('change',function(){
    var o=cat.options[cat.selectedIndex];
    if(o&&o.dataset.vehicle==='1'&&!cb.checked){cb.checked=true;sync();}
  });
})();
JS);
