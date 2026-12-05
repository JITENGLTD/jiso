<?php
declare(strict_types=1);

namespace App\Domain\Verification\Providers;

use App\Core\Config;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationResult;

/**
 * Dojah identity verification (Nigeria).
 *
 * Config keys:
 *   verification.provider.dojah.api_key
 *   verification.provider.dojah.api_url
 */
final class DojahProvider extends AbstractProvider
{
    public const PROVIDER_KEY = 'dojah';

    public function name(): string { return 'Dojah'; }

    public function verify(VerificationIdentity $identity): VerificationResult
    {
        $apiKey = Config::str('VERIFICATION_DOJAH_API_KEY', '');
        $apiUrl = Config::str('VERIFICATION_DOJAH_API_URL', '');
        if ($apiKey === '' || $apiUrl === '') {
            return $this->rejected('Dojah is not configured.');
        }

        $nin = $identity->nin ?? ($identity->vnin ?? '');
        if ($nin === '') {
            return $this->rejected('Dojah requires a NIN or vNIN.');
        }

        $payload = [
            'nin' => self::normaliseNin($nin),
        ];

        $headers = [];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        $response = $this->postJson($apiUrl, $payload, $headers);
        if ($response === null) {
            return $this->rejected('Dojah verification request failed.');
        }

        $verified = !empty($response['verified'])
            || !empty($response['success'])
            || !empty($response['is_verified'])
            || (isset($response['status']) && (string) $response['status'] === 'success');
        if ($verified) {
            $data = $response['data'] ?? $response;
            return $this->verified(
                $data['reference'] ?? $data['id'] ?? null,
                [
                    'nin' => self::normaliseNin((string) ($data['nin'] ?? $identity->nin ?? '')),
                    'full_name' => (string) ($data['full_name'] ?? $data['name'] ?? $identity->fullName),
                    'date_of_birth' => (string) ($data['date_of_birth'] ?? $identity->dateOfBirth),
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
