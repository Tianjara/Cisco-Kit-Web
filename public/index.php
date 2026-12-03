<?php
require dirname(__DIR__).'/app/bootstrap.php';

$p = $_GET['p'] ?? (user() ? 'dashboard' : 'login');

if ($p === 'logout') {
    log_action($pdo, 'DECONNEXION', 'session', null, 'Déconnexion');
    session_destroy();
    header('Location: index.php?p=login');
    exit;
}

/* ================================================================== */
/* API JSON                                                            */
/* ================================================================== */

if ($p === 'search_api') {
    if (!user()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Session expirée. Reconnectez-vous.']);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    try {
        $term    = trim($_GET['q'] ?? '');
        $results = [];
        if (mb_strlen($term) >= 2) {
            $like = '%'.$term.'%';

            $q = $pdo->prepare('SELECT id,code,name,commune FROM schools WHERE active=1 AND (code LIKE ? OR name LIKE ? OR commune LIKE ?) ORDER BY name LIMIT 5');
            $q->execute([$like, $like, $like]);
            foreach ($q as $r) {
                $results[] = [
                    'type'  => 'Établissement',
                    'title' => $r['name'],
                    'meta'  => $r['code'].' · '.$r['commune'],
                    'url'   => url('schools', ['edit' => $r['id']]),
                ];
            }

            $q = $pdo->prepare('SELECT id,reference,name,stock_quantity FROM kits WHERE active=1 AND (reference LIKE ? OR name LIKE ?) ORDER BY name LIMIT 5');
            $q->execute([$like, $like]);
            foreach ($q as $r) {
                $results[] = [
                    'type'  => 'Type de kit',
                    'title' => $r['name'],
                    'meta'  => $r['reference'].' · Stock : '.$r['stock_quantity'],
                    'url'   => url('kit_detail', ['id' => $r['id']]),
                ];
            }

            $q = $pdo->prepare('SELECT id,reference,distribution_date FROM distributions WHERE reference LIKE ? ORDER BY id DESC LIMIT 5');
            $q->execute([$like]);
            foreach ($q as $r) {
                $results[] = [
                    'type'  => 'Distribution',
                    'title' => $r['reference'],
                    'meta'  => 'Date : '.$r['distribution_date'],
                    'url'   => url('distribution_detail', ['id' => $r['id']]),
                ];
            }

            if (user()['role'] === 'admin') {
                $q = $pdo->prepare('SELECT id,name,username FROM users WHERE active=1 AND (name LIKE ? OR username LIKE ?) ORDER BY name LIMIT 5');
                $q->execute([$like, $like]);
                foreach ($q as $r) {
                    $results[] = [
                        'type'  => 'Utilisateur',
                        'title' => $r['name'],
                        'meta'  => $r['username'],
                        'url'   => url('users', ['edit' => $r['id']]),
                    ];
                }
            }
        }
        echo json_encode(
            ['results' => array_slice($results, 0, 15)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Erreur serveur : '.$e->getMessage()]);
    }
    exit;
}

if ($p === 'notifications_api') {
    if (!user()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Session expirée.']);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    try {
        $q = $pdo->prepare('SELECT id,title,message,link,is_read,created_at FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 6');
        $q->execute([user()['id']]);
        echo json_encode(
            ['items' => $q->fetchAll(PDO::FETCH_ASSOC)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Erreur serveur : '.$e->getMessage()]);
    }
    exit;
}

/* ================================================================== */
/* Mot de passe oublié                                                 */
/* ================================================================== */

if ($p === 'forgot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = trim($_POST['email'] ?? '');
    $flashMessage = 'Si un compte correspond à cette adresse, un e-mail de réinitialisation vient d\'être envoyé.';
    try {
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $q = $pdo->prepare('SELECT id,name,email FROM users WHERE email=? AND active=1 LIMIT 1');
            $q->execute([$email]);
            $u = $q->fetch();
            if ($u) {
                $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')->execute([$u['id']]);
                $token = generate_token(32);
                $hash  = hash('sha256', $token);
                $exp   = date('Y-m-d H:i:s', time() + 1800);
                $pdo->prepare('INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES(?,?,?)')
                    ->execute([$u['id'], $hash, $exp]);
                send_reset_mail($u['email'], $u['name'], $token);
                if (function_exists('audit')) audit($pdo, 'PASSWORD_RESET_REQUEST', 'user', (int)$u['id']);
            }
        }
    } catch (Throwable $e) {
        error_log('forgot error: '.$e->getMessage());
    }
    flash('success', $flashMessage);
    redirect('forgot');
}

$resetTokenRow = null;
if ($p === 'reset') {
    $token = $_GET['token'] ?? '';
    if ($token !== '') {
        $hash = hash('sha256', $token);
        $q = $pdo->prepare('SELECT pr.*,u.name,u.email FROM password_resets pr JOIN users u ON u.id=pr.user_id
                            WHERE pr.token_hash=? AND pr.used_at IS NULL AND pr.expires_at > NOW() LIMIT 1');
        $q->execute([$hash]);
        $resetTokenRow = $q->fetch() ?: null;
    }
}

if ($p === 'reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $token = $_POST['token'] ?? '';
    $pw1   = $_POST['password'] ?? '';
    $pw2   = $_POST['password_confirm'] ?? '';
    try {
        if (strlen($pw1) < 10) throw new RuntimeException('Le mot de passe doit contenir au moins 10 caractères.');
        if ($pw1 !== $pw2)   throw new RuntimeException('Les deux mots de passe ne correspondent pas.');
        $hash = hash('sha256', $token);
        $q = $pdo->prepare('SELECT * FROM password_resets WHERE token_hash=? AND used_at IS NULL AND expires_at > NOW() LIMIT 1');
        $q->execute([$hash]);
        $row = $q->fetch();
        if (!$row) throw new RuntimeException('Ce lien est invalide ou expiré.');
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([password_hash($pw1, PASSWORD_DEFAULT), $row['user_id']]);
        $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE id=?')->execute([$row['id']]);
        $pdo->commit();
        if (function_exists('audit')) audit($pdo, 'PASSWORD_RESET', 'user', (int)$row['user_id']);
        flash('success', 'Mot de passe modifié. Vous pouvez maintenant vous connecter.');
        redirect('login');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        redirect('reset', ['token' => $token]);
    }
}

/* ================================================================== */
/* Authentification                                                    */
/* ================================================================== */

if ($p === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim($_POST['username'] ?? '');
    $s = $pdo->prepare('SELECT * FROM users WHERE username=? AND active=1 LIMIT 1');
    $s->execute([$username]);
    $u = $s->fetch();
    if ($u && password_verify($_POST['password'] ?? '', $u['password'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'          => $u['id'],
            'name'        => $u['name'],
            'username'    => $u['username'],
            'role'        => $u['role'],
            'avatar_path' => $u['avatar_path'] ?? null,
            'theme'       => $u['theme'] ?? 'light',
        ];
        log_action($pdo, 'CONNEXION', 'session', null, 'Connexion réussie');
        if (function_exists('audit')) audit($pdo, 'LOGIN', 'user', (int)$u['id'], ['username' => $u['username']]);
        log_login_attempt($pdo, $username, true, (int)$u['id']);
        redirect('dashboard');
    }
    log_login_attempt($pdo, $username, false, null);
    $login_error = 'Identifiants incorrects ou compte désactivé.';
}

if (!in_array($p, ['login', 'forgot', 'reset'], true)) require_auth();

$write = can_write();
$theme = user()['theme'] ?? 'light';

/** Valide une date SQL stricte et refuse les dates futures pour les opérations réelles. */
function cisco_valid_operation_date($value): bool
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return false;
    return $date->format('Y-m-d') === $value && $value <= date('Y-m-d');
}

/** Accepte uniquement un entier décimal positif ou nul, sans conversion silencieuse. */
function cisco_valid_quantity($value, bool $allowZero = true): bool
{
    if (is_int($value)) return $value >= ($allowZero ? 0 : 1) && $value <= 4294967295;
    if (!is_string($value) || !preg_match('/^\d+$/', $value)) return false;
    if (strlen($value) > 10) return false;
    $number = (int) $value;
    return $number <= 4294967295 && ($allowZero || $number > 0);
}

/** Protège les cellules CSV contre l'interprétation comme formule par Excel/LibreOffice. */
function cisco_csv_safe_value($value): string
{
    $value = (string) ($value ?? '');
    return preg_match('/^[\s]*[=+@\-]/u', $value) ? "'".$value : $value;
}

/* ================================================================== */
/* Changement de thème                                                 */
/* ================================================================== */
if ($p === 'theme' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $next = ($_POST['theme'] ?? '') === 'dark' ? 'dark' : 'light';
    $q = $pdo->prepare('UPDATE users SET theme=? WHERE id=?');
    $q->execute([$next, user()['id']]);
    $_SESSION['user']['theme'] = $next;
    redirect($_POST['return'] ?? 'dashboard');
}

/* ================================================================== */
/* Traitements POST                                                    */
/* ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array($p, ['login', 'forgot', 'reset'], true)) {
    verify_csrf();

    if (!$write && !in_array($p, ['profile', 'notifications'], true)) {
        http_response_code(403);
        require dirname(__DIR__).'/views/error_403.php';
        exit;
    }

    if (in_array($p, ['users', 'import', 'backup'], true) && user()['role'] !== 'admin') {
        http_response_code(403);
        require dirname(__DIR__).'/views/error_403.php';
        exit;
    }

    /* --- Sauvegarde BDD --- */
    if ($p === 'backup' && user()['role'] === 'admin' && isset($_POST['do_backup'])) {
        try {
            $tables = [];
            $q = $pdo->query('SHOW TABLES');
            while ($row = $q->fetch(PDO::FETCH_NUM)) $tables[] = $row[0];

            $out = "-- CISCO Kit Web — Sauvegarde du ".date('Y-m-d H:i:s')."\n";
            $out .= "SET FOREIGN_KEY_CHECKS=0;\n\n";
            foreach ($tables as $t) {
                $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM);
                $out .= "DROP TABLE IF EXISTS `$t`;\n".$create[1].";\n\n";
                $rows = $pdo->query("SELECT * FROM `$t`");
                $cols = null;
                while ($r = $rows->fetch(PDO::FETCH_ASSOC)) {
                    if ($cols === null) $cols = array_keys($r);
                    $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($r));
                    $out .= "INSERT INTO `$t` (`".implode('`,`', $cols)."`) VALUES (".implode(',', $vals).");\n";
                }
                $out .= "\n";
            }
            $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
            log_action($pdo, 'SAUVEGARDE BDD', 'systeme', null, 'Export SQL');
            header('Content-Type: application/sql; charset=utf-8');
            header('Content-Disposition: attachment; filename="cisco-backup-'.date('Ymd-His').'.sql"');
            echo $out;
            exit;
        } catch (Throwable $e) {
            flash('error', 'Sauvegarde impossible : '.$e->getMessage());
            redirect('backup');
        }
    }

    /* --- Restauration BDD --- */
    if ($p === 'backup' && user()['role'] === 'admin' && isset($_POST['restore'])) {
        try {
            if (empty($_FILES['sql_file']['tmp_name'])) throw new RuntimeException('Aucun fichier.');
            $sql = file_get_contents($_FILES['sql_file']['tmp_name']);
            if (strlen($sql) < 10) throw new RuntimeException('Fichier vide.');
            $pdo->beginTransaction();
            $pdo->exec($sql);
            $pdo->commit();
            log_action($pdo, 'RESTAURATION BDD', 'systeme', null, 'Import SQL');
            if (function_exists('audit')) audit($pdo, 'RESTORE_DB', 'system', null);
            flash('success', 'Base restaurée avec succès.');
            redirect('backup');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', 'Restauration échouée : '.$e->getMessage());
            redirect('backup');
        }
    }

    /* --- Inventaire physique --- */
    if ($p === 'inventory' && isset($_POST['save_inventory'])) {
        try {
            $date = $_POST['inventory_date'] ?? '';
            $note = trim($_POST['note'] ?? '');
            $entries = $_POST['physical'] ?? [];
            if (!cisco_valid_operation_date($date)) {
                throw new RuntimeException('La date de l’inventaire doit être valide et ne peut pas être dans le futur.');
            }
            if (!is_array($entries)) throw new RuntimeException('Les quantités physiques envoyées sont invalides.');

            $pdo->beginTransaction();
            // Verrouiller les stocks avant de relever les quantités théoriques.
            $kits = $pdo->query('SELECT id,stock_quantity FROM kits WHERE active=1 ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!$kits) throw new RuntimeException('Aucun kit actif.');

            $normalized = [];
            foreach ($entries as $kitId => $value) {
                if ($value === '' || $value === null) continue; // champ vide = kit non compté
                if (!ctype_digit((string) $kitId) || !array_key_exists((int) $kitId, $kits)) {
                    throw new RuntimeException('Un kit transmis dans l’inventaire est invalide ou inactif.');
                }
                if (!cisco_valid_quantity($value, true)) {
                    throw new RuntimeException('Chaque quantité physique doit être un entier positif ou nul.');
                }
                $normalized[(int) $kitId] = (int) $value;
            }
            if (!$normalized) throw new RuntimeException('Aucune quantité physique saisie. Renseignez au moins un kit compté.');

            $ref = 'INV-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(2)));
            $pdo->prepare('INSERT INTO inventories(reference,inventory_date,note,created_by) VALUES(?,?,?,?)')
                ->execute([$ref, $date, $note, user()['id']]);
            $invId = (int) $pdo->lastInsertId();
            $insertItem = $pdo->prepare('INSERT INTO inventory_items(inventory_id,kit_id,theoretical_qty,physical_qty,diff) VALUES(?,?,?,?,?)');
            $updateStock = $pdo->prepare('UPDATE kits SET stock_quantity=? WHERE id=?');
            $insertMovement = $pdo->prepare('INSERT INTO stock_movements(kit_id,movement_type,quantity,movement_date,reference,note,user_id) VALUES(?,?,?,?,?,?,?)');

            foreach ($normalized as $kitId => $physicalQty) {
                $theoreticalQty = (int) $kits[$kitId];
                $diff = $physicalQty - $theoreticalQty;
                $insertItem->execute([$invId, $kitId, $theoreticalQty, $physicalQty, $diff]);
                if ($diff !== 0) {
                    // Affectation directe à la quantité physique : évite les calculs sur colonne UNSIGNED.
                    $updateStock->execute([$physicalQty, $kitId]);
                    $insertMovement->execute([
                        $kitId,
                        $diff > 0 ? 'ENTREE' : 'SORTIE',
                        abs($diff),
                        $date,
                        $ref,
                        'Ajustement inventaire '.$ref.' (écart '.($diff > 0 ? '+' : '').$diff.')',
                        user()['id'],
                    ]);
                }
            }
            $pdo->commit();
            log_action($pdo, 'INVENTAIRE', 'inventaire', $invId, $ref.' ('.count($normalized).' lignes)');
            flash('success', 'Inventaire '.$ref.' enregistré ('.count($normalized).' lignes).');
            redirect('inventory');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', $e->getMessage());
            redirect('inventory');
        }
    }

    /* --- Import CSV écoles --- */
    if ($p === 'import' && isset($_POST['import_schools'])) {
        try {
            if (empty($_FILES['csv_file']['tmp_name'])) throw new RuntimeException('Fichier requis.');
            $fh = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if (!$fh) throw new RuntimeException('Lecture impossible.');
            $first = fgets($fh);
            rewind($fh);
            $sep = (strpos((string) $first, ';') !== false) ? ';' : ',';
            fgetcsv($fh, 0, $sep);
            $stmt = $pdo->prepare('INSERT INTO schools(code,name,commune,fokontany,level,director,phone,address) VALUES(?,?,?,?,?,?,?,?)');
            $ins = 0; $skip = 0;
            $pdo->beginTransaction();
            while (($row = fgetcsv($fh, 0, $sep)) !== false) {
                $row = array_map('trim', $row);
                if (count($row) < 3 || $row[0] === '' || ($row[1] ?? '') === '' || ($row[2] ?? '') === '') { $skip++; continue; }
                try {
                    $stmt->execute([$row[0], $row[1] ?? '', $row[2] ?? '', $row[3] ?? '', $row[4] ?? '', $row[5] ?? '', $row[6] ?? '', $row[7] ?? '']);
                    $ins++;
                } catch (Throwable $e) { $skip++; }
            }
            $pdo->commit();
            fclose($fh);
            log_action($pdo, 'IMPORT CSV', 'etablissements', null, "$ins importés, $skip ignorés");
            flash('success', "Import terminé : $ins écoles ajoutées, $skip ignorées.");
            redirect('import');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', 'Import échoué : '.$e->getMessage());
            redirect('import');
        }
    }

    /* --- Import CSV kits --- */
    if ($p === 'import' && isset($_POST['import_kits'])) {
        try {
            if (empty($_FILES['csv_file']['tmp_name'])) throw new RuntimeException('Fichier requis.');
            $fh = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if (!$fh) throw new RuntimeException('Lecture impossible.');
            $first = fgets($fh); rewind($fh);
            $sep = (strpos((string) $first, ';') !== false) ? ';' : ',';
            fgetcsv($fh, 0, $sep);
            $stmt = $pdo->prepare('INSERT INTO kits(reference,name,description,unit,min_quantity) VALUES(?,?,?,?,?)');
            $ins = 0; $skip = 0;
            $pdo->beginTransaction();
            while (($row = fgetcsv($fh, 0, $sep)) !== false) {
                $row = array_map('trim', $row);
                if (count($row) < 2 || $row[0] === '' || ($row[1] ?? '') === '') { $skip++; continue; }
                $minimum = $row[4] ?? '5';
                if (!cisco_valid_quantity($minimum, true)) { $skip++; continue; }
                try {
                    $stmt->execute([$row[0], $row[1], $row[2] ?? '', ($row[3] ?? '') !== '' ? $row[3] : 'kit', (int) $minimum]);
                    $ins++;
                } catch (Throwable $e) { $skip++; }
            }
            $pdo->commit();
            fclose($fh);
            log_action($pdo, 'IMPORT CSV', 'kits', null, "$ins importés, $skip ignorés");
            flash('success', "Import terminé : $ins kits ajoutés, $skip ignorés.");
            redirect('import');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', 'Import échoué : '.$e->getMessage());
            redirect('import');
        }
    }

    try {
        if ($p === 'profile' && isset($_POST['save_profile'])) {
            $name  = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            if ($name === '') throw new RuntimeException('Le nom est obligatoire.');
            $avatar = upload_image($_FILES['avatar'] ?? [], 'users');
            $sql    = 'UPDATE users SET name=?,email=?';
            $args   = [$name, $email !== '' ? $email : null];
            if ($avatar) { $sql .= ',avatar_path=?'; $args[] = $avatar; }
            if (($_POST['new_password'] ?? '') !== '') {
                if (strlen($_POST['new_password']) < 10) throw new RuntimeException('Le nouveau mot de passe doit contenir au moins 10 caractères.');
                $pwq = $pdo->prepare('SELECT password FROM users WHERE id=?');
                $pwq->execute([user()['id']]);
                if (!password_verify($_POST['current_password'] ?? '', (string) $pwq->fetchColumn())) throw new RuntimeException('Le mot de passe actuel est incorrect.');
                $sql .= ',password=?';
                $args[] = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
            }
            $sql .= ' WHERE id=?';
            $args[] = user()['id'];
            $pdo->prepare($sql)->execute($args);
            $_SESSION['user']['name'] = $name;
            if ($avatar) $_SESSION['user']['avatar_path'] = $avatar;
            log_action($pdo, 'MODIFICATION PROFIL', 'utilisateur', (int) user()['id']);
            if (function_exists('audit')) audit($pdo, 'UPDATE_PROFILE', 'user', (int)user()['id']);
            flash('success', 'Profil mis à jour.');
            redirect('profile');
        }

        if ($p === 'notifications' && isset($_POST['mark_read'])) {
            $q = $pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?');
            $q->execute([(int) $_POST['id'], user()['id']]);
            redirect('notifications');
        }
        if ($p === 'notifications' && isset($_POST['mark_all'])) {
            $q = $pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=?');
            $q->execute([user()['id']]);
            redirect('notifications');
        }

        if ($p === 'schools' && isset($_POST['save_school'])) {
            $id = (int) ($_POST['id'] ?? 0);
            $d  = [trim($_POST['code']), trim($_POST['name']), trim($_POST['commune']), trim($_POST['fokontany'] ?? ''), trim($_POST['level'] ?? ''), trim($_POST['director'] ?? ''), trim($_POST['phone'] ?? ''), trim($_POST['address'] ?? '')];
            if ($id) {
                $q = $pdo->prepare('UPDATE schools SET code=?,name=?,commune=?,fokontany=?,level=?,director=?,phone=?,address=? WHERE id=?');
                $q->execute([...$d, $id]);
                log_action($pdo, 'MODIFICATION', 'établissement', $id, $d[1]);
                if (function_exists('audit')) audit($pdo, 'UPDATE_SCHOOL', 'school', $id, ['name' => $d[1]]);
            } else {
                $q = $pdo->prepare('INSERT INTO schools(code,name,commune,fokontany,level,director,phone,address) VALUES(?,?,?,?,?,?,?,?)');
                $q->execute($d);
                $newId = (int) $pdo->lastInsertId();
                log_action($pdo, 'CREATION', 'établissement', $newId, $d[1]);
                if (function_exists('audit')) audit($pdo, 'CREATE_SCHOOL', 'school', $newId, ['name' => $d[1]]);
            }
            flash('success', 'Établissement enregistré.');
            redirect('schools');
        }
        if ($p === 'schools' && isset($_POST['delete_school'])) {
            $id = (int) $_POST['id'];
            $q  = $pdo->prepare('UPDATE schools SET active=0 WHERE id=?');
            $q->execute([$id]);
            log_action($pdo, 'DÉSACTIVATION', 'établissement', $id);
            if (function_exists('audit')) audit($pdo, 'DEACTIVATE_SCHOOL', 'school', $id);
            flash('success', 'Établissement désactivé. Vous pouvez le réactiver depuis l’onglet Inactifs.');
            redirect('schools');
        }
        if ($p === 'schools' && isset($_POST['restore_school'])) {
            $id = (int) $_POST['id'];
            $q  = $pdo->prepare('UPDATE schools SET active=1 WHERE id=?');
            $q->execute([$id]);
            log_action($pdo, 'RÉACTIVATION', 'établissement', $id);
            if (function_exists('audit')) audit($pdo, 'REACTIVATE_SCHOOL', 'school', $id);
            flash('success', 'Établissement réactivé.');
            redirect('schools', ['inactive' => 1]);
        }

        if ($p === 'kits' && isset($_POST['save_kit'])) {
            $id = (int) ($_POST['id'] ?? 0);
            $reference = trim($_POST['reference'] ?? '');
            $name = trim($_POST['name'] ?? '');
            $minimumRaw = $_POST['min_quantity'] ?? '';
            if ($reference === '' || $name === '') throw new RuntimeException('La référence et la désignation sont obligatoires.');
            if (!cisco_valid_quantity($minimumRaw, true)) throw new RuntimeException('Le seuil minimal doit être un entier positif ou nul.');
            $d = [$reference, $name, trim($_POST['description'] ?? ''), trim($_POST['unit'] ?? 'kit') ?: 'kit', (int) $minimumRaw];
            $image = upload_image($_FILES['kit_image'] ?? [], 'kits');
            if ($id) {
                $sql  = 'UPDATE kits SET reference=?,name=?,description=?,unit=?,min_quantity=?';
                $args = [...$d];
                if ($image) { $sql .= ',image_path=?'; $args[] = $image; }
                $sql .= ' WHERE id=?';
                $args[] = $id;
                $pdo->prepare($sql)->execute($args);
                log_action($pdo, 'MODIFICATION', 'kit', $id, $d[1]);
                if (function_exists('audit')) audit($pdo, 'UPDATE_KIT', 'kit', $id, ['name' => $d[1]]);
            } else {
                $q = $pdo->prepare('INSERT INTO kits(reference,name,description,unit,min_quantity,image_path) VALUES(?,?,?,?,?,?)');
                $q->execute([...$d, $image]);
                $newId = (int) $pdo->lastInsertId();
                log_action($pdo, 'CREATION', 'kit', $newId, $d[1]);
                if (function_exists('audit')) audit($pdo, 'CREATE_KIT', 'kit', $newId, ['name' => $d[1]]);
            }
            flash('success', 'Type de kit enregistré.');
            redirect('kits');
        }
        if ($p === 'kits' && isset($_POST['delete_kit'])) {
            $id = (int) $_POST['id'];
            $q  = $pdo->prepare('UPDATE kits SET active=0 WHERE id=?');
            $q->execute([$id]);
            if (function_exists('audit')) audit($pdo, 'DEACTIVATE_KIT', 'kit', $id);
            flash('success', 'Type de kit désactivé. Vous pouvez le réactiver depuis l’onglet Inactifs.');
            redirect('kits');
        }
        if ($p === 'kits' && isset($_POST['restore_kit'])) {
            $id = (int) $_POST['id'];
            $q  = $pdo->prepare('UPDATE kits SET active=1 WHERE id=?');
            $q->execute([$id]);
            if (function_exists('audit')) audit($pdo, 'REACTIVATE_KIT', 'kit', $id);
            flash('success', 'Kit réactivé.');
            redirect('kits', ['inactive' => 1]);
        }

        if ($p === 'stock' && isset($_POST['stock_entry'])) {
            $kit = filter_var($_POST['kit_id'] ?? null, FILTER_VALIDATE_INT);
            $qtyRaw = $_POST['quantity'] ?? '';
            $date = $_POST['movement_date'] ?? '';
            if (!$kit || !cisco_valid_quantity($qtyRaw, false)) throw new RuntimeException('Sélectionnez un kit et saisissez une quantité entière positive valide.');
            if (!cisco_valid_operation_date($date)) throw new RuntimeException('La date de réception doit être valide et ne peut pas être dans le futur.');
            $qty = (int) $qtyRaw;
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT id,stock_quantity FROM kits WHERE id=? AND active=1 FOR UPDATE');
            $q->execute([$kit]);
            $kitRow = $q->fetch();
            if (!$kitRow) throw new RuntimeException('Kit introuvable ou inactif.');
            if ((int) $kitRow['stock_quantity'] + $qty > 4294967295) throw new RuntimeException('Le stock dépasserait la capacité maximale autorisée.');
            $pdo->prepare('UPDATE kits SET stock_quantity=stock_quantity+? WHERE id=?')->execute([$qty, $kit]);
            $pdo->prepare("INSERT INTO stock_movements(kit_id,movement_type,quantity,movement_date,reference,note,user_id) VALUES(?,'ENTREE',?,?,?,?,?)")
                ->execute([$kit, $qty, $date, trim($_POST['reference'] ?? ''), trim($_POST['note'] ?? ''), user()['id']]);
            $pdo->commit();
            log_action($pdo, 'ENTRÉE STOCK', 'kit', $kit, 'Quantité : '.$qty);
            if (function_exists('audit')) audit($pdo, 'STOCK_ENTRY', 'kit', $kit, ['qty' => $qty]);
            $check = $pdo->prepare('SELECT name,stock_quantity,min_quantity FROM kits WHERE id=?');
            $check->execute([$kit]);
            $stockInfo = $check->fetch();
            if ($stockInfo && (int) $stockInfo['stock_quantity'] <= (int) $stockInfo['min_quantity']) {
                notify_users($pdo, 'Stock à surveiller', $stockInfo['name'].' : '.$stockInfo['stock_quantity'].' unité(s) restante(s).', url('kits', ['edit' => $kit]));
            }
            flash('success', 'Entrée de stock enregistrée.');
            redirect('stock');
        }

        if ($p === 'distributions' && isset($_POST['save_distribution'])) {
            $school = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);
            $date = $_POST['distribution_date'] ?? '';
            $items = $_POST['items'] ?? [];
            if (!$school) throw new RuntimeException('Sélectionnez un établissement valide.');
            if (!cisco_valid_operation_date($date)) throw new RuntimeException('La date de distribution doit être valide et ne peut pas être dans le futur.');
            if (!is_array($items)) throw new RuntimeException('La liste des quantités est invalide.');
            $valid = [];
            foreach ($items as $kitId => $qtyRaw) {
                if (!ctype_digit((string) $kitId) || (int) $kitId < 1 || !cisco_valid_quantity($qtyRaw, true)) {
                    throw new RuntimeException('Une quantité ou un type de kit transmis est invalide.');
                }
                $qty = (int) $qtyRaw;
                if ($qty > 0) $valid[(int) $kitId] = $qty;
            }
            if (!$valid) throw new RuntimeException('Ajoutez au moins un kit avec une quantité positive.');
            ksort($valid, SORT_NUMERIC);

            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT id FROM schools WHERE id=? AND active=1');
            $q->execute([$school]);
            if (!$q->fetch()) throw new RuntimeException('Établissement invalide ou inactif.');

            // Verrouiller chaque kit puis contrôler le stock avant toute écriture.
            $lockedKits = [];
            foreach ($valid as $kitId => $qty) {
                $q = $pdo->prepare('SELECT id,name,stock_quantity FROM kits WHERE id=? AND active=1 FOR UPDATE');
                $q->execute([$kitId]);
                $kitRow = $q->fetch();
                if (!$kitRow) throw new RuntimeException('Un type de kit est invalide ou inactif.');
                if ((int) $kitRow['stock_quantity'] < $qty) throw new RuntimeException('Stock insuffisant pour : '.$kitRow['name']);
                $lockedKits[$kitId] = $kitRow;
            }

            $ref = 'DIST-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(2)));
            $pdo->prepare('INSERT INTO distributions(reference,school_id,distribution_date,note,created_by) VALUES(?,?,?,?,?)')
                ->execute([$ref, $school, $date, trim($_POST['note'] ?? ''), user()['id']]);
            $dist = (int) $pdo->lastInsertId();
            $insertItem = $pdo->prepare('INSERT INTO distribution_items(distribution_id,kit_id,quantity) VALUES(?,?,?)');
            $updateStock = $pdo->prepare('UPDATE kits SET stock_quantity=stock_quantity-? WHERE id=?');
            $insertMovement = $pdo->prepare("INSERT INTO stock_movements(kit_id,movement_type,quantity,movement_date,reference,note,user_id) VALUES(?,'SORTIE',?,?,?,?,?)");
            foreach ($valid as $kitId => $qty) {
                $insertItem->execute([$dist, $kitId, $qty]);
                $updateStock->execute([$qty, $kitId]);
                $insertMovement->execute([$kitId, $qty, $date, $ref, 'Distribution vers établissement #'.$school, user()['id']]);
            }
            $pdo->commit();
            log_action($pdo, 'DISTRIBUTION', 'distribution', $dist, $ref);
            if (function_exists('audit')) audit($pdo, 'DISTRIBUTION', 'distribution', $dist, ['ref' => $ref, 'items' => $valid]);
            notify_users($pdo, 'Nouvelle distribution', 'La distribution '.$ref.' a été enregistrée.', url('distribution_detail', ['id' => $dist]));
            foreach ($valid as $kitId => $qty) {
                $check = $pdo->prepare('SELECT name,stock_quantity,min_quantity FROM kits WHERE id=?');
                $check->execute([$kitId]);
                $kitInfo = $check->fetch();
                if ($kitInfo && (int) $kitInfo['stock_quantity'] <= (int) $kitInfo['min_quantity']) {
                    notify_users($pdo, 'Stock faible après distribution', $kitInfo['name'].' : '.$kitInfo['stock_quantity'].' unité(s) restante(s).', url('kits', ['edit' => $kitId]));
                }
            }
            flash('success', 'Distribution '.$ref.' enregistrée et stock mis à jour.');
            redirect('distributions');
        }

        if ($p === 'users' && isset($_POST['save_user'])) {
            if (user()['role'] !== 'admin') throw new RuntimeException('Accès réservé à un administrateur.');
            $id       = (int) ($_POST['id'] ?? 0);
            $name     = trim($_POST['name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $role     = $_POST['role'] ?? '';
            $password = $_POST['password'] ?? '';
            if ($name === '' || $username === '') throw new RuntimeException('Le nom et le nom d’utilisateur sont obligatoires.');
            if (!in_array($role, ['admin', 'gestionnaire', 'consultation'], true)) throw new RuntimeException('Rôle invalide.');
            if ($id) {
                if ($password !== '' && strlen($password) < 10) throw new RuntimeException('Le mot de passe doit contenir au moins 10 caractères.');
                if ($id === (int) user()['id'] && $role !== 'admin') throw new RuntimeException('Vous ne pouvez pas retirer votre propre rôle administrateur.');
                $currentUserQuery = $pdo->prepare('SELECT role,active FROM users WHERE id=? LIMIT 1');
                $currentUserQuery->execute([$id]);
                $currentUserRow = $currentUserQuery->fetch();
                if (!$currentUserRow) throw new RuntimeException('Utilisateur introuvable.');
                if ($currentUserRow['role'] === 'admin' && (int) $currentUserRow['active'] === 1 && $role !== 'admin') {
                    $activeAdmins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1")->fetchColumn();
                    if ($activeAdmins <= 1) throw new RuntimeException('Impossible de retirer le rôle du dernier administrateur actif.');
                }
                if ($password !== '') {
                    $q = $pdo->prepare('UPDATE users SET name=?,username=?,role=?,password=? WHERE id=?');
                    $q->execute([$name, $username, $role, password_hash($_POST['password'], PASSWORD_DEFAULT), $id]);
                } else {
                    $q = $pdo->prepare('UPDATE users SET name=?,username=?,role=? WHERE id=?');
                    $q->execute([$name, $username, $role, $id]);
                }
                if (function_exists('audit')) audit($pdo, 'UPDATE_USER', 'user', $id, ['role' => $role]);
            } else {
                if (strlen($password) < 10) throw new RuntimeException('Le mot de passe doit contenir au moins 10 caractères.');
                $q = $pdo->prepare('INSERT INTO users(name,username,password,role) VALUES(?,?,?,?)');
                $q->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $role]);
                if (function_exists('audit')) audit($pdo, 'CREATE_USER', 'user', (int)$pdo->lastInsertId(), ['username' => $username]);
            }
            flash('success', 'Utilisateur enregistré.');
            redirect('users');
        }

        /* --- Activer / désactiver un utilisateur (admin) --- */
        if ($p === 'users' && isset($_POST['toggle_user']) && user()['role'] === 'admin') {
            $id = (int) $_POST['id'];
            // Sécurité : ne pas se désactiver soi-même
            if ($id === (int) user()['id']) {
                flash('error', 'Vous ne pouvez pas désactiver votre propre compte.');
                redirect('users');
            }
            $q = $pdo->prepare('SELECT id, username, role, active FROM users WHERE id=? LIMIT 1');
            $q->execute([$id]);
            $target = $q->fetch();
            if (!$target) {
                flash('error', 'Utilisateur introuvable.');
                redirect('users');
            }
            $newActive = (int) $target['active'] === 1 ? 0 : 1;
            // Sécurité : ne pas désactiver le dernier admin actif
            if ($newActive === 0 && $target['role'] === 'admin') {
                $cnt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1");
                $cnt->execute();
                if ((int) $cnt->fetchColumn() <= 1) {
                    flash('error', 'Impossible de désactiver le dernier administrateur actif.');
                    redirect('users');
                }
            }
            $pdo->prepare('UPDATE users SET active=? WHERE id=?')->execute([$newActive, $id]);
            log_action($pdo, $newActive ? 'RÉACTIVATION UTILISATEUR' : 'DÉSACTIVATION UTILISATEUR', 'utilisateur', $id, $target['username']);
            flash('success', $newActive ? 'Utilisateur réactivé.' : 'Utilisateur désactivé.');
            redirect('users');
        }

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', $e instanceof PDOException
            ? 'Opération impossible : vérifiez les champs et les contraintes.'
            : $e->getMessage());
        redirect($p);
    }
}

/* ================================================================== */
/* Export CSV                                                          */
/* ================================================================== */
if ($p === 'export') {
    require_auth();
    $from = $_GET['from'] ?? '';
    $to   = $_GET['to'] ?? date('Y-m-d');
    if ($from !== '' && !cisco_valid_operation_date($from)) { http_response_code(400); exit('Date de début invalide.'); }
    if ($to !== '' && !cisco_valid_operation_date($to)) { http_response_code(400); exit('Date de fin invalide.'); }
    if ($from !== '' && $to !== '' && $from > $to) { http_response_code(400); exit('La date de début doit précéder la date de fin.'); }
    $sql  = "SELECT d.reference,d.distribution_date,s.code school_code,s.name school_name,k.reference kit_reference,k.name kit_name,di.quantity,u.name agent
             FROM distribution_items di
             JOIN distributions d ON d.id=di.distribution_id
             JOIN schools s ON s.id=d.school_id
             JOIN kits k ON k.id=di.kit_id
             JOIN users u ON u.id=d.created_by
             WHERE 1=1";
    $args = [];
    if ($from) { $sql .= ' AND d.distribution_date>=?'; $args[] = $from; }
    if ($to)   { $sql .= ' AND d.distribution_date<=?'; $args[] = $to; }
    $sql .= ' ORDER BY d.distribution_date DESC,d.id DESC';
    $q = $pdo->prepare($sql);
    $q->execute($args);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rapport-distributions.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Référence', 'Date', 'Code établissement', 'Établissement', 'Réf. kit', 'Kit', 'Quantité', 'Agent'], ';');
    while ($r = $q->fetch(PDO::FETCH_ASSOC)) fputcsv($out, array_map('cisco_csv_safe_value', $r), ';');
    fclose($out);
    exit;
}

/* ================================================================== */
/* QR Code distribution                                                */
/* ================================================================== */
if ($p === 'qr') {
    require_auth();
    $id = (int) ($_GET['id'] ?? 0);
    $q = $pdo->prepare('SELECT d.reference,s.name school,d.distribution_date FROM distributions d JOIN schools s ON s.id=d.school_id WHERE d.id=?');
    $q->execute([$id]);
    $d = $q->fetch();
    if (!$d) { http_response_code(404); exit('Introuvable'); }

    $payload = 'CISCO|'.$d['reference'].'|'.$d['school'].'|'.$d['distribution_date'];
    $qrUrl   = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&data='.urlencode($payload);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><title>QR '.e($d['reference']).'</title></head><body style="margin:0;display:grid;place-items:center;min-height:100vh;background:#fff;">';
    echo '<div style="text-align:center;font-family:Arial,sans-serif;padding:16px;">';
    echo '<img src="'.htmlspecialchars($qrUrl).'" alt="QR Code" style="width:300px;height:300px;">';
    echo '<p style="font-size:12px;color:#555;margin-top:8px;">'.htmlspecialchars($d['reference']).'</p>';
    echo '<button onclick="window.print()" style="margin-top:12px;padding:8px 16px;background:#1d4ed8;color:#fff;border:none;border-radius:6px;cursor:pointer;">Imprimer</button>';
    echo '</div></body></html>';
    exit;
}

$flash = get_flash();

/* ================================================================== */
/* Helpers d'affichage                                                 */
/* ================================================================== */

function svg_icon(string $name, string $extra = ''): string
{
    static $paths = [
        'dashboard'   => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>',
        'school'      => '<path d="M3 21h18"/><path d="M5 21V7l7-4 7 4v14"/><path d="M9 21v-6h6v6"/>',
        'box'         => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>',
        'stock'       => '<line x1="12" y1="5" x2="12" y2="19"/><polyline points="19 12 12 19 5 12"/>',
        'distribution'=> '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
        'report'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        'sparkle'     => '<path d="M12 2l2.4 6.6L21 11l-6.6 2.4L12 20l-2.4-6.6L3 11l6.6-2.4z"/>',
        'bell'        => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
        'users'       => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'search'      => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
        'menu'        => '<line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'close'       => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
        'sun'         => '<circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/>',
        'moon'        => '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>',
        'logout'      => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'profile'     => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'plus'        => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
        'check'       => '<polyline points="20 6 9 17 4 12"/>',
        'alert'       => '<path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        'info'        => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
        'edit'        => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4z"/>',
        'trash'       => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
        'eye'         => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        'eye-off'     => '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/>',
        'lock'        => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'print'       => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'download'    => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
        'upload'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
        'calendar'    => '<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        'arrow-left'  => '<line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/>',
        'arrow-right' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
        'chevron-down'=> '<polyline points="6 9 12 15 18 9"/>',
        'chevron-up'  => '<polyline points="18 15 12 9 6 15"/>',
        'trending-up' => '<polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/>',
        'trending-down'=> '<polyline points="23 18 13.5 8.5 8.5 13.5 1 6"/><polyline points="17 18 23 18 23 12"/>',
        'activity'    => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
        'image'       => '<rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
        'database'    => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/>',
        'clipboard'   => '<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/>',
        'history'     => '<path d="M3 3v5h5"/><path d="M3.05 13A9 9 0 1 0 6 5.3L3 8"/><path d="M12 7v5l4 2"/>',
        'qr'          => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3z"/><path d="M21 14v7h-7"/>',
        'key'         => '<path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>',
    ];
    $path = $paths[$name] ?? $paths['info'];
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
}

function nav_item(string $page, string $icon, string $label, string $current, ?int $badge = null, string $badgeClass = ''): string
{
    $active = $current === $page ? ' active' : '';
    $badgeHtml = '';
    if ($badge !== null && $badge > 0) {
        $badgeHtml = '<span class="nav-badge '.$badgeClass.'">'.($badge > 99 ? '99+' : $badge).'</span>';
    }
    return '<a class="nav-link'.$active.'" href="'.url($page).'">'
        . svg_icon($icon)
        . '<span>'.e($label).'</span>'
        . $badgeHtml
        . '</a>';
}

function unread_notifications_count(PDO $pdo): int
{
    $q = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');
    $q->execute([user()['id']]);
    return (int) $q->fetchColumn();
}

$unreadCount = user() ? unread_notifications_count($pdo) : 0;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1e40af">
    <title><?= e(page_title($p)) ?> · CISCO Kit scolaire</title>
    <link rel="stylesheet" href="assets/style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js" defer></script>
</head>
<body class="theme-<?= e($theme) ?>">

<?php if ($p === 'login'): ?>

    <div class="login-shell">
        <div class="login-card">
            <div class="brand-mark brand-mark-round">
                <img src="assets/logo.png" alt="Logo CISCO"
                     onerror="this.style.display='none'; this.parentNode.innerHTML='CS';">
            </div>
            <p class="eyebrow">CIRCONSCRIPTION SCOLAIRE</p>
            <h1>Gestion des kits scolaires</h1>
            <p class="muted">Connectez-vous pour accéder à votre espace de gestion.</p>

            <?php if (!empty($login_error)): ?>
                <div class="alert error"><?= e($login_error) ?></div>
            <?php endif; ?>

            <form method="post">
                <?= csrf_field() ?>
                <label>Nom d'utilisateur<input name="username" required autocomplete="username" autofocus></label>
                <label>Mot de passe
                    <div class="pw-wrap">
                        <input type="password" name="password" id="login-pw" required autocomplete="current-password">
                        <button type="button" class="pw-toggle" data-pw-toggle="login-pw" aria-label="Afficher le mot de passe">
                            <?= svg_icon('eye') ?>
                        </button>
                    </div>
                </label>
                <button class="btn primary full">Se connecter</button>
            </form>

            <p class="tiny" style="margin-top:.75rem;">
                <a href="<?= url('forgot') ?>" style="font-size:.85rem;">Mot de passe oublié ?</a>
            </p>

            <p class="tiny muted">CISCO Midongy-Atsimo · Système de gestion et de traçabilité</p>
        </div>
    </div>

<?php elseif ($p === 'forgot'): ?>

    <div class="login-shell">
        <div class="login-card">
            <div class="brand-mark brand-mark-round"><?= svg_icon('key') ?></div>
            <p class="eyebrow">RÉINITIALISATION</p>
            <h1>Mot de passe oublié</h1>
            <p class="muted">Saisissez l'adresse e-mail associée à votre compte.</p>

            <?php $f = get_flash(); if ($f): ?>
                <div class="alert <?= e($f['type']) ?>"><?= e($f['message']) ?></div>
            <?php endif; ?>

            <form method="post">
                <?= csrf_field() ?>
                <label>Adresse e-mail<input type="email" name="email" required autocomplete="email" autofocus></label>
                <button class="btn primary full">Envoyer le lien</button>
            </form>

            <p class="tiny" style="margin-top:.75rem;">
                <a href="<?= url('login') ?>" style="font-size:.85rem;">← Retour à la connexion</a>
            </p>
        </div>
    </div>

<?php elseif ($p === 'reset'): ?>

    <div class="login-shell">
        <div class="login-card">
            <div class="brand-mark brand-mark-round"><?= svg_icon('lock') ?></div>
            <p class="eyebrow">NOUVEAU MOT DE PASSE</p>
            <h1>Choisir un mot de passe</h1>

            <?php if (!$resetTokenRow): ?>
                <div class="alert error">Ce lien est invalide, déjà utilisé ou expiré.</div>
                <p class="tiny"><a href="<?= url('forgot') ?>">Demander un nouveau lien</a></p>
            <?php else: ?>
                <p class="muted">Pour votre compte <b><?= e($resetTokenRow['email']) ?></b>.</p>
                <?php $f = get_flash(); if ($f): ?>
                    <div class="alert <?= e($f['type']) ?>"><?= e($f['message']) ?></div>
                <?php endif; ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="token" value="<?= e($_GET['token']) ?>">
                    <label>Nouveau mot de passe
                        <div class="pw-wrap">
                            <input type="password" name="password" id="reset-pw1" minlength="10" required autocomplete="new-password">
                            <button type="button" class="pw-toggle" data-pw-toggle="reset-pw1" aria-label="Afficher le mot de passe">
                                <?= svg_icon('eye') ?>
                            </button>
                        </div>
                    </label>
                    <label>Confirmer
                        <div class="pw-wrap">
                            <input type="password" name="password_confirm" id="reset-pw2" minlength="10" required autocomplete="new-password">
                            <button type="button" class="pw-toggle" data-pw-toggle="reset-pw2" aria-label="Afficher le mot de passe">
                                <?= svg_icon('eye') ?>
                            </button>
                        </div>
                    </label>
                    <button class="btn primary full">Modifier le mot de passe</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

<?php else: ?>

    <div class="app-shell">
        <div class="sidebar-overlay" id="sidebar-overlay"></div>

        <aside class="sidebar" id="sidebar" role="navigation" aria-label="Navigation principale">
            <div class="sidebar-header">
                <a class="brand" href="<?= url() ?>">
                    <span class="brand-logo">
                        <img src="assets/logo.png" alt="Logo CISCO"
                             onerror="this.style.display='none'; this.nextElementSibling.style.display='grid';">
                        <span class="brand-logo-fallback" style="display:none;">CS</span>
                    </span>
                    <span class="brand-text">
                        <b>CISCO</b>
                        <small>Kits scolaires</small>
                    </span>
                </a>
            </div>

            <nav class="sidebar-nav" id="sidebar-nav">
                <div class="nav-section">
                    <div class="nav-section-title">Espace de travail</div>
                    <?= nav_item('dashboard',   'dashboard',    'Tableau de bord', $p) ?>
                    <?= nav_item('schools',     'school',       'Établissements',  $p) ?>
                    <?= nav_item('kits',        'box',          'Types de kits',   $p) ?>
                    <?= nav_item('stock',       'stock',        'Mouvements de stock', $p) ?>
                    <?= nav_item('inventory',   'clipboard',    'Inventaire physique', $p) ?>
                    <?= nav_item('distributions','distribution','Distributions',  $p) ?>
                    <?= nav_item('reports',     'report',       'Rapports',        $p) ?>
                    <?= nav_item('assistant',   'sparkle',      'CISCO Intelligence', $p) ?>
                </div>

                <?php if (user()['role'] === 'admin'): ?>
                    <div class="nav-section">
                        <div class="nav-section-title">Administration</div>
                        <?= nav_item('users',    'users',      'Utilisateurs',       $p) ?>
                        <?= nav_item('import',   'upload',     'Import CSV',         $p) ?>
                        <?= nav_item('backup',   'database',   'Sauvegarde BDD',     $p) ?>
                        <?= nav_item('logins',   'history',    'Historique connexions', $p) ?>
                    </div>
                <?php endif; ?>
            </nav>

            <div class="sidebar-footer">
                <div class="sidebar-footer-meta">
                    <small>© <?= date('Y') ?> CISCO Midongy-Atsimo</small>
                </div>
            </div>
        </aside>

        <div class="main-content">
            <header class="topbar">
                <div class="topbar-left">
                    <button type="button" class="hamburger" id="hamburger" aria-label="Menu" aria-controls="sidebar" aria-expanded="false">
                        <?= svg_icon('menu') ?>
                    </button>
                    <div class="topbar-title">
                        <span class="eyebrow">CISCO MIDONGY-ATSIMO</span>
                        <h2><?= e(page_title($p)) ?></h2>
                    </div>
                </div>

                <div class="topbar-right">
                    <button type="button" class="icon-btn mobile-search-btn" id="mobile-search-btn" aria-label="Rechercher">
                        <?= svg_icon('search') ?>
                    </button>
                    <div class="global-search" id="global-search">
                        <span class="global-search-icon"><?= svg_icon('search') ?></span>
                        <input id="globalSearch" type="search" class="global-search-input" placeholder="Rechercher… " autocomplete="off" aria-label="Recherche globale">
                        <span class="global-search-shortcut">Ctrl+K</span>
                        <div id="searchResults" class="search-results" hidden></div>
                    </div>

                    <div class="notif-menu" id="notif-menu">
                        <button type="button" class="icon-btn notif-btn" id="notif-menu-trigger" aria-haspopup="true" aria-expanded="false" aria-controls="notif-menu-dropdown" aria-label="Notifications">
                            <?= svg_icon('bell') ?>
                            <?php if ($unreadCount > 0): ?>
                                <i class="notif-badge" id="notif-badge-count"><?= min($unreadCount, 99) ?></i>
                            <?php endif; ?>
                        </button>
                        <div class="notif-menu-dropdown" id="notif-menu-dropdown" hidden>
                            <div class="notif-menu-head">
                                <b>Notifications</b>
                                <a href="<?= url('notifications') ?>">Tout voir <?= svg_icon('arrow-right') ?></a>
                            </div>
                            <div class="notif-menu-list" id="notif-menu-list">
                                <p class="notif-menu-empty">Chargement…</p>
                            </div>
                        </div>
                    </div>

                    <form method="post" action="<?= url('theme') ?>" class="theme-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="theme" value="<?= $theme === 'dark' ? 'light' : 'dark' ?>">
                        <input type="hidden" name="return" value="<?= e($p) ?>">
                        <button class="icon-btn theme-btn" title="Changer de thème" aria-label="Changer de thème">
                            <?= $theme === 'dark' ? svg_icon('sun') : svg_icon('moon') ?>
                        </button>
                    </form>

                    <div class="user-menu" id="user-menu">
                        <button type="button" class="user-menu-trigger" id="user-menu-trigger" aria-haspopup="true" aria-expanded="false" aria-controls="user-menu-dropdown">
                            <span class="user-menu-avatar">
                                <?= user_avatar(user()) ?>
                                <span class="status-dot"></span>
                            </span>
                            <span class="user-menu-meta">
                                <b><?= e(user()['name']) ?></b>
                                <small><?= e(user()['role']) ?></small>
                            </span>
                            <?= svg_icon('chevron-down') ?>
                        </button>
                        <div class="user-menu-dropdown" id="user-menu-dropdown" hidden>
                            <a href="<?= url('profile') ?>"><?= svg_icon('profile') ?><span>Mon profil</span></a>
                            <div class="user-menu-divider"></div>
                            <a class="user-menu-logout" href="<?= url('logout') ?>"><?= svg_icon('logout') ?><span>Déconnexion</span></a>
                        </div>
                    </div>
                </div>
            </header>

            <section class="content">
                <?php if ($flash): ?>
                    <div class="alert <?= e($flash['type']) ?>">
                        <?= svg_icon($flash['type'] === 'success' ? 'check' : 'alert') ?>
                        <span><?= e($flash['message']) ?></span>
                    </div>
                <?php endif; ?>

<?php
/* ================================================================== */
/* DASHBOARD                                                           */
/* ================================================================== */
if ($p === 'dashboard') {
    $stats = [
        'schools'       => (int) $pdo->query('SELECT COUNT(*) FROM schools WHERE active=1')->fetchColumn(),
        'kits'          => (int) $pdo->query('SELECT COUNT(*) FROM kits WHERE active=1')->fetchColumn(),
        'stock'         => (int) $pdo->query('SELECT COALESCE(SUM(stock_quantity),0) FROM kits WHERE active=1')->fetchColumn(),
        'distributions' => (int) $pdo->query('SELECT COUNT(DISTINCT d.id) FROM distributions d INNER JOIN distribution_items di ON di.distribution_id=d.id WHERE d.distribution_date<=CURDATE()')->fetchColumn(),
        'future_distributions' => (int) $pdo->query('SELECT COUNT(DISTINCT d.id) FROM distributions d INNER JOIN distribution_items di ON di.distribution_id=d.id WHERE d.distribution_date>CURDATE()')->fetchColumn(),
        'distributed'   => (int) $pdo->query('SELECT COALESCE(SUM(di.quantity),0) FROM distributions d INNER JOIN distribution_items di ON di.distribution_id=d.id WHERE d.distribution_date<=CURDATE()')->fetchColumn(),
        'low_count'     => (int) $pdo->query('SELECT COUNT(*) FROM kits WHERE active=1 AND stock_quantity<=min_quantity')->fetchColumn(),
    ];
    $low    = $pdo->query('SELECT * FROM kits WHERE active=1 AND stock_quantity<=min_quantity ORDER BY stock_quantity ASC LIMIT 6')->fetchAll();
    $recent = $pdo->query('SELECT d.*,s.name school,u.name agent,COALESCE((SELECT SUM(quantity) FROM distribution_items WHERE distribution_id=d.id),0) total FROM distributions d JOIN schools s ON s.id=d.school_id JOIN users u ON u.id=d.created_by ORDER BY d.distribution_date DESC,d.id DESC LIMIT 7')->fetchAll();
    $lastMovements = $pdo->query('SELECT m.*,k.name kit_name,u.name agent FROM stock_movements m JOIN kits k ON k.id=m.kit_id JOIN users u ON u.id=m.user_id ORDER BY m.id DESC LIMIT 5')->fetchAll();
    $monthlyRows = $pdo->query("SELECT DATE_FORMAT(d.distribution_date, '%Y-%m') AS mois, SUM(di.quantity) AS qty FROM distributions d JOIN distribution_items di ON di.distribution_id=d.id WHERE d.distribution_date>=DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 5 MONTH),'%Y-%m-01') AND d.distribution_date<=CURDATE() GROUP BY mois ORDER BY mois")->fetchAll(PDO::FETCH_KEY_PAIR);
    $monthly = [];
    $monthStart = new DateTimeImmutable(date('Y-m-01', strtotime('-5 months')));
    for ($i = 0; $i < 6; $i++) {
        $monthKey = $monthStart->modify('+'.$i.' months')->format('Y-m');
        $monthly[] = ['mois' => $monthKey, 'qty' => (int) ($monthlyRows[$monthKey] ?? 0)];
    }
    $bySchoolChart = $pdo->query("SELECT s.name, SUM(di.quantity) qty FROM distributions d JOIN distribution_items di ON di.distribution_id=d.id JOIN schools s ON s.id=d.school_id WHERE d.distribution_date<=CURDATE() GROUP BY s.id,s.name ORDER BY qty DESC LIMIT 5")->fetchAll();
    $byKitChart = $pdo->query("SELECT k.name, SUM(di.quantity) qty FROM distributions d JOIN distribution_items di ON di.distribution_id=d.id JOIN kits k ON k.id=di.kit_id WHERE d.distribution_date<=CURDATE() GROUP BY k.id,k.name ORDER BY qty DESC LIMIT 5")->fetchAll();
    $cards = [
        ['Établissements',   $stats['schools'],       'school',       'blue'],
        ['Types de kits',    $stats['kits'],          'box',          'violet'],
        ['Kits en stock',    $stats['stock'],         'stock',        'green'],
        ['Distributions',    $stats['distributions'], 'distribution', 'orange'],
        ['Dates futures',    $stats['future_distributions'], 'calendar', 'orange'],
        ['Kits distribués',  $stats['distributed'],   'trending-up',  'violet'],
        ['Stocks faibles',   $stats['low_count'],     'alert',        'orange'],
    ];
    echo '<div class="page-header"><div><p class="eyebrow">Vue d’ensemble</p><h1>Suivi des stocks et des distributions</h1><p class="muted">Centralisez les mouvements de kits scolaires et gardez une trace claire des opérations.</p></div></div>';
    echo '<div class="stats-grid">';
    foreach ($cards as $c) {
        echo '<article class="stat-card"><div class="stat-icon '.$c[3].'">'.svg_icon($c[2]).'</div><div class="stat-content"><small>'.e($c[0]).'</small><strong>'.money_qty($c[1]).'</strong></div></article>';
    }
    echo '</div>';

    echo '<div class="two-col">';
    echo '<section class="panel"><div class="panel-head"><div><h3>Évolution des distributions (6 mois)</h3><p>Quantités distribuées par mois</p></div></div><div class="chart-wrap"><canvas id="chartMonthly"></canvas></div></section>';
    echo '<section class="panel"><div class="panel-head"><div><h3>Top 5 établissements</h3><p>Bénéficiaires les plus servis</p></div></div><div class="chart-wrap"><canvas id="chartSchool"></canvas></div></section>';
    echo '</div>';

    echo '<div class="two-col">';
    echo '<section class="panel"><div class="panel-head"><div><h3>Répartition par type de kit</h3><p>Volume distribué</p></div></div><div class="chart-wrap"><canvas id="chartKit"></canvas></div></section>';
    echo '<section class="panel"><div class="panel-head"><div><h3>Derniers mouvements</h3><p>5 dernières opérations de stock</p></div><a class="text-link" href="'.url('stock').'">Tout voir '.svg_icon('arrow-right').'</a></div>';
    foreach ($lastMovements as $m) {
        echo '<div class="low-item"><div><b>'.e($m['kit_name']).'</b><small>'.e($m['movement_date']).' · '.e($m['agent']).'</small></div><span class="pill '.($m['movement_type'] === 'ENTREE' ? 'success' : 'warning').'">'.$m['movement_type'].' '.money_qty((int)$m['quantity']).'</span></div>';
    }
    if (!$lastMovements) echo '<p class="empty">Aucun mouvement.</p>';
    echo '</section></div>';

    echo '<div class="two-col">';
    echo '<section class="panel"><div class="panel-head"><div><h3>Distributions récentes</h3><p>Dernières opérations enregistrées</p></div><a class="text-link" href="'.url('distributions').'">Tout voir '.svg_icon('arrow-right').'</a></div><div class="table-wrap"><table><thead><tr><th>Référence</th><th>Établissement</th><th>Date</th><th>Quantité</th></tr></thead><tbody>';
    foreach ($recent as $r) {
        echo '<tr><td data-label="Référence"><b>'.e($r['reference']).'</b></td><td data-label="Établissement">'.e($r['school']).'</td><td data-label="Date">'.e($r['distribution_date']).($r['distribution_date'] > date('Y-m-d') ? ' <span class="pill warning">Date future</span>' : '').'</td><td data-label="Quantité">'.money_qty((int) $r['total']).'</td></tr>';
    }
    if (!$recent) echo '<tr><td colspan="4" class="empty">Aucune distribution enregistrée.</td></tr>';
    echo '</tbody></table></div></section>';
    echo '<section class="panel"><div class="panel-head"><div><h3>Alertes de stock</h3><p>Seuil minimal atteint ou dépassé</p></div><a class="text-link" href="'.url('stock').'">Gérer '.svg_icon('arrow-right').'</a></div>';
    foreach ($low as $k) {
        echo '<div class="low-item"><div><b>'.e($k['name']).'</b><small>'.e($k['reference']).'</small></div><span class="pill danger">'.money_qty((int) $k['stock_quantity']).' / min. '.money_qty((int) $k['min_quantity']).'</span></div>';
    }
    if (!$low) echo '<p class="empty">Aucune alerte de stock.</p>';
    echo '</section></div>';

    echo '<script>window.DASHBOARD_DATA = {';
    echo 'monthly: '.json_encode($monthly, JSON_UNESCAPED_UNICODE).',';
    echo 'school: '.json_encode($bySchoolChart, JSON_UNESCAPED_UNICODE).',';
    echo 'kit: '.json_encode($byKitChart, JSON_UNESCAPED_UNICODE);
    echo '};</script>';
}

/* ================================================================== */
/* ÉTABLISSEMENTS                                                      */
/* ================================================================== */
elseif ($p === 'schools') {
    $edit = null;
    if (isset($_GET['edit'])) {
        $q = $pdo->prepare('SELECT * FROM schools WHERE id=?');
        $q->execute([(int) $_GET['edit']]);
        $edit = $q->fetch();
    }

    $showInactive = !empty($_GET['inactive']);
    $whereActive  = $showInactive ? 'WHERE active=0' : 'WHERE active=1';
    $rows = $pdo->query("SELECT * FROM schools $whereActive ORDER BY name")->fetchAll();

    $totalActive   = (int) $pdo->query('SELECT COUNT(*) FROM schools WHERE active=1')->fetchColumn();
    $totalInactive = (int) $pdo->query('SELECT COUNT(*) FROM schools WHERE active=0')->fetchColumn();

    echo '<div class="page-actions"><div><h3>Répertoire des établissements</h3><p>Écoles bénéficiaires enregistrées dans la circonscription.</p></div>'.($write ? '<a class="btn primary" href="'.url('schools', ['new' => 1]).'">'.svg_icon('plus').' Nouvel établissement</a>' : '').'</div>';

    echo '<div class="segmented" role="tablist" style="margin-bottom:1rem;display:inline-flex;gap:.25rem;padding:.25rem;background:var(--surface-alt);border-radius:999px;">';
    echo '<a class="segmented-item'.($showInactive ? '' : ' active').'" href="'.url('schools').'">Actifs <span class="segmented-count">'.$totalActive.'</span></a>';
    echo '<a class="segmented-item'.($showInactive ? ' active' : '').'" href="'.url('schools', ['inactive' => 1]).'">Inactifs <span class="segmented-count">'.$totalInactive.'</span></a>';
    echo '</div>';

    if ($write && (isset($_GET['new']) || $edit)) {
        echo '<section class="panel form-panel"><div class="panel-head"><h3>'.($edit ? 'Modifier l’établissement' : 'Ajouter un établissement').'</h3><a class="text-link" href="'.url('schools').'">Fermer</a></div><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="id" value="'.e($edit['id'] ?? '').'">';
        foreach (['code' => 'Code établissement', 'name' => 'Nom de l’établissement', 'commune' => 'Commune', 'fokontany' => 'Fokontany', 'level' => 'Niveau (EPP, CEG, Lycée)', 'director' => 'Directeur / responsable', 'phone' => 'Téléphone', 'address' => 'Adresse'] as $key => $label) {
            $required = in_array($key, ['code', 'name', 'commune']) ? 'required' : '';
            echo '<label>'.e($label).'<input name="'.e($key).'" value="'.e($edit[$key] ?? '').'" '.$required.'></label>';
        }
        echo '<div class="form-actions"><button class="btn primary" name="save_school">Enregistrer</button></div></form></section>';
    }

    echo '<section class="panel"><div class="table-wrap"><table><thead><tr><th>Code</th><th>Établissement</th><th>Commune</th><th>Niveau</th><th>Responsable</th><th>État</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $isActive = (int) $r['active'] === 1;
        echo '<tr>'
            . '<td data-label="Code"><b>'.e($r['code']).'</b></td>'
            . '<td data-label="Établissement">'.e($r['name']).'</td>'
            . '<td data-label="Commune">'.e($r['commune']).'</td>'
            . '<td data-label="Niveau">'.e($r['level']).'</td>'
            . '<td data-label="Responsable">'.e($r['director']).'</td>'
            . '<td data-label="État"><span class="pill '.($isActive ? 'success' : 'danger').'">'.($isActive ? 'Actif' : 'Inactif').'</span></td>'
            . '<td data-label="" class="actions">';
        if ($write) {
            if ($isActive) {
                echo '<a href="'.url('schools', ['edit' => $r['id']]).'">'.svg_icon('edit').' Modifier</a>';
                echo '<form method="post" class="inline" data-confirm="Désactiver cet établissement ? Vous pourrez le réactiver depuis l’onglet Inactifs." data-confirm-title="Désactivation">'.csrf_field().'<input type="hidden" name="id" value="'.$r['id'].'"><button type="submit" name="delete_school" class="link-danger">'.svg_icon('trash').' Désactiver</button></form>';
            } else {
                echo '<a href="'.url('schools', ['edit' => $r['id']]).'">'.svg_icon('edit').' Modifier</a>';
                echo '<form method="post" class="inline" data-confirm="Réactiver cet établissement ?" data-confirm-title="Réactivation">'.csrf_field().'<input type="hidden" name="id" value="'.$r['id'].'"><button type="submit" name="restore_school" class="link-restore">'.svg_icon('check').' Réactiver</button></form>';
            }
        } else {
            echo '—';
        }
        echo '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="7" class="empty">Aucun établissement '.($showInactive ? 'inactif' : 'actif').'.</td></tr>';
    echo '</tbody></table></div></section>';
}
/* ================================================================== */
/* KITS                                                                */
/* ================================================================== */
elseif ($p === 'kits') {
    $edit = null;
    if (isset($_GET['edit'])) {
        $q = $pdo->prepare('SELECT * FROM kits WHERE id=?');
        $q->execute([(int) $_GET['edit']]);
        $edit = $q->fetch();
    }

    $showInactive = !empty($_GET['inactive']);
    $whereActive  = $showInactive ? 'WHERE active=0' : 'WHERE active=1';
    $rows = $pdo->query("SELECT * FROM kits $whereActive ORDER BY name")->fetchAll();

    $totalActive   = (int) $pdo->query('SELECT COUNT(*) FROM kits WHERE active=1')->fetchColumn();
    $totalInactive = (int) $pdo->query('SELECT COUNT(*) FROM kits WHERE active=0')->fetchColumn();

    echo '<div class="page-actions"><div><h3>Catalogue des kits scolaires</h3><p>Référentiel des articles suivis par le système.</p></div>'.($write ? '<a class="btn primary" href="'.url('kits', ['new' => 1]).'">'.svg_icon('plus').' Nouveau type de kit</a>' : '').'</div>';

    echo '<div class="segmented" role="tablist" style="margin-bottom:1rem;display:inline-flex;gap:.25rem;padding:.25rem;background:var(--surface-alt);border-radius:999px;">';
    echo '<a class="segmented-item'.($showInactive ? '' : ' active').'" href="'.url('kits').'">Actifs <span class="segmented-count">'.$totalActive.'</span></a>';
    echo '<a class="segmented-item'.($showInactive ? ' active' : '').'" href="'.url('kits', ['inactive' => 1]).'">Inactifs <span class="segmented-count">'.$totalInactive.'</span></a>';
    echo '</div>';

    if ($write && (isset($_GET['new']) || $edit)) {
        echo '<section class="panel form-panel"><div class="panel-head"><h3>'.($edit ? 'Modifier le kit' : 'Ajouter un type de kit').'</h3><a class="text-link" href="'.url('kits').'">Fermer</a></div><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<input type="hidden" name="id" value="'.e($edit['id'] ?? '').'">';
        foreach (['reference' => 'Référence', 'name' => 'Désignation', 'unit' => 'Unité', 'min_quantity' => 'Seuil minimal'] as $key => $label) {
            $value = e($edit[$key] ?? ($key === 'unit' ? 'kit' : ($key === 'min_quantity' ? '5' : '')));
            $extra = $key === 'min_quantity' ? 'type="number" min="0"' : '';
            $req   = in_array($key, ['reference', 'name']) ? 'required' : '';
            echo '<label>'.e($label).'<input name="'.e($key).'" value="'.$value.'" '.$req.' '.$extra.'></label>';
        }
        echo '<label class="wide">Description<textarea name="description">'.e($edit['description'] ?? '').'</textarea></label><label class="wide">Photo du kit (JPG, PNG ou WebP · 2 Mo maximum)<input type="file" name="kit_image" accept="image/jpeg,image/png,image/webp"></label><div class="form-actions"><button class="btn primary" name="save_kit">Enregistrer</button></div></form></section>';
    }

    echo '<section class="panel"><div class="table-wrap"><table><thead><tr><th>Référence</th><th>Désignation</th><th>Stock disponible</th><th>Seuil minimal</th><th>État</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $isActive = (int) $r['active'] === 1;
        $low = $r['stock_quantity'] <= $r['min_quantity'];
        $thumb = !empty($r['image_path']) ? '<img class="kit-thumb" src="'.e($r['image_path']).'" alt="">' : '<span class="kit-thumb-placeholder">'.svg_icon('image').'</span>';
        echo '<tr>'
            . '<td data-label="Référence"><b>'.e($r['reference']).'</b></td>'
            . '<td data-label="Désignation" class="cell-with-thumb">'.$thumb.' '.e($r['name']).'</td>'
            . '<td data-label="Stock disponible"><b>'.money_qty((int) $r['stock_quantity']).'</b> '.e($r['unit']).'</td>'
            . '<td data-label="Seuil minimal">'.money_qty((int) $r['min_quantity']).'</td>'
            . '<td data-label="État"><span class="pill '.($isActive ? ($low ? 'danger' : 'success') : 'danger').'">'.($isActive ? ($low ? 'Stock faible' : 'Disponible') : 'Inactif').'</span></td>'
            . '<td data-label="" class="actions">'
            . '<a href="'.url('kit_detail', ['id' => $r['id']]).'">'.svg_icon('eye').' Voir</a>';
        if ($write) {
            if ($isActive) {
                echo '<a href="'.url('kits', ['edit' => $r['id']]).'">'.svg_icon('edit').' Modifier</a>';
                echo '<form method="post" class="inline" data-confirm="Désactiver ce kit ? Vous pourrez le réactiver depuis l’onglet Inactifs." data-confirm-title="Désactivation">'.csrf_field().'<input type="hidden" name="id" value="'.$r['id'].'"><button type="submit" name="delete_kit" class="link-danger">'.svg_icon('trash').' Désactiver</button></form>';
            } else {
                echo '<a href="'.url('kits', ['edit' => $r['id']]).'">'.svg_icon('edit').' Modifier</a>';
                echo '<form method="post" class="inline" data-confirm="Réactiver ce kit ?" data-confirm-title="Réactivation">'.csrf_field().'<input type="hidden" name="id" value="'.$r['id'].'"><button type="submit" name="restore_kit" class="link-restore">'.svg_icon('check').' Réactiver</button></form>';
            }
        }
        echo '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="6" class="empty">Aucun kit '.($showInactive ? 'inactif' : 'actif').'.</td></tr>';
    echo '</tbody></table></div></section>';
}

/* ================================================================== */
/* DÉTAIL KIT                                                          */
/* ================================================================== */
elseif ($p === 'kit_detail') {
    $id = (int) ($_GET['id'] ?? 0);
    $q = $pdo->prepare('SELECT * FROM kits WHERE id=?');
    $q->execute([$id]);
    $kit = $q->fetch();

    if (!$kit) {
        echo '<div class="alert error">'.svg_icon('alert').' Kit introuvable.</div>';
    } else {
        $movements = $pdo->prepare('SELECT m.*,u.name agent FROM stock_movements m JOIN users u ON u.id=m.user_id WHERE m.kit_id=? ORDER BY m.id DESC LIMIT 20');
        $movements->execute([$id]);
        $movements = $movements->fetchAll();

        $dists = $pdo->prepare('SELECT d.reference,d.distribution_date,s.name school,di.quantity FROM distribution_items di JOIN distributions d ON d.id=di.distribution_id JOIN schools s ON s.id=d.school_id WHERE di.kit_id=? ORDER BY d.id DESC LIMIT 20');
        $dists->execute([$id]);
        $dists = $dists->fetchAll();

        $low = $kit['stock_quantity'] <= $kit['min_quantity'];

        echo '<section class="panel"><div class="panel-head"><div><h3>'.e($kit['name']).'</h3><p>'.e($kit['reference']).' · '.e($kit['unit']).'</p></div><a class="text-link" href="'.url('kits').'">'.svg_icon('arrow-left').' Retour</a></div>';
        echo '<div style="padding:1.25rem;">';
        if (!empty($kit['image_path'])) {
            echo '<div style="margin-bottom:1rem;"><img src="'.e($kit['image_path']).'" alt="" style="max-width:240px;border-radius:12px;border:1px solid var(--border);"></div>';
        }
        echo '<div class="stats-grid compact">';
        echo '<article class="stat-card"><div class="stat-content"><small>Stock actuel</small><strong>'.money_qty((int)$kit['stock_quantity']).'</strong></div></article>';
        echo '<article class="stat-card"><div class="stat-content"><small>Seuil minimal</small><strong>'.money_qty((int)$kit['min_quantity']).'</strong></div></article>';
        echo '<article class="stat-card"><div class="stat-content"><small>État</small><strong><span class="pill '.($low ? 'danger' : 'success').'">'.($low ? 'Stock faible' : 'Disponible').'</span></strong></div></article>';
        echo '</div>';
        if (!empty($kit['description'])) {
            echo '<p><b>Description :</b> '.e($kit['description']).'</p>';
        }
        echo '<p style="display:flex;gap:.5rem;flex-wrap:wrap;">';
        if ($write) {
            echo '<a class="btn primary" href="'.url('kits', ['edit' => $id]).'">'.svg_icon('edit').' Modifier ce kit</a>';
        }
        echo '<a class="btn secondary" href="'.url('stock').'">'.svg_icon('stock').' Mouvements de stock</a>';
        echo '</p>';
        echo '</div></section>';

        echo '<div class="two-col">';
        echo '<section class="panel"><div class="panel-head"><h3>Derniers mouvements</h3></div>';
        foreach ($movements as $m) {
            echo '<div class="low-item"><div><b>'.e($m['movement_date']).' · '.e($m['agent']).'</b><small>'.e($m['reference'] ?: '—').' · '.e($m['note'] ?: '').'</small></div><span class="pill '.($m['movement_type'] === 'ENTREE' ? 'success' : 'warning').'">'.e($m['movement_type']).' '.money_qty((int)$m['quantity']).'</span></div>';
        }
        if (!$movements) echo '<p class="empty">Aucun mouvement enregistré.</p>';
        echo '</section>';

        echo '<section class="panel"><div class="panel-head"><h3>Dernières distributions</h3></div>';
        foreach ($dists as $d) {
            echo '<div class="low-item"><div><b>'.e($d['reference']).'</b><small>'.e($d['distribution_date']).' · '.e($d['school']).'</small></div><span class="pill info">'.money_qty((int)$d['quantity']).'</span></div>';
        }
        if (!$dists) echo '<p class="empty">Aucune distribution pour ce kit.</p>';
        echo '</section>';
        echo '</div>';
    }
}

/* ================================================================== */
/* STOCK                                                               */
/* ================================================================== */
elseif ($p === 'stock') {
    $kits = $pdo->query('SELECT id,reference,name,stock_quantity FROM kits WHERE active=1 ORDER BY name')->fetchAll();
    $rows = $pdo->query('SELECT m.*,k.name kit,u.name agent FROM stock_movements m JOIN kits k ON k.id=m.kit_id JOIN users u ON u.id=m.user_id ORDER BY m.id DESC LIMIT 100')->fetchAll();

    echo '<div class="page-actions"><div><h3>Journal des mouvements</h3><p>Historique des entrées et sorties de stock.</p></div></div>';

    if ($write) {
        echo '<section class="panel form-panel"><div class="panel-head"><h3>Enregistrer une entrée de stock</h3></div><form method="post" class="form-grid">'.csrf_field().'<label class="wide">Type de kit<select name="kit_id" required><option value="">Choisir un kit</option>';
        foreach ($kits as $k) {
            echo '<option value="'.$k['id'].'">'.e($k['reference'].' — '.$k['name'].' (stock : '.$k['stock_quantity'].')').'</option>';
        }
        echo '</select></label><label>Quantité reçue<input type="number" name="quantity" min="1" required></label><label>Date de réception<input type="date" name="movement_date" value="'.date('Y-m-d').'" max="'.date('Y-m-d').'" required></label><label>Référence du document<input name="reference" placeholder="Bon de livraison, bordereau…"></label><label>Observation<input name="note"></label><div class="form-actions"><button class="btn primary" name="stock_entry">Valider l’entrée</button></div></form></section>';
    }

    echo '<section class="panel"><div class="panel-head"><div><h3>Historique du stock</h3><p>100 derniers mouvements</p></div></div><div class="table-wrap"><table><thead><tr><th>Date</th><th>Kit</th><th>Type</th><th>Quantité</th><th>Référence</th><th>Agent</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td data-label="Date">'.e($r['movement_date']).'</td><td data-label="Kit">'.e($r['kit']).'</td><td data-label="Type"><span class="pill '.($r['movement_type'] === 'ENTREE' ? 'success' : 'warning').'">'.e($r['movement_type']).'</span></td><td data-label="Quantité">'.money_qty((int) $r['quantity']).'</td><td data-label="Référence">'.e($r['reference']).'</td><td data-label="Agent">'.e($r['agent']).'</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="6" class="empty">Aucun mouvement enregistré.</td></tr>';
    echo '</tbody></table></div></section>';
}

/* ================================================================== */
/* DISTRIBUTIONS                                                       */
/* ================================================================== */
elseif ($p === 'distributions') {
    $schools = $pdo->query('SELECT id,code,name FROM schools WHERE active=1 ORDER BY name')->fetchAll();
    $kits    = $pdo->query('SELECT id,reference,name,stock_quantity FROM kits WHERE active=1 ORDER BY name')->fetchAll();
    $rows    = $pdo->query('SELECT d.*,s.name school,u.name agent,(SELECT SUM(quantity) FROM distribution_items WHERE distribution_id=d.id) total FROM distributions d JOIN schools s ON s.id=d.school_id JOIN users u ON u.id=d.created_by ORDER BY d.id DESC LIMIT 100')->fetchAll();

    echo '<div class="page-actions"><div><h3>Registre des distributions</h3><p>Sorties de kits par établissement bénéficiaire.</p></div>'.($write ? '<a class="btn primary" href="'.url('distributions', ['new' => 1]).'">'.svg_icon('plus').' Nouvelle distribution</a>' : '').'</div>';

    if ($write && isset($_GET['new'])) {
        echo '<section class="panel form-panel"><div class="panel-head"><h3>Enregistrer une distribution</h3><a class="text-link" href="'.url('distributions').'">Fermer</a></div><form method="post">'.csrf_field().'<div class="form-grid"><label class="wide">Établissement bénéficiaire<select name="school_id" required><option value="">Sélectionner</option>';
        foreach ($schools as $s) {
            echo '<option value="'.$s['id'].'">'.e($s['code'].' — '.$s['name']).'</option>';
        }
        echo '</select></label><label>Date de distribution<input type="date" name="distribution_date" value="'.date('Y-m-d').'" max="'.date('Y-m-d').'" required></label><label>Observation<input name="note"></label></div><h4 class="subheading">Kits à distribuer</h4><div class="kit-picker">';
        foreach ($kits as $k) {
            echo '<label class="kit-line"><span><b>'.e($k['name']).'</b><small>'.e($k['reference']).' · Stock : '.money_qty((int) $k['stock_quantity']).'</small></span><input type="number" name="items['.$k['id'].']" min="0" max="'.(int) $k['stock_quantity'].'" value="0" aria-label="Quantité '.e($k['name']).'"></label>';
        }
        echo '</div><div class="form-actions"><button class="btn primary" name="save_distribution">Enregistrer la distribution</button></div></form></section>';
    }

    echo '<section class="panel"><div class="table-wrap"><table><thead><tr><th>Référence</th><th>Date</th><th>Établissement</th><th>Quantité totale</th><th>Enregistré par</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td data-label="Référence"><b>'.e($r['reference']).'</b></td><td data-label="Date">'.e($r['distribution_date']).($r['distribution_date'] > date('Y-m-d') ? ' <span class="pill warning">Date future</span>' : '').'</td><td data-label="Établissement">'.e($r['school']).'</td><td data-label="Quantité totale">'.money_qty((int) $r['total']).'</td><td data-label="Enregistré par">'.e($r['agent']).'</td><td data-label="" class="actions"><a href="'.url('distribution_detail', ['id' => $r['id']]).'">'.svg_icon('arrow-right').' Détails</a></td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="6" class="empty">Aucune distribution enregistrée.</td></tr>';
    echo '</tbody></table></div></section>';
}

/* ================================================================== */
/* DÉTAIL DISTRIBUTION                                                 */
/* ================================================================== */
elseif ($p === 'distribution_detail') {
    $id = (int) ($_GET['id'] ?? 0);
    $q  = $pdo->prepare('SELECT d.*,s.name school,s.code,u.name agent FROM distributions d JOIN schools s ON s.id=d.school_id JOIN users u ON u.id=d.created_by WHERE d.id=?');
    $q->execute([$id]);
    $d = $q->fetch();

    if (!$d) {
        echo '<div class="alert error">'.svg_icon('alert').' Distribution introuvable.</div>';
    } else {
        $q = $pdo->prepare('SELECT k.reference,k.name,di.quantity FROM distribution_items di JOIN kits k ON k.id=di.kit_id WHERE di.distribution_id=?');
        $q->execute([$id]);
        echo '<section class="panel"><div class="panel-head"><div><h3>'.e($d['reference']).'</h3><p>'.e($d['school']).' · '.e($d['distribution_date']).'</p></div><a class="text-link" href="'.url('distributions').'">'.svg_icon('arrow-left').' Retour</a></div>';
        echo '<div style="padding:1rem 1.25rem;"><p><b>Agent :</b> '.e($d['agent']).'</p>';
        echo '<p style="display:flex;gap:.5rem;flex-wrap:wrap;">'
           . '<a class="btn primary" href="'.url('distribution_print', ['id' => $id]).'">'.svg_icon('print').' Générer la fiche / PDF</a>'
           . '<a class="btn secondary" href="'.url('qr', ['id' => $id]).'" target="_blank">'.svg_icon('qr').' QR Code</a>'
           . '</p></div>';
        echo '<div class="table-wrap"><table><thead><tr><th>Référence</th><th>Kit</th><th>Quantité</th></tr></thead><tbody>';
        foreach ($q as $r) {
            echo '<tr><td data-label="Référence">'.e($r['reference']).'</td><td data-label="Kit">'.e($r['name']).'</td><td data-label="Quantité">'.money_qty((int) $r['quantity']).'</td></tr>';
        }
        echo '</tbody></table></div>';
        if (!empty($d['note'])) {
            echo '<p style="padding:1rem 1.25rem;">'.e($d['note']).'</p>';
        }
        echo '</section>';
    }
}

/* ================================================================== */
/* IMPRESSION DISTRIBUTION                                             */
/* ================================================================== */
elseif ($p === 'distribution_print') {
    $id = (int) ($_GET['id'] ?? 0);
    $q  = $pdo->prepare('SELECT d.*,s.name school,s.code,s.commune,s.address,u.name agent FROM distributions d JOIN schools s ON s.id=d.school_id JOIN users u ON u.id=d.created_by WHERE d.id=?');
    $q->execute([$id]);
    $d = $q->fetch();
    if (!$d) {
        echo '<div class="alert error">'.svg_icon('alert').' Document introuvable.</div>';
    } else {
        $q = $pdo->prepare('SELECT k.reference,k.name,k.unit,di.quantity FROM distribution_items di JOIN kits k ON k.id=di.kit_id WHERE di.distribution_id=?');
        $q->execute([$id]);
        $qrPayload = 'CISCO|'.$d['reference'].'|'.$d['school'].'|'.$d['distribution_date'];
        $qrUrl     = 'https://api.qrserver.com/v1/create-qr-code/?size=120x120&data='.urlencode($qrPayload);
        echo '<div class="print-toolbar"><a class="btn secondary" href="'.url('distribution_detail', ['id' => $id]).'">'.svg_icon('arrow-left').' Retour</a><button class="btn primary" onclick="window.print()">'.svg_icon('print').' Imprimer / Enregistrer en PDF</button></div>';
        echo '<article class="document-sheet">';
        echo '<header class="document-header"><b>CIRCONSCRIPTION SCOLAIRE</b><h1>FICHE DE DISTRIBUTION DE KITS SCOLAIRES</h1><p>Midongy-Atsimo</p></header>';
        echo '<div style="text-align:center;margin-bottom:1rem;"><img src="'.htmlspecialchars($qrUrl).'" alt="QR" style="width:120px;height:120px;"></div>';
        echo '<div class="document-meta"><p><b>Référence :</b> '.e($d['reference']).'</p><p><b>Date :</b> '.e($d['distribution_date']).'</p><p><b>Établissement bénéficiaire :</b> '.e($d['school']).' ('.e($d['code']).')</p><p><b>Commune :</b> '.e($d['commune']).'</p><p><b>Agent responsable :</b> '.e($d['agent']).'</p></div>';
        echo '<table><thead><tr><th>Référence</th><th>Désignation du kit</th><th>Quantité</th><th>Unité</th></tr></thead><tbody>';
        $total = 0;
        foreach ($q as $r) {
            $total += (int) $r['quantity'];
            echo '<tr><td data-label="Référence">'.e($r['reference']).'</td><td data-label="Désignation">'.e($r['name']).'</td><td data-label="Quantité">'.money_qty((int) $r['quantity']).'</td><td data-label="Unité">'.e($r['unit']).'</td></tr>';
        }
        echo '<tr><th colspan="2">TOTAL</th><th>'.money_qty($total).'</th><th></th></tr></tbody></table>';
        echo '<p><b>Observation :</b> '.e($d['note']).'</p>';
        echo '<div class="signature-grid"><div>Le responsable de l’établissement<br><br>Nom, date et signature</div><div>Le représentant de la CISCO<br><br>Nom, date et signature</div></div>';
        echo '<footer>Document généré par CISCO Kit Web · '.date('d/m/Y H:i').'</footer></article>';
    }
}

/* ================================================================== */
/* RAPPORTS                                                            */
/* ================================================================== */
elseif ($p === 'reports') {
    $from = $_GET['from'] ?? date('Y-01-01');
    $to = $_GET['to'] ?? date('Y-m-d');
    if (!cisco_valid_operation_date($from) || !cisco_valid_operation_date($to) || $from > $to) {
        $from = date('Y-01-01');
        $to = date('Y-m-d');
        flash('error', 'Période invalide. Les rapports affichent la période du début de l’année à aujourd’hui.');
    }
    $q = $pdo->prepare('SELECT COUNT(DISTINCT d.id) n,COALESCE(SUM(di.quantity),0) qty,COUNT(DISTINCT d.school_id) schools FROM distributions d INNER JOIN distribution_items di ON di.distribution_id=d.id WHERE d.distribution_date BETWEEN ? AND ?');
    $q->execute([$from, $to]);
    $sum = $q->fetch();
    $q = $pdo->prepare('SELECT s.name school,SUM(di.quantity) qty,COUNT(DISTINCT d.id) operations FROM distributions d JOIN schools s ON s.id=d.school_id JOIN distribution_items di ON di.distribution_id=d.id WHERE d.distribution_date BETWEEN ? AND ? GROUP BY s.id,s.name ORDER BY qty DESC');
    $q->execute([$from, $to]);
    $bySchool = $q->fetchAll();
    $q = $pdo->prepare('SELECT k.name kit,SUM(di.quantity) qty FROM distributions d JOIN distribution_items di ON di.distribution_id=d.id JOIN kits k ON k.id=di.kit_id WHERE d.distribution_date BETWEEN ? AND ? GROUP BY k.id,k.name ORDER BY qty DESC');
    $q->execute([$from, $to]);
    $byKit = $q->fetchAll();

    echo '<section class="panel form-panel"><div class="panel-head"><div><h3>Filtrer la période</h3><p>Les indicateurs sont calculés à partir des distributions enregistrées.</p></div></div><form class="filter-row" method="get"><input type="hidden" name="p" value="reports"><label>Du<input type="date" name="from" value="'.e($from).'"></label><label>Au<input type="date" name="to" value="'.e($to).'"></label><button class="btn primary">Appliquer</button><a class="btn secondary" href="'.url('export', ['from' => $from, 'to' => $to]).'">'.svg_icon('download').' Exporter CSV</a></form></section>';
    echo '<div class="stats-grid compact"><article class="stat-card"><div class="stat-content"><small>Opérations</small><strong>'.money_qty((int) $sum['n']).'</strong></div></article><article class="stat-card"><div class="stat-content"><small>Kits distribués</small><strong>'.money_qty((int) $sum['qty']).'</strong></div></article><article class="stat-card"><div class="stat-content"><small>Établissements servis</small><strong>'.money_qty((int) $sum['schools']).'</strong></div></article></div>';
    echo '<div class="two-col"><section class="panel"><div class="panel-head"><h3>Distributions par établissement</h3></div><div class="table-wrap"><table><thead><tr><th>Établissement</th><th>Opérations</th><th>Quantité</th></tr></thead><tbody>';
    foreach ($bySchool as $r) {
        echo '<tr><td data-label="Établissement">'.e($r['school']).'</td><td data-label="Opérations">'.money_qty((int) $r['operations']).'</td><td data-label="Quantité">'.money_qty((int) $r['qty']).'</td></tr>';
    }
    if (!$bySchool) echo '<tr><td colspan="3" class="empty">Aucune donnée sur cette période.</td></tr>';
    echo '</tbody></table></div></section><section class="panel"><div class="panel-head"><h3>Distributions par type de kit</h3></div><div class="table-wrap"><table><thead><tr><th>Type de kit</th><th>Quantité</th></tr></thead><tbody>';
    foreach ($byKit as $r) {
        echo '<tr><td data-label="Type de kit">'.e($r['kit']).'</td><td data-label="Quantité">'.money_qty((int) $r['qty']).'</td></tr>';
    }
    if (!$byKit) echo '<tr><td colspan="2" class="empty">Aucune donnée sur cette période.</td></tr>';
    echo '</tbody></table></div></section></div>';
}

/* ================================================================== */
/* PROFIL                                                              */
/* ================================================================== */
elseif ($p === 'profile') {
    $q = $pdo->prepare('SELECT name,username,email,avatar_path,theme FROM users WHERE id=?');
    $q->execute([user()['id']]);
    $me = $q->fetch();
    echo '<section class="panel form-panel"><div class="panel-head"><div><h3>Mon profil</h3><p>Gérez vos informations personnelles et votre photo.</p></div></div><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<div class="profile-preview">'.user_avatar(array_merge(user(), $me)).'<span>Photo actuelle</span></div><label>Nom complet<input name="name" value="'.e($me['name']).'" required></label><label>Adresse e-mail<input type="email" name="email" value="'.e($me['email']).'"></label><label class="wide">Photo de profil (JPG, PNG ou WebP · 2 Mo maximum)<input type="file" name="avatar" accept="image/jpeg,image/png,image/webp"></label><div class="wide password-change"><h4>Changer le mot de passe (facultatif)</h4><div class="form-grid inner"><label>Mot de passe actuel
        <div class="pw-wrap">
            <input type="password" name="current_password" id="prof-pw0" autocomplete="current-password">
            <button type="button" class="pw-toggle" data-pw-toggle="prof-pw0" aria-label="Afficher">'.svg_icon('eye').'</button>
        </div></label><label>Nouveau mot de passe
        <div class="pw-wrap">
            <input type="password" name="new_password" id="prof-pw1" minlength="10" autocomplete="new-password">
            <button type="button" class="pw-toggle" data-pw-toggle="prof-pw1" aria-label="Afficher">'.svg_icon('eye').'</button>
        </div></label></div></div><div class="form-actions"><button class="btn primary" name="save_profile">'.svg_icon('check').' Enregistrer mon profil</button></div></form></section>';
}

/* ================================================================== */
/* NOTIFICATIONS                                                       */
/* ================================================================== */
elseif ($p === 'notifications') {
    $q = $pdo->prepare('SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100');
    $q->execute([user()['id']]);
    $items = $q->fetchAll();
    echo '<section class="panel"><div class="panel-head"><div><h3>Centre de notifications</h3><p>Alertes de stock et événements de gestion.</p></div><form method="post">'.csrf_field().'<button class="btn secondary" name="mark_all">'.svg_icon('check').' Tout marquer comme lu</button></form></div><div class="notification-list">';
    foreach ($items as $it) {
        echo '<article class="notification-item '.($it['is_read'] ? '' : 'unread').'"><div class="notification-dot"></div><div class="notification-body"><b>'.e($it['title']).'</b><p>'.e($it['message']).'</p><small>'.e($it['created_at']).'</small>'.($it['link'] ? '<a href="'.e($it['link']).'">'.svg_icon('arrow-right').' Consulter</a>' : '').'</div>'.($it['is_read'] ? '' : '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$it['id'].'"><button class="btn secondary" name="mark_read">Marquer lu</button></form>').'</article>';
    }
    if (!$items) echo '<p class="empty">Aucune notification pour le moment.</p>';
    echo '</div></section>';
}

/* ================================================================== */
/* ASSISTANT (CISCO Intelligence)                                      */
/* ================================================================== */
elseif ($p === 'assistant') {
    $low   = $pdo->query('SELECT name,stock_quantity,min_quantity FROM kits WHERE active=1 AND stock_quantity<=min_quantity ORDER BY stock_quantity')->fetchAll();
    $tot   = (int) $pdo->query('SELECT COALESCE(SUM(stock_quantity),0) FROM kits WHERE active=1')->fetchColumn();
    $month = (int) $pdo->query("SELECT COALESCE(SUM(quantity),0) FROM distribution_items di JOIN distributions d ON d.id=di.distribution_id WHERE YEAR(d.distribution_date)=YEAR(CURDATE()) AND MONTH(d.distribution_date)=MONTH(CURDATE()) AND d.distribution_date<=CURDATE()")->fetchColumn();
    echo '<div class="page-header"><div><p class="eyebrow">Aide à la décision</p><h1>CISCO Intelligence</h1><p class="muted">Une première analyse locale de vos données. Aucun envoi vers un service externe.</p></div></div>';
    echo '<div class="stats-grid compact"><article class="stat-card"><div class="stat-content"><small>Stock total disponible</small><strong>'.money_qty($tot).'</strong></div></article><article class="stat-card"><div class="stat-content"><small>Kits distribués ce mois</small><strong>'.money_qty($month).'</strong></div></article><article class="stat-card"><div class="stat-content"><small>Références sous seuil</small><strong>'.count($low).'</strong></div></article></div>';
    echo '<section class="panel"><div class="panel-head"><div><h3>Diagnostic automatique</h3><p>Constats calculés directement depuis la base CISCO Kit Web.</p></div><span class="pill success">Analyse locale</span></div><div class="insight-list">';
    if ($low) {
        foreach ($low as $k) {
            echo '<div class="insight warning"><b>'.svg_icon('alert').' Stock à surveiller : '.e($k['name']).'</b><p>Stock actuel : '.money_qty((int) $k['stock_quantity']).' ; seuil minimal : '.money_qty((int) $k['min_quantity']).'. Vérifiez les besoins et les prochaines réceptions.</p></div>';
        }
    } else {
        echo '<div class="insight"><b>'.svg_icon('check').' Aucune alerte de seuil actuellement.</b><p>Tous les types de kits actifs disposent d’un stock supérieur à leur seuil minimal.</p></div>';
    }
    echo '<div class="insight"><b>'.svg_icon('info').' Conseil de gestion</b><p>Enregistrez chaque réception avant les distributions et vérifiez régulièrement les mouvements et les justificatifs afin de préserver la traçabilité.</p></div></div><div class="panel-footnote">Le module IA externe est désactivé par défaut. Cette page fournit des indicateurs déterministes, pas des réponses générées par un modèle d’intelligence artificielle. Une connexion à un fournisseur IA pourra être configurée ultérieurement.</div></section>';
}

/* ================================================================== */
/* UTILISATEURS (admin)                                                */
/* ================================================================== */
elseif ($p === 'users' && user()['role'] === 'admin') {
    $rows = $pdo->query('SELECT id,name,username,role,active,created_at FROM users ORDER BY name')->fetchAll();
    $edit = null;
    if (isset($_GET['edit'])) {
        $q = $pdo->prepare('SELECT * FROM users WHERE id=?');
        $q->execute([(int) $_GET['edit']]);
        $edit = $q->fetch();
    }
    echo '<div class="page-actions"><div><h3>Comptes et habilitations</h3><p>Gestion des accès selon les responsabilités.</p></div><a class="btn primary" href="'.url('users', ['new' => 1]).'">'.svg_icon('plus').' Nouvel utilisateur</a></div>';
    if (isset($_GET['new']) || $edit) {
        echo '<section class="panel form-panel"><div class="panel-head"><h3>'.($edit ? 'Modifier le compte' : 'Créer un compte').'</h3><a class="text-link" href="'.url('users').'">Fermer</a></div><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="id" value="'.e($edit['id'] ?? '').'">';
        foreach (['name' => 'Nom complet', 'username' => 'Identifiant'] as $k => $l) {
            echo '<label>'.e($l).'<input name="'.$k.'" value="'.e($edit[$k] ?? '').'" required></label>';
        }
        $currentRole = $edit['role'] ?? 'gestionnaire';
        echo '<label>Rôle<select name="role"><option value="admin" '.($currentRole === 'admin' ? 'selected' : '').'>Administrateur</option><option value="gestionnaire" '.($currentRole === 'gestionnaire' ? 'selected' : '').'>Gestionnaire</option><option value="consultation" '.($currentRole === 'consultation' ? 'selected' : '').'>Consultation</option></select></label><label>Mot de passe '.($edit ? '(laisser vide pour conserver)' : '').'
        <div class="pw-wrap">
            <input type="password" name="password" id="user-pw" '.($edit ? '' : 'required').' minlength="10">
            <button type="button" class="pw-toggle" data-pw-toggle="user-pw" aria-label="Afficher">'.svg_icon('eye').'</button>
        </div></label><div class="form-actions"><button class="btn primary" name="save_user">Enregistrer</button></div></form></section>';
    }
    echo '<section class="panel"><div class="table-wrap"><table><thead><tr><th>Nom</th><th>Identifiant</th><th>Rôle</th><th>État</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $isSelf   = (int) $r['id'] === (int) user()['id'];
        $isActive = (int) $r['active'] === 1;
        echo '<tr>';
        echo '<td data-label="Nom">'.e($r['name']).($isSelf ? ' <span class="pill info" style="font-size:.65rem;">Vous</span>' : '').'</td>';
        echo '<td data-label="Identifiant">'.e($r['username']).'</td>';
        echo '<td data-label="Rôle">'.e($r['role']).'</td>';
        echo '<td data-label="État"><span class="pill '.($isActive ? 'success' : 'danger').'">'.($isActive ? 'Actif' : 'Inactif').'</span></td>';
        echo '<td data-label="" class="actions">';
        echo '<a href="'.url('users', ['edit' => $r['id']]).'">'.svg_icon('edit').' Modifier</a>';
        if (!$isSelf) {
            echo '<form method="post" class="inline" data-confirm="'.($isActive ? 'Désactiver ce compte ? L’utilisateur ne pourra plus se connecter.' : 'Réactiver ce compte ?').'" data-confirm-title="'.($isActive ? 'Désactivation' : 'Réactivation').'">'
                . csrf_field()
                . '<input type="hidden" name="id" value="'.$r['id'].'">'
                . '<button type="submit" name="toggle_user" class="'.($isActive ? 'link-danger' : 'link-restore').'">'
                . ($isActive ? svg_icon('trash').' Désactiver' : svg_icon('check').' Réactiver')
                . '</button></form>';
        } else {
            echo '<span class="muted tiny">—</span>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div></section>';
}

/* ================================================================== */
/* INVENTAIRE PHYSIQUE                                                 */
/* ================================================================== */
elseif ($p === 'inventory') {
    $kits = $pdo->query('SELECT id,reference,name,stock_quantity,min_quantity FROM kits WHERE active=1 ORDER BY name')->fetchAll();
    $invs = $pdo->query('SELECT i.*,u.name agent,(SELECT COUNT(*) FROM inventory_items WHERE inventory_id=i.id) nb FROM inventories i JOIN users u ON u.id=i.created_by ORDER BY i.id DESC LIMIT 30')->fetchAll();

    echo '<div class="page-actions"><div><h3>Inventaire physique</h3><p>Comparez les quantités constatées avec les stocks théoriques.</p></div></div>';

    if ($write) {
        echo '<section class="panel form-panel"><div class="panel-head"><h3>Nouvel inventaire</h3></div><form method="post">'.csrf_field();
        echo '<div class="form-grid"><label>Date<input type="date" name="inventory_date" value="'.date('Y-m-d').'" max="'.date('Y-m-d').'" required></label><label class="wide">Observation<input name="note" placeholder="Inventaire trimestriel, contrôle inopiné…"></label></div>';
        echo '<h4 class="subheading">Quantités physiques constatées</h4>';
        echo '<p class="muted" style="font-size:.85rem;margin:0 0 .75rem;">Laissez vide les kits non comptés. Saisissez <b>0</b> pour un kit compté à zéro. Le champ vide n\'est pas un zéro.</p>';
        echo '<div class="kit-picker">';
        foreach ($kits as $k) {
            echo '<label class="kit-line"><span><b>'.e($k['name']).'</b><small>'.e($k['reference']).' · théorique : '.money_qty((int) $k['stock_quantity']).'</small></span><input type="number" min="0" name="physical['.$k['id'].']" placeholder="Saisir la quantité comptée" inputmode="numeric"></label>';
        }
        echo '</div><div class="form-actions"><button class="btn primary" name="save_inventory">'.svg_icon('check').' Valider l’inventaire</button></div></form></section>';
    }

    echo '<section class="panel"><div class="panel-head"><div><h3>Historique des inventaires</h3></div></div><div class="table-wrap"><table><thead><tr><th>Référence</th><th>Date</th><th>Lignes</th><th>Agent</th></tr></thead><tbody>';
    foreach ($invs as $r) {
        echo '<tr><td data-label="Référence"><b>'.e($r['reference']).'</b></td><td data-label="Date">'.e($r['inventory_date']).'</td><td data-label="Lignes">'.(int)$r['nb'].'</td><td data-label="Agent">'.e($r['agent']).'</td></tr>';
    }
    if (!$invs) echo '<tr><td colspan="4" class="empty">Aucun inventaire enregistré.</td></tr>';
    echo '</tbody></table></div></section>';
}

/* ================================================================== */
/* IMPORT CSV (admin)                                                  */
/* ================================================================== */
elseif ($p === 'import' && user()['role'] === 'admin') {
    echo '<div class="page-actions"><div><h3>Import CSV</h3><p>Importez plusieurs établissements ou kits à partir d’un fichier CSV (séparateur ; ou ,).</p></div></div>';
    echo '<div class="two-col">';
    echo '<section class="panel form-panel"><div class="panel-head"><h3>Importer des établissements</h3></div><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<label class="wide">Fichier CSV<input type="file" name="csv_file" accept=".csv,text/csv" required></label><p class="wide tiny muted">En-tête attendu : <code>code;name;commune;fokontany;level;director;phone;address</code></p><div class="form-actions"><button class="btn primary" name="import_schools">'.svg_icon('upload').' Importer</button></div></form></section>';
    echo '<section class="panel form-panel"><div class="panel-head"><h3>Importer des kits</h3></div><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<label class="wide">Fichier CSV<input type="file" name="csv_file" accept=".csv,text/csv" required></label><p class="wide tiny muted">En-tête attendu : <code>reference;name;description;unit;min_quantity</code></p><div class="form-actions"><button class="btn primary" name="import_kits">'.svg_icon('upload').' Importer</button></div></form></section>';
    echo '</div>';
}

/* ================================================================== */
/* SAUVEGARDE (admin)                                                  */
/* ================================================================== */
elseif ($p === 'backup' && user()['role'] === 'admin') {
    echo '<div class="page-actions"><div><h3>Sauvegarde & restauration</h3><p>Téléchargez une copie SQL ou restaurez une sauvegarde.</p></div></div>';
    echo '<div class="two-col">';
    echo '<section class="panel form-panel"><div class="panel-head"><h3>Télécharger une sauvegarde</h3></div><form method="post" class="form-grid">'.csrf_field().'<p class="wide muted">Un fichier SQL complet (structure + données) sera généré.</p><div class="form-actions"><button class="btn primary" name="do_backup" value="1">'.svg_icon('download').' Télécharger</button></div></form></section>';
    echo '<section class="panel form-panel"><div class="panel-head"><h3>Restaurer</h3></div><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<label class="wide">Fichier SQL<input type="file" name="sql_file" accept=".sql" required></label><div class="alert warning wide">'.svg_icon('alert').' La restauration écrase les données actuelles.</div><div class="form-actions"><button class="btn primary" name="restore" value="1" data-confirm="Confirmer l’écrasement des données actuelles par cette sauvegarde ?" data-confirm-title="Restauration">'.svg_icon('upload').' Restaurer</button></div></form></section>';
    echo '</div>';
}

/* ================================================================== */
/* HISTORIQUE CONNEXIONS (admin)                                       */
/* ================================================================== */
elseif ($p === 'logins' && user()['role'] === 'admin') {
    $rows = $pdo->query('SELECT * FROM login_history ORDER BY id DESC LIMIT 200')->fetchAll();
    echo '<div class="page-actions"><div><h3>Historique des connexions</h3><p>200 dernières tentatives (succès et échecs).</p></div></div>';
    echo '<section class="panel"><div class="table-wrap"><table><thead><tr><th>Date</th><th>Utilisateur</th><th>Identifiant</th><th>IP</th><th>Résultat</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr>';
        echo '<td data-label="Date">'.e($r['created_at']).'</td>';
        echo '<td data-label="Utilisateur">'.($r['user_id'] ? '#'.(int)$r['user_id'] : '—').'</td>';
        echo '<td data-label="Identifiant">'.e($r['username']).'</td>';
        echo '<td data-label="IP">'.e($r['ip_address']).'</td>';
        echo '<td data-label="Résultat"><span class="pill '.($r['success'] ? 'success' : 'danger').'">'.($r['success'] ? 'Succès' : 'Échec').'</span></td>';
        echo '</tr>';
    }
    if (!$rows) echo '<tr><td colspan="5" class="empty">Aucun enregistrement.</td></tr>';
    echo '</tbody></table></div></section>';
}

/* ================================================================== */
/* PAGE INCONNUE                                                       */
/* ================================================================== */
else {
    echo '<div class="alert error">'.svg_icon('alert').' Page introuvable ou accès non autorisé.</div>';
}
?>
            </section>

            <footer class="app-footer">
                LONOKY SAMBY HO SOA REKOMA
            </footer>
        </div>
    </div>
<?php endif; ?>

<script>
window.CISCO_SEARCH_URL = <?= json_encode(url('search_api')) ?>;
window.CISCO_NOTIF_API  = <?= json_encode(url('notifications_api')) ?>;
window.CISCO_CSRF       = <?= json_encode(csrf_token()) ?>;

/* --- Toggle mot de passe (œil) --- */
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-pw-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const target = document.getElementById(btn.getAttribute('data-pw-toggle'));
      if (!target) return;
      const isPw = target.type === 'password';
      target.type = isPw ? 'text' : 'password';
      btn.setAttribute('aria-label', isPw ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
    });
  });
});
</script>
<script src="assets/app.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  if (!window.DASHBOARD_DATA || typeof Chart === 'undefined') return;
  const d = window.DASHBOARD_DATA;
  const colors = ['#2563eb','#8b5cf6','#10b981','#f59e0b','#ef4444'];
  if (document.getElementById('chartMonthly')) {
    new Chart(document.getElementById('chartMonthly'), {
      type: 'line',
      data: { labels: d.monthly.map(x => x.mois), datasets: [{ label: 'Kits distribués', data: d.monthly.map(x => Number(x.qty)), borderColor: '#2563eb', backgroundColor: 'rgba(37,99,235,.15)', tension: .3, fill: true, pointRadius: 4 }] },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
    });
  }
  if (document.getElementById('chartSchool')) {
    new Chart(document.getElementById('chartSchool'), {
      type: 'bar',
      data: { labels: d.school.map(x => x.name), datasets: [{ data: d.school.map(x => Number(x.qty)), backgroundColor: colors, borderRadius: 6 }] },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
    });
  }
  if (document.getElementById('chartKit')) {
    new Chart(document.getElementById('chartKit'), {
      type: 'doughnut',
      data: { labels: d.kit.map(x => x.name), datasets: [{ data: d.kit.map(x => Number(x.qty)), backgroundColor: colors }] },
      options: { responsive: true, maintainAspectRatio: false }
    });
  }
});
</script>
</body>
</html>