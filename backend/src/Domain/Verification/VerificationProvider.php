<?php
declare(strict_types=1);

namespace App\Domain\Verification;

/**
 * Provider abstraction layer for identity verification.
 *
 * Implementations talk to a specific third-party identity provider (Prembly,
 * Dojah, VerifyMe, Smile Identity, or a future direct NIMC integration). The
 * rest of the system - VerificationService, controllers, routes - never
 * depends on a concrete provider, so providers can be added, swapped or
 * removed without touching business logic.
 *
 * Every provider must:
 *  - accept a VerificationIdentity (NIN / vNIN / phone / email / ...)
 *  - call its own API and return a VerificationResult
 *  - never leak the raw NIN / vNIN into logs or exceptions
 */
interface VerificationProvider
{
    /** Provider key, e.g. 'prembly', 'dojah', 'nimc'. */
    public function key(): string;

    /** Human readable name. */
    public function name(): string;

    /** Whether this provider is enabled for the current deployment. */
    public function isActive(): bool;

    /**
     * Verify the real-world identity.
     *
     * Implementations must not throw for expected provider failures (network,
     * invalid response, identity not found) - return an error result instead.
     * Only throw on programming errors (missing config).
     */
    public function verify(VerificationIdentity $identity): VerificationResult;
}
