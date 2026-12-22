<?php
require __DIR__ . '/inc/bootstrap.php';
require_admin();

$kinds = ['services' => 'Services', 'categories' => 'Catégories'];

if (is_post()) {
    $kind   = post_str('kind');
    $action = post_str('action');
    $id     = (int)($_POST['id'] ?? 0);
    $name   = mb_substr(post_str('name'), 0, 120);
    if (!isset($kinds[$kind])) { flash('Type invalide.', 'error'); redirect('settings.php'); }
    $isVehicle = isset($_POST['is_vehicle']) ? 1 : 0;

    try {
        if ($action === 'add') {
            if ($name === '') throw new RuntimeException('Nom invalide.');
            if ($kind === 'categories') db()->prepare('INSERT INTO categories(name,is_vehicle) VALUES(?,?)')->execute([$name, $isVehicle]);
            else                        db()->prepare('INSERT INTO services(name) VALUES(?)')->execute([$name]);
            flash('Élément ajouté.');
        } elseif ($action === 'save') {
            if ($id < 1 || $name === '') throw new RuntimeException('Nom invalide.');
            if ($kind === 'categories') db()->prepare('UPDATE categories SET name=?, is_vehicle=? WHERE id=?')->execute([$name, $isVehicle, $id]);
            else                        db()->prepare('UPDATE services SET name=? WHERE id=?')->execute([$name, $id]);
            flash('Modification enregistrée.');
        } elseif ($action === 'delete') {
            if ($id < 1) throw new RuntimeException('Identifiant invalide.');
            if ($kind === 'services') {
                $st = db()->prepare('SELECT (SELECT COUNT(*) FROM equipment WHERE service_id=?) + (SELECT COUNT(*) FROM users WHERE service_id=?) + (SELECT COUNT(*) FROM stocktakes WHERE service_id=?)');
                $st->execute([$id, $id, $id]);
            } else {
                $st = db()->prepare('SELECT COUNT(*) FROM equipment WHERE category_id=?');
                $st->execute([$id]);
            }
            $refs = (int)$st->fetchColumn();
            if ($refs > 0) throw new RuntimeException("Suppression refusée : $refs élément(s) y sont encore rattachés.");
            db()->prepare("DELETE FROM $kind WHERE id=?")->execute([$id]);
            flash('Élément supprimé.');
        }
    } catch (RuntimeException $ex) {
        flash($ex->getMessage(), 'error');
    } catch (PDOException $ex) {
        flash('Ce nom existe déjà.', 'error');
    }
    redirect('settings.php');
}

page_start('Paramètres', 'settings');
page_header('Configuration', 'Services et catégories', 'Ajoutez, renommez ou supprimez les entrées utilisées par le parc. Une catégorie « véhicule » active le suivi assurance / vidange.');

echo '<div class="two-col">';
foreach ($kinds as $kind => $label) {
    $rows = $kind === 'services' ? get_services() : get_categories();
    $isCat = $kind === 'categories';

    echo '<section class="panel"><h2>' . e($label) . '</h2>'
       . '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="kind" value="' . $kind . '"><input type="hidden" name="action" value="add">'
       . '<input name="name" placeholder="Nouveau nom" maxlength="120" required>'
       . ($isCat ? '<label class="check"><input type="checkbox" name="is_vehicle" value="1"><span>Véhicule</span></label>' : '')
       . '<button class="btn primary">Ajouter</button></form>';

    if (!$rows) {
        echo '<div class="empty">Aucun élément.</div>';
    } else {
        echo '<ul class="edit-list">';
        foreach ($rows as $r) {
            echo '<li><form method="post" class="edit-row">' . csrf_field()
               . '<input type="hidden" name="kind" value="' . $kind . '"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="action" value="save">'
               . '<input name="name" value="' . e($r['name']) . '" maxlength="120" required>'
               . ($isCat ? '<label class="check"><input type="checkbox" name="is_vehicle" value="1"' . ($r['is_vehicle'] ? ' checked' : '') . '><span>Véhicule</span></label>' : '')
               . '<button class="btn sm">Enregistrer</button></form>'
               . confirm_form('settings.php', ['kind' => $kind, 'id' => (int)$r['id'], 'action' => 'delete'], '<button class="link danger">Supprimer</button>', 'Supprimer cet élément ?')
               . '</li>';
        }
        echo '</ul>';
    }
    echo '</section>';
}
echo '</div>';

page_end();
