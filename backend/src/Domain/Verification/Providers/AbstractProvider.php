<?php
declare(strict_types=1);

namespace App\Domain\Verification\Providers;

use App\Core\Config;
use App\Core\Logger;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationProvider;
use App\Domain\Verification\VerificationResult;

/**
 * Shared foundation for HTTP-based identity providers.
 *
 * - Derives privacy-preserving HMAC-SHA256 fingerprints (pepper = APP_KEY).
 * - Makes JSON cURL calls with timeouts.
 * - Redacts the raw NIN / vNIN from any logged error.
 */
abstract class AbstractProvider implements VerificationProvider
{
    private const TIMEOUT_SECONDS = 15;

    public function key(): string
    {
        return static::PROVIDER_KEY;
    }

    public abstract function name(): string;

    public function isActive(): bool
    {
        return (bool) Config::bool('verification.provider.' . $this->key(), false);
    }

    /** HMAC-SHA256 fingerprint keyed with the application pepper. Never reversible. */
    public static function fingerprint(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $pepper = Config::str('APP_KEY', '');
        return hash_hmac('sha256', $value, $pepper);
    }

    /** Normalise a NIN: remove spaces/dashes, uppercase. */
    protected static function normaliseNin(string $nin): string
    {
        return strtoupper(preg_replace('/[\s\-]/', '', $nin));
    }

    /** Normalise a phone: keep digits and a leading +. */
    protected static function normalisePhone(string $phone): string
    {
        $normalised = preg_replace('/[^0-9+]/', '', $phone);
        return $normalised !== '' ? $normalised : '';
    }

    /** Normalise an email: lowercase, trimmed. */
    protected static function normaliseEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * POST JSON to a provider endpoint. Returns the decoded array or null.
     * Never throws for network failures.
     */
    protected function postJson(string $url, array $payload, array $headers = []): ?array
    {
        $json = json_encode($payload);
        if ($json === false) {
            return null;
        }

        $headerList = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        foreach ($headers as $name => $value) {
            $headerList[] = $name . ': ' . $value;
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => $headerList,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HEADER         => false,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $raw === '') {
            Logger::warning('Verification provider HTTP failure', [
                'provider' => $this->key(),
                'http_code' => $httpCode,
                'error' => $curlError,
            ]);
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            Logger::warning('Verification provider returned invalid JSON', [
                'provider' => $this->key(),
                'http_code' => $httpCode,
                'body' => substr((string) $raw, 0, 300),
            ]);
            return null;
        }

        return $decoded;
    }

    /** Build a rejection result without leaking raw identity data. */
    protected function rejected(?string $error = null, array $raw = []): VerificationResult
    {
        return VerificationResult::rejected($error, $raw);
    }

    /** Build a verified result. */
    protected function verified(?string $reference = null, array $confirmed = [], array $raw = []): VerificationResult
    {
        return VerificationResult::verified($reference, $confirmed, $raw);
    }
}
