<?php
declare(strict_types=1);

/**
 * Journalisation avancée : conserve action, entité, IP, user-agent
 * et un JSON de métadonnées pour l'audit de sécurité.
 */
function audit(PDO $pdo, string $action, string $entity, ?int $entityId = null, array $meta = []): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_log_v2 (user_id, action, entity, entity_id, details, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        user()['id'] ?? null,
        $action,
        $entity,
        $entityId,
        $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
        $_SERVER['REMOTE_ADDR'] ?? null,
        isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
    ]);
}