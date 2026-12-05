<?php
declare(strict_types=1);

namespace App\Domain\Verification\Providers;

use App\Core\Settings;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationResult;

/**
 * Mock provider for local development, testing and demos.
 *
 * Verifies every submission by default (controlled by the
 * verification.mock_auto_verify setting). No external call is made, so it is
 * safe to use in the automated test suite.
 */
final class MockProvider extends AbstractProvider
{
    public const PROVIDER_KEY = 'mock';

    public function name(): string { return 'Mock'; }

    public function isActive(): bool
    {
        // The mock provider is active whenever no real provider is configured,
        // or when explicitly forced on via the verification.default_provider
        // setting.
        return (bool) Settings::settingBool('verification.mock_enabled', null, true);
    }

    public function verify(VerificationIdentity $identity): VerificationResult
    {
        $nin = $identity->nin ?? ($identity->vnin ?? '');
        if ($nin === '') {
            return $this->rejected('A NIN or vNIN is required.');
        }

        $normalised = self::normaliseNin($nin);
        if (!preg_match('/^\d{11}$/', $normalised)) {
            return $this->rejected('NIN must be exactly 11 digits.');
        }

        $autoVerify = (bool) Settings::settingBool('verification.mock_auto_verify', null, true);
        if (!$autoVerify) {
            return $this->rejected('Mock verification is disabled.');
        }

        return $this->verified(
            'mock-ref-' . substr(hash('sha256', $normalised), 0, 16),
            [
                'nin' => $normalised,
                'full_name' => $identity->fullName,
                'date_of_birth' => $identity->dateOfBirth,
            ],
            ['provider' => 'mock', 'normalised_nin' => $normalised]
        );
    }
}
