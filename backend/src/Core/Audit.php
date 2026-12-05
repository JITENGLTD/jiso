<?php
declare(strict_types=1);

namespace App\Core;

/** Writes the administrator audit trail (who did what, when, from where). */
final class Audit
{
    /**
     * @param array<string,mixed> $meta
     */
    public static function log(
        string $action,
        ?int $actorId = null,
        ?string $targetType = null,
        int|string|null $targetId = null,
        array $meta = [],
        ?string $ip = null,
        ?string $userAgent = null
    ): int {
        try {
            return Db::insert('audit_log', [
                'actor_id' => $actorId,
                'actor_role' => $meta['actor_role'] ?? null,
                'action' => $action,
                'target_type' => $targetType,
                'target_id' => $targetId === null ? null : (string) $targetId,
                'meta' => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
                'ip' => $ip ?? RequestIp::current(),
                'user_agent' => $userAgent === null ? null : substr($userAgent, 0, 255),
                'created_at' => Db::now(),
            ]);
        } catch (\Throwable $e) {
            // Auditing must never break the request.
            Logger::error('Audit write failed', ['action' => $action, 'error' => $e->getMessage()]);
            return 0;
        }
    }
}
