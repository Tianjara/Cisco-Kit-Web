<?php
declare(strict_types=1);

/* ================================================================== */
/* Chargement de la configuration                                      */
/* ================================================================== */
$config = require dirname(__DIR__) . '/config/config.php';
date_default_timezone_set($config['timezone'] ?? 'Indian/Antananarivo');

/* ================================================================== */
/* Session sécurisée                                                   */
/* ================================================================== */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('cisco_kit_session');
    session_set_cookie_params([
        'httponly' => true,
        'secure'   => !empty($_SERVER['HTTPS']),
        'samesite' => 'Lax',
    ]);
    session_start();
}

/* ================================================================== */
/* Connexion BDD                                                       */
/* ================================================================== */
try {
    $db  = $config['database'];
    $dsn = "mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset={$db['charset']}";
    $pdo = new PDO($dsn, $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    require __DIR__ . '/../views/error_500.php';
    exit;
}

/* ================================================================== */
/* Includes obligatoires                                               */
/* ================================================================== */
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/mailer.php';

/* Chargement conditionnel du ReportBuilder (utilisé par index.php uniquement) */
if (is_file(__DIR__ . '/reports.php')) {
    require_once __DIR__ . '/reports.php';
}

/* ================================================================== */
/* Fonctions d'authentification / compte                               */
/* ================================================================== */

/**
 * Génère un jeton aléatoire sécurisé (hex 64 chars par défaut).
 */
function generate_token(int $bytes = 32): string
{
    return bin2hex(random_bytes($bytes));
}

/**
 * Retourne l'IP client (pour l'historique des connexions).
 */
function client_ip(): string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = explode(',', $_SERVER[$k])[0];
            return trim($ip);
        }
    }
    return '0.0.0.0';
}

/**
 * Journalise une tentative de connexion (succès ou échec).
 */
function log_login_attempt(PDO $pdo, ?string $username, bool $success, ?int $userId = null): void
{
    try {
        $q = $pdo->prepare(
            'INSERT INTO login_history(username, user_id, ip_address, user_agent, success, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())'
        );
        $q->execute([
            mb_substr($username ?? '', 0, 100),
            $userId,
            client_ip(),
            mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
            $success ? 1 : 0,
        ]);
    } catch (Throwable $e) {
        // Table absente ? on ignore silencieusement.
    }
}

/**
 * Envoie le mail de réinitialisation de mot de passe.
 */
function send_reset_mail(string $to, string $name, string $token): bool
{
    $cfg  = require dirname(__DIR__) . '/config/mail.php';
    $link = rtrim($cfg['app_url'], '/') . '/index.php?p=reset&token=' . urlencode($token);

    ob_start();
    include dirname(__DIR__) . '/views/mail_reset.php';
    $html = ob_get_clean();

    return send_mail($to, 'Réinitialisation de votre mot de passe — CISCO Kit Web', $html);
}