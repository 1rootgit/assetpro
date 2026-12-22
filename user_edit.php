<?php
require __DIR__ . '/inc/bootstrap.php';
require_admin();

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$st = db()->prepare('SELECT * FROM users WHERE id=?');
$st->execute([$id]);
$u = $st->fetch() ?: abort(404, 'Utilisateur introuvable.');

if (is_post()) {
    $action = post_str('action');

    if ($action === 'update') {
        $name    = post_str('full_name');
        $role    = post_str('role');
        $service = post_str('service_id') !== '' ? (int)post_str('service_id') : null;
        $active  = isset($_POST['active']) ? 1 : 0;

        if ($name === '' || mb_strlen($name) > 150 || !in_array($role, ['admin', 'manager'], true)) {
            flash('Champs invalides.', 'error');
            redirect('user_edit.php?id=' . $id);
        }
        $validServices = array_map('intval', array_column(get_services(), 'id'));
        if ($role === 'manager' && ($service === null || !in_array($service, $validServices, true))) {
            flash('Un responsable de service doit être affecté à un service.', 'error');
            redirect('user_edit.php?id=' . $id);
        }
        // Never remove the last active administrator (also covers self-lockout).
        if ($u['role'] === 'admin' && ($role !== 'admin' || !$active)) {
            $st = db()->prepare("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1 AND id<>?");
            $st->execute([$id]);
            if ((int)$st->fetchColumn() === 0) {
                flash('Impossible : c’est le dernier administrateur actif.', 'error');
                redirect('user_edit.php?id=' . $id);
            }
        }
        db()->prepare('UPDATE users SET full_name=?,role=?,service_id=?,active=? WHERE id=?')
            ->execute([$name, $role, $role === 'admin' ? null : $service, $active, $id]);
        flash('Compte mis à jour.');
    } elseif ($action === 'reset') {
        $pw = (string)($_POST['password'] ?? '');
        if (strlen($pw) < 8) {
            flash('Mot de passe trop court (8 caractères minimum).', 'error');
            redirect('user_edit.php?id=' . $id);
        }
        db()->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
        flash('Mot de passe réinitialisé.');
    }
    redirect('user_edit.php?id=' . $id);
}

page_start('Modifier un utilisateur', 'users');
page_header('Utilisateur', $u['full_name'], 'Identifiant : ' . $u['username'], '<a class="btn" href="users.php">← Retour</a>');

echo '<section class="panel"><h2>Informations</h2><form method="post" class="form-grid">' . csrf_field()
   . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="update">'
   . form_field('Nom complet', 'full_name', $u['full_name'], ['required' => true, 'attrs' => 'maxlength="150"'])
   . '<label>Rôle<select name="role">' . options(['manager' => 'Responsable de service', 'admin' => 'Administrateur général'], $u['role']) . '</select></label>'
   . '<label>Service affecté<select name="service_id">' . options(array_column(get_services(), 'name', 'id'), $u['service_id'], '— Aucun —') . '</select></label>'
   . '<label class="check"><input type="checkbox" name="active" value="1"' . ($u['active'] ? ' checked' : '') . '><span>Compte actif</span></label>'
   . '<div class="form-actions wide"><button class="btn primary">Enregistrer</button></div></form></section>';

echo '<section class="panel"><h2>Réinitialiser le mot de passe</h2><form method="post" class="form-grid">' . csrf_field()
   . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="reset">'
   . form_field('Nouveau mot de passe', 'password', '', ['type' => 'password', 'required' => true, 'attrs' => 'minlength="8" autocomplete="new-password"'])
   . '<div class="form-actions wide"><button class="btn dark">Réinitialiser</button></div></form></section>';

page_end([], <<<'JS'
(function(){
  // Administrators are not tied to a service; managers must have one.
  var r=document.querySelector('select[name=role]'),s=document.querySelector('select[name=service_id]');
  if(!r||!s)return;
  function sync(){var a=r.value==='admin';s.disabled=a;if(a)s.value='';s.required=!a;}
  r.addEventListener('change',sync);sync();
})();
JS);
