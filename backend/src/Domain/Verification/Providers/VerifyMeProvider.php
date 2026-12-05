<?php
declare(strict_types=1);

namespace App\Domain\Verification\Providers;

use App\Core\Config;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationResult;

/**
 * VerifyMe identity verification (Nigeria).
 *
 * Config keys:
 *   verification.provider.verifyme.api_key
 *   verification.provider.verifyme.api_url
 */
final class VerifyMeProvider extends AbstractProvider
{
    public const PROVIDER_KEY = 'verifyme';

    public function name(): string { return 'VerifyMe'; }

    public function verify(VerificationIdentity $identity): VerificationResult
    {
        $apiKey = Config::str('VERIFICATION_VERIFYME_API_KEY', '');
        $apiUrl = Config::str('VERIFICATION_VERIFYME_API_URL', '');
        if ($apiKey === '' || $apiUrl === '') {
            return $this->rejected('VerifyMe is not configured.');
        }

        $nin = $identity->nin ?? ($identity->vnin ?? '');
        if ($nin === '') {
            return $this->rejected('VerifyMe requires a NIN or vNIN.');
        }

        $payload = [
            'nin' => self::normaliseNin($nin),
            'full_name' => $identity->fullName,
        ];

        $headers = [];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        $response = $this->postJson($apiUrl, $payload, $headers);
        if ($response === null) {
            return $this->rejected('VerifyMe verification request failed.');
        }

        $verified = !empty($response['verified'])
            || !empty($response['success'])
            || !empty($response['is_verified']);
        if ($verified) {
            return $this->verified(
                $response['reference'] ?? $response['id'] ?? null,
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
