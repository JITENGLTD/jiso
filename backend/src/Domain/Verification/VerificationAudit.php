<?php
declare(strict_types=1);

namespace App\Domain\Verification;

use App\Core\Db;

/**
 * Verification audit trail.
 *
 * Every state change in the verification lifecycle is recorded so the platform
 * can demonstrate who verified what, when, through which provider, and why a
 * badge changed colour.
 */
final class VerificationAudit
{
    public const ACTION_SUBMIT        = 'submit';
    public const ACTION_VERIFY        = 'verify';
    public const ACTION_REJECT        = 'reject';
    public const ACTION_BADGE_CHANGE  = 'badge_change';
    public const ACTION_FLAG          = 'flag';
    public const ACTION_UNFLAG        = 'unflag';
    public const ACTION_PETITION      = 'petition';
    public const ACTION_RESERVE       = 'reserve';
    public const ACTION_RELEASE       = 'release';

    /**
     * @param array<string,mixed>|null $detail
     */
    public static function log(
        string $action,
        ?int $userId,
        ?int $actorId = null,
        ?string $provider = null,
        ?array $detail = null,
        ?string $ip = null,
        ?string $userAgent = null
    ): void {
        Db::insert('verification_audit_logs', [
            'user_id'     => $userId,
            'actor_id'    => $actorId,
            'action'      => $action,
            'provider'    => $provider,
            'detail'      => $detail !== null ? json_encode($detail) : null,
            'ip'          => $ip,
            'user_agent'  => $userAgent,
            'created_at'  => Db::now(),
        ]);
    }
}
