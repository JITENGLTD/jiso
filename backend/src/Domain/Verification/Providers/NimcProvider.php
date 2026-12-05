<?php
declare(strict_types=1);

namespace App\Domain\Verification\Providers;

use App\Core\Config;
use App\Core\Logger;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationResult;

/**
 * Direct NIMC (National Identity Management Commission) integration.
 *
 * Stubbed for the future: the official NIMC API is not publicly documented
 * in a stable form and requires a direct integration agreement. When the
 * integration is available, only this class needs to change - the
 * VerificationService, controllers and routes are untouched.
 */
final class NimcProvider extends AbstractProvider
{
    public const PROVIDER_KEY = 'nimc';

    public function name(): string { return 'NIMC (direct)'; }

    public function verify(VerificationIdentity $identity): VerificationResult
    {
        Logger::warning('NIMC provider invoked - direct NIMC integration not yet implemented', [
            'provider' => self::PROVIDER_KEY,
        ]);

        return $this->rejected(
            'Direct NIMC verification is not available on this server. Please choose another provider.',
            ['provider' => self::PROVIDER_KEY]
        );
    }
}
