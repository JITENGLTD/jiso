<?php
declare(strict_types=1);

namespace App\Domain\Verification\Providers;

use App\Core\Config;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationResult;

/**
 * Prembly identity verification (Nigeria).
 *
 * Reads credentials from configuration keys:
 *   verification.provider.prembly.api_key
 *   verification.provider.prembly.api_url   (defaults to Prembly's verify endpoint)
 */
final class PremblyProvider extends AbstractProvider
{
    public const PROVIDER_KEY = 'prembly';

    public function name(): string { return 'Prembly'; }

    public function verify(VerificationIdentity $identity): VerificationResult
    {
        $apiKey = Config::str('VERIFICATION_PREMBLY_API_KEY', '');
        $apiUrl = Config::str('VERIFICATION_PREMBLY_API_URL', '');
        if ($apiKey === '' || $apiUrl === '') {
            return $this->rejected('Prembly is not configured.');
        }

        $nin = $identity->nin ?? ($identity->vnin ?? '');
        if ($nin === '') {
            return $this->rejected('Prembly requires a NIN or vNIN.');
        }

        $payload = [
            'nin' => self::normaliseNin($nin),
            'type' => 'NIN',
        ];

        $headers = [];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        $response = $this->postJson($apiUrl, $payload, $headers);
        if ($response === null) {
            return $this->rejected('Prembly verification request failed.');
        }

        $verified = !empty($response['verified']) || !empty($response['success']);
        if ($verified) {
            return $this->verified(
                $response['reference'] ?? $response['id'] ?? null,
                [
                    'nin' => self::normaliseNin((string) ($response['nin'] ?? $identity->nin ?? '')),
                    'full_name' => (string) ($response['full_name'] ?? $response['name'] ?? $identity->fullName),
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
