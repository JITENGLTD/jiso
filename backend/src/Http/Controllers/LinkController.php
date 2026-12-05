<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Config;
use App\Core\RawResponse;
use App\Core\Request;

/**
 * The two files that let a link of the website open the app.
 *
 *   /.well-known/assetlinks.json            (Android App Links)
 *   /.well-known/apple-app-site-association (iOS Universal Links)
 *
 * Both are asked for by the operating system, not by the browser, so they
 * are public and they answer with JSON and nothing else.
 *
 * The content comes from the configuration, so the fingerprint of the
 * signing key of the app is written down once and never touched again.
 */
final class LinkController extends Controller
{
    /**
     * The paths of the website that open the app.
     *
     * Every one of them is a page of the website as well, so a link that
     * is shared in a chat opens the app on a phone and the website on a
     * desktop.
     */
    private const PATHS = [
        '/chats/*',
        '/groups/*',
        '/business/*',
        '/feed',
        '/status',
        '/status/*',
        '/call/*',
        '/calls',
        '/friends',
        '/community',
        '/emergency',
        '/wallet',
        '/profile',
        '/settings',
        '/u/*',
    ];

    /**
     * GET /.well-known/assetlinks.json
     */
    public function assetLinks(Request $request): RawResponse
    {
        $package = Config::str('ANDROID_PACKAGE_NAME', '');
        $fingerprints = self::fingerprints();

        if ($package === '' || $fingerprints === []) {
            // Without the fingerprint of the signing key the file would
            // name nothing. An empty list is the honest answer: the system
            // then refuses the link instead of trusting every app.
            return RawResponse::json([], 200);
        }

        $targets = [];
        foreach ($fingerprints as $fingerprint) {
            $targets[] = [
                'namespace' => 'android_app',
                'package_name' => $package,
                'sha256_cert_fingerprints' => [$fingerprint],
            ];
        }

        return RawResponse::json([
            [
                'relation' => ['delegate_permission/common.handle_all_urls'],
                'target'   => $targets,
            ],
        ], 200);
    }

    /**
     * GET /.well-known/apple-app-site-association
     */
    public function appleAppSiteAssociation(Request $request): RawResponse
    {
        $teamId = Config::str('IOS_TEAM_ID', '');
        $bundleId = Config::str('IOS_BUNDLE_ID', '');

        if ($teamId === '' || $bundleId === '') {
            return RawResponse::json([], 200);
        }

        return RawResponse::json([
            'applinks' => [
                'apps'     => [],
                'details'  => [
                    [
                        'appID' => $teamId . '.' . $bundleId,
                        'paths' => self::PATHS,
                    ],
                ],
            ],
            'webcredentials' => [
                'apps' => [$teamId . '.' . $bundleId],
            ],
        ], 200);
    }

    /**
     * The fingerprints of the signing keys of the app.
     *
     * A host may hold more than one: the key of the store and the key of
     * the phone that installs the builds by hand.
     *
     * @return string[]
     */
    private static function fingerprints(): array
    {
        $raw = Config::str('ANDROID_SHA256_FINGERPRINTS', '');
        if ($raw === '') {
            return [];
        }

        $out = [];
        foreach (preg_split('/[,\s]+/', $raw) ?: [] as $one) {
            $one = trim($one);
            if ($one !== '') {
                $out[] = $one;
            }
        }
        return $out;
    }
}
