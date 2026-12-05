<?php
declare(strict_types=1);

namespace App\Domain\Verification;

use App\Core\Config;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Settings;
use App\Domain\Verification\Providers\AbstractProvider;
use App\Domain\Verification\Providers\DojahProvider;
use App\Domain\Verification\Providers\MockProvider;
use App\Domain\Verification\Providers\NimcProvider;
use App\Domain\Verification\Providers\PremblyProvider;
use App\Domain\Verification\Providers\SmileIdentityProvider;
use App\Domain\Verification\Providers\VerifyMeProvider;
use App\Domain\Verification\VerificationProvider;

/**
 * Resolves and instantiates verification providers.
 *
 * Providers are registered here (adapter registry). The active provider is
 * chosen from provider_configurations (admin-configured), falling back to the
 * config/env-driven Mock provider. The rest of the system depends on this
 * registry, never on a concrete provider class.
 */
final class ProviderRegistry
{
    /** class => provider key */
    private static array $providers = [
        PremblyProvider::class   => PremblyProvider::PROVIDER_KEY,
        DojahProvider::class     => DojahProvider::PROVIDER_KEY,
        VerifyMeProvider::class  => VerifyMeProvider::PROVIDER_KEY,
        SmileIdentityProvider::class => SmileIdentityProvider::PROVIDER_KEY,
        NimcProvider::class      => NimcProvider::PROVIDER_KEY,
        MockProvider::class      => MockProvider::PROVIDER_KEY,
    ];

    /** key => class */
    private static array $byKey = [];

    private static function buildMap(): void
    {
        if (self::$byKey !== []) {
            return;
        }
        foreach (self::$providers as $class => $key) {
            self::$byKey[$key] = $class;
        }
    }

    /** All known provider keys. */
    public static function allKeys(): array
    {
        self::buildMap();
        return array_keys(self::$byKey);
    }

    /** Instantiated provider, or null when unknown. */
    public static function get(string $key): ?VerificationProvider
    {
        self::buildMap();
        $class = self::$byKey[$key] ?? null;
        if ($class === null) {
            return null;
        }
        return new $class();
    }

    /**
     * Choose the provider to use for a verification request.
     *
     * Preference order:
     *  1. The provider explicitly requested by the caller (if active)
     *  2. The verification.default_provider setting (if active)
     *  3. The active admin-configured provider (lowest priority number wins)
     *  4. The mock provider (development / tests)
     */
    public static function resolve(?string $requested = null): VerificationProvider
    {
        self::buildMap();

        if ($requested !== null && isset(self::$byKey[$requested])) {
            $provider = new self::$byKey[$requested]();
            if ($provider->isActive()) {
                return $provider;
            }
            Logger::warning('Requested verification provider is not active, falling back', [
                'requested' => $requested,
            ]);
        }

        // The administrator's default provider.
        $default = Settings::settingString('verification.default_provider', null, '');
        if ($default !== '' && isset(self::$byKey[$default])) {
            $provider = new self::$byKey[$default]();
            if ($provider->isActive()) {
                return $provider;
            }
        }

        // Admin-configured providers from provider_configurations.
        try {
            $rows = Db::all(
                'SELECT `provider_key` FROM `provider_configurations`
                 WHERE `is_active` = 1 ORDER BY `priority` ASC, `id` ASC LIMIT 1'
            );
            foreach ($rows as $row) {
                $key = (string) ($row['provider_key'] ?? '');
                if ($key !== '' && isset(self::$byKey[$key])) {
                    $provider = new self::$byKey[$key]();
                    if ($provider->isActive()) {
                        return $provider;
                    }
                }
            }
        } catch (\Throwable $e) {
            Logger::warning('Could not read provider_configurations', ['error' => $e->getMessage()]);
        }

        // Fallback: mock provider.
        $mock = new MockProvider();
        if ($mock->isActive()) {
            return $mock;
        }

        throw HttpException::serviceUnavailable('No identity verification provider is available.');
    }
}
