<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Verification\PetitionService;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationService;

/**
 * User identity verification and petition endpoints.
 *
 * This controller NEVER exposes the NIN, vNIN, fingerprints, ciphertext or
 * last_error to any caller — only status information is returned.
 */
final class VerificationController extends Controller
{
    /** POST /api/v1/verification/submit */
    public function submit(Request $request): array
    {
        $this->requireFeature('verification.nin');

        $data = $this->validate($request, [
            'nin'      => 'nullable|string|max:30',
            'vnin'     => 'nullable|string|max:60',
            'phone'    => 'nullable|string|max:30',
            'email'    => 'nullable|email|max:190',
            'provider' => 'nullable|string|max:30',
            'full_name'=> 'nullable|string|max:120',
        ]);

        $identity = new VerificationIdentity([
            'provider'   => (string) ($data['provider'] ?? ''),
            'nin'        => (string) ($data['nin'] ?? ''),
            'vnin'       => (string) ($data['vnin'] ?? ''),
            'phone'      => (string) ($data['phone'] ?? ''),
            'email'      => (string) ($data['email'] ?? ''),
            'full_name'  => (string) ($data['full_name'] ?? ''),
        ]);

        $row = VerificationService::submit($this->userId(), $identity);

        return [
            'status'       => (string) ($row['status'] ?? 'pending'),
            'submitted_at' => $row['submitted_at'] ?? null,
            'verified_at'  => $row['verified_at'] ?? null,
            'provider'     => $row['provider'] ?? null,
            'badge_colour' => $row['badge_colour'] ?? null,
            'message'      => $row['message'] ?? null,
        ];
    }

    /** GET /api/v1/verification/status */
    public function status(Request $request): array
    {
        $this->requireFeature('verification.nin');

        $userId = $this->userId();

        $row  = Db::one(
            'SELECT `status`, `submitted_at`, `verified_at`, `provider`
             FROM `user_verifications` WHERE `user_id` = ? LIMIT 1',
            [$userId]
        );
        $user = Db::one('SELECT `badge_colour`, `verified`, `admin_flagged` FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);

        if ($row === null) {
            return ['status' => 'not_submitted', 'badge_colour' => null, 'submitted_at' => null];
        }

        return [
            'status'       => (string) ($row['status'] ?? 'pending'),
            'badge_colour' => $user['badge_colour'] ?? null,
            'submitted_at' => $row['submitted_at'] ?? null,
            'verified_at'  => $row['verified_at'] ?? null,
            'provider'     => $row['provider'] ?? null,
            'admin_flagged' => (bool) ($user['admin_flagged'] ?? false),
        ];
    }

    /** POST /api/v1/verification/petition */
    public function petition(Request $request): array
    {
        $data = $this->validate($request, [
            'type' => 'required|string|in:red_flag,yellow_badge',
            'body' => 'required|string|max:2000',
        ]);

        $userId = $this->userId();
        $user   = Db::one('SELECT `admin_flagged`, `badge_colour` FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);

        if (
            $user === null
            || (empty($user['admin_flagged']) && ($user['badge_colour'] ?? '') !== 'yellow')
        ) {
            throw HttpException::forbidden('No active flag or yellow badge to petition against.');
        }

        PetitionService::file($userId, (string) $data['type'], (string) $data['body']);

        return ['filed' => true];
    }

    /** GET /api/v1/verification/petition */
    public function myPetition(Request $request): array
    {
        $petition = Db::one(
            'SELECT `id`, `type`, `status`, `body`, `created_at`, `reviewed_at`, `review_note`
             FROM `user_flag_petitions`
             WHERE `user_id` = ? AND `status` = ?
             ORDER BY `created_at` DESC LIMIT 1',
            [$this->userId(), 'pending']
        );

        return ['petition' => $petition];
    }
}
