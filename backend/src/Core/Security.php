<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Security headers applied to every response.
 *
 * The CSP is strict but permissive enough for the PWA: no inline scripts are
 * used by the application itself, only styles are inlined by the browser-safe
 * helper below.
 */
final class Security
{
    public static function applyHeaders(bool $isApi = false): void
    {
        if (headers_sent()) {
            return;
        }

        // PHP names its version in every answer. The version of the host is
        // of no use to a visitor, so it is taken off here.
        header_remove('X-Powered-By');

        $nonce   = Str::random(16);
        $isLocal = Config::str('APP_ENV') === 'local';

        $cspDirectives = [
            "default-src 'self'",
            "script-src 'self' 'nonce-" . $nonce . "'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob: https:",
            "media-src 'self' blob: https:",
            "connect-src 'self'" . ($isLocal ? ' http: ws:' : ' https: wss:'),
            "font-src 'self' data:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ];

        // upgrade-insecure-requests tells browsers to rewrite http:// to https://
        // for all subresources. This breaks plain-HTTP local dev, so skip it.
        if (!$isLocal) {
            $cspDirectives[] = "upgrade-insecure-requests";
        }

        header('Content-Security-Policy: ' . implode('; ', $cspDirectives));
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        // The emergency service needs the position of the person in trouble, so
        // geolocation has to be allowed for this origin. Blocking it with an
        // empty list is what made the SOS fail with a permissions violation.
        header('Permissions-Policy: geolocation=(self), microphone=(self), camera=(self), payment=()');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('X-Nonce: ' . $nonce);

        // These headers require a secure context to be meaningful.
        if (!$isLocal) {
            header('Cross-Origin-Opener-Policy: same-origin');
            if (Config::bool('FORCE_HTTPS', true) && !$isApi) {
                header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
            }
        }
    }
}
