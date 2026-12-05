<?php
declare(strict_types=1);

namespace App\Domain\Verification;

/**
 * Verification identity DTO.
 *
 * Carries the real-world identity data supplied by the user and the provider
 * chosen for verification. All fields are held in memory only during a single
 * request - none of them (especially the NIN / vNIN) are ever written to the
 * database in raw form. Fingerprints are derived from these values and stored
 * instead.
 */
final class VerificationIdentity
{
    public const PROVIDER_PREMBLY   = 'prembly';
    public const PROVIDER_DOJAH     = 'dojah';
    public const PROVIDER_VERIFYME  = 'verifyme';
    public const PROVIDER_SMILE     = 'smile_identity';
    public const PROVIDER_NIMC      = 'nimc';
    public const PROVIDER_MOCK      = 'mock';

    /** All provider keys that the system knows about. */
    public static function allProviders(): array
    {
        return [
            self::PROVIDER_PREMBLY,
            self::PROVIDER_DOJAH,
            self::PROVIDER_VERIFYME,
            self::PROVIDER_SMILE,
            self::PROVIDER_NIMC,
            self::PROVIDER_MOCK,
        ];
    }

    /** Provider used to verify this identity. */
    public string $provider;

    /** 11-digit NIN (Nigeria). Never stored raw. */
    public ?string $nin = null;

    /** Virtual NIN (tokenised NIN). Never stored raw. */
    public ?string $vnin = null;

    /** Phone number (E.164 preferred). Fingerprinted when provided. */
    public ?string $phone = null;

    /** Email address. Fingerprinted when provided. */
    public ?string $email = null;

    /** Full legal name as it appears on the identity document. */
    public string $fullName = '';

    /** Date of birth (YYYY-MM-DD). */
    public ?string $dateOfBirth = null;

    /** Gender. */
    public ?string $gender = null;

    public function __construct(array $data = [])
    {
        $this->provider      = (string) ($data['provider'] ?? self::PROVIDER_MOCK);
        $this->nin           = isset($data['nin']) ? (string) $data['nin'] : null;
        $this->vnin          = isset($data['vnin']) ? (string) $data['vnin'] : null;
        $this->phone         = isset($data['phone']) ? (string) $data['phone'] : null;
        $this->email         = isset($data['email']) ? (string) $data['email'] : null;
        $this->fullName      = (string) ($data['full_name'] ?? '');
        $this->dateOfBirth   = isset($data['date_of_birth']) ? (string) $data['date_of_birth'] : null;
        $this->gender        = isset($data['gender']) ? (string) $data['gender'] : null;
    }

    /** @return array<string, mixed> Safe for logging / audit - no raw NIN / vNIN. */
    public function safeArray(): array
    {
        return [
            'provider' => $this->provider,
            'has_nin'  => $this->nin !== '',
            'has_vnin' => $this->vnin !== '',
            'has_phone'=> $this->phone !== '',
            'has_email'=> $this->email !== '',
            'full_name'=> $this->fullName,
        ];
    }
}

/**
 * Outcome of a provider verification attempt.
 */
final class VerificationResult
{
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_ERROR    = 'error';

    public string $status;
    /** Opaque reference returned by the provider (audit only - never a raw NIN). */
    public ?string $reference = null;
    /** Normalised identity data the provider confirmed (never the raw NIN). */
    public array $confirmed = [];
    public ?string $error = null;
    public array $raw = [];

    public function __construct(string $status, array $options = [])
    {
        $this->status = $status;
        $this->reference = $options['reference'] ?? null;
        $this->confirmed = $options['confirmed'] ?? [];
        $this->error = $options['error'] ?? null;
        $this->raw = $options['raw'] ?? [];
    }

    public static function verified(?string $reference = null, array $confirmed = [], array $raw = []): self
    {
        return new self(self::STATUS_VERIFIED, compact('reference', 'confirmed', 'raw'));
    }

    public static function rejected(?string $error = null, array $raw = []): self
    {
        return new self(self::STATUS_REJECTED, compact('error', 'raw') + ['reference' => null, 'confirmed' => []]);
    }

    public static function error(?string $error = null, array $raw = []): self
    {
        return new self(self::STATUS_ERROR, compact('error', 'raw') + ['reference' => null, 'confirmed' => []]);
    }

    public function isVerified(): bool { return $this->status === self::STATUS_VERIFIED; }
}
