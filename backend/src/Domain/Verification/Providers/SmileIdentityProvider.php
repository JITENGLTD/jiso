<?php
declare(strict_types=1);

namespace App\Domain\Verification\Providers;

use App\Core\Config;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationResult;

/**
 * Smile Identity verification (Pan-African, incl. Nigeria NIN).
 *
 * Config keys:
 *   verification.provider.smile_identity.api_key
 *   verification.provider.smile_identity.api_url
 *   verification.provider.smile_identity.partner_id
 *   verification.provider.smile_identity.callback_url
 */
final class SmileIdentityProvider extends AbstractProvider
{
    public const PROVIDER_KEY = 'smile_identity';

    public function name(): string { return 'Smile Identity'; }

    public function verify(VerificationIdentity $identity): VerificationResult
    {
        $apiKey = Config::str('VERIFICATION_SMILE_API_KEY', '');
        $partnerId = Config::str('VERIFICATION_SMILE_PARTNER_ID', '');
        $apiUrl = Config::str('VERIFICATION_SMILE_API_URL', '');
        if ($apiKey === '' || $apiUrl === '') {
            return $this->rejected('Smile Identity is not configured.');
        }

        $nin = $identity->nin ?? ($identity->vnin ?? '');
        if ($nin === '') {
            return $this->rejected('Smile Identity requires a NIN or vNIN.');
        }

        $payload = [
            'partner_id' => $partnerId,
            'nin' => self::normaliseNin($nin),
            'first_name' => $identity->fullName,
            'last_name' => '',
            'country' => 'NG',
        ];

        $headers = [];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        $response = $this->postJson($apiUrl, $payload, $headers);
        if ($response === null) {
            return $this->rejected('Smile Identity verification request failed.');
        }

        $verified = !empty($response['verified'])
            || !empty($response['success'])
            || !empty($response['is_verified'])
            || !empty($response['job_status']) && (string) $response['job_status'] === 'completed';
        if ($verified) {
            return $this->verified(
                $response['job_id'] ?? $response['reference'] ?? null,
                [
                    'nin' => self::normaliseNin((string) ($response['nin'] ?? $identity->nin ?? '')),
                    'full_name' => (string) ($response['full_name'] ?? $identity->fullName),
                    'date_of_birth' => (string) ($response['date_of_birth'] ?? $identity->dateOfBirth),
                ],
                ['provider_response' => $response]
            );
        }

        return $this->rejected(
            (string) ($response['message'] ?? $response['error'] ?? 'Identity could not be verified.'),
            ['provider_response' => $response]
        );
    }
}
