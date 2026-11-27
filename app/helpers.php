<?php
declare(strict_types=1);

function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function url(string $page = 'dashboard', array $params = []): string { return 'index.php?' . http_build_query(['p' => $page] + $params); }
function redirect(string $page = 'dashboard', array $params = []): never { header('Location: ' . url($page, $params)); exit; }
function flash(string $type, string $message): void { $_SESSION['flash'] = ['type' => $type, 'message' => $message]; }
function get_flash(): ?array { $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f; }
function csrf_token(): string { if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(32)); return $_SESSION['_csrf']; }
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }
function verify_csrf(): void { if (!hash_equals($_SESSION['_csrf'] ?? '', $_POST['_csrf'] ?? '')) { http_response_code(419); exit('Session expirée ou formulaire invalide. Rechargez la page.'); } }
function user(): ?array { return $_SESSION['user'] ?? null; }
function require_auth(): void { if (!user()) redirect('login'); }
function require_role(array $roles): void { require_auth(); if (!in_array(user()['role'], $roles, true)) { http_response_code(403); require __DIR__ . '/../views/error_403.php'; exit; } }
function can_write(): bool { return user() && in_array(user()['role'], ['admin', 'gestionnaire'], true); }
function log_action(PDO $pdo, string $action, string $entity, ?int $id = null, string $details = ''): void {
    $s = $pdo->prepare('INSERT INTO audit_logs(user_id,action,entity,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)');
    $s->execute([user()['id'] ?? null, $action, $entity, $id, $details, $_SERVER['REMOTE_ADDR'] ?? null]);
}
function money_qty(int $n): string { return number_format($n, 0, ',', ' '); }
function page_title(string $p): string {
    return [
        'dashboard' => 'Tableau de bord', 'schools' => 'Établissements', 'kits' => 'Types de kits',
        'stock' => 'Mouvements de stock', 'distributions' => 'Distributions',
        'distribution_detail' => 'Détail distribution', 'distribution_print' => 'Fiche de distribution',
        'reports' => 'Rapports et statistiques', 'reports_full' => 'Rapports détaillés',
        'users' => 'Utilisateurs', 'profile' => 'Mon profil', 'notifications' => 'Notifications',
        'assistant' => 'CISCO Intelligence', 'login' => 'Connexion', 'inventory' => 'Inventaire',
    ][$p] ?? 'CISCO Kit scolaire';
}
function upload_image(array $file, string $folder): ?string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) throw new RuntimeException('Échec du téléversement de l’image.');
    if (($file['size'] ?? 0) > 2 * 1024 * 1024) throw new RuntimeException('L’image ne doit pas dépasser 2 Mo.');
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) throw new RuntimeException('Format accepté : JPG, PNG ou WebP.');
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime']];
    $dir = dirname(__DIR__) . '/public/uploads/' . $folder;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('Impossible de créer le dossier des images.');
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) throw new RuntimeException('Impossible d’enregistrer l’image.');
    return 'uploads/' . $folder . '/' . $name;
}
function notify_users(PDO $pdo, string $title, string $message, ?string $link = null): void {
    $users = $pdo->query('SELECT id FROM users WHERE active=1')->fetchAll(PDO::FETCH_COLUMN);
    $stmt = $pdo->prepare('INSERT INTO notifications(user_id,title,message,link) VALUES(?,?,?,?)');
    foreach ($users as $uid) $stmt->execute([(int)$uid, $title, $message, $link]);
}
function user_avatar(?array $u): string {
    if (!empty($u['avatar_path'])) return '<img class="avatar-img" src="' . e($u['avatar_path']) . '" alt="Photo de profil">';
    return '<span class="avatar">' . e(mb_strtoupper(mb_substr($u['name'] ?? '?', 0, 1))) . '</span>';
}