<?php
declare(strict_types=1);

namespace App\Domain\Premium;

use App\Core\Config;
use App\Core\Db;
use App\Core\Settings;

/**
 * Watermarking of paid media.
 *
 * A creator may ask for a watermark on the content they sell. The server
 * cannot burn the watermark into the file (no image library is available on
 * shared hosting), so it hands the client a signed instruction instead: the
 * text to draw and a token that proves the instruction belongs to this
 * viewer and this file.
 */
final class Watermark
{
    /** Optional setting that overrides the derived watermark secret. */
    public const SETTING_SECRET = 'premium.watermark_secret';

    /** Where the watermark is drawn. */
    public const POSITION = 'bottom-right';

    public const OPACITY = 0.35;

    /**
     * The text that is drawn on top of the media.
     *
     * The viewer is identified by a short, non reversible code so the mark
     * can be traced back to one account without publishing their name.
     */
    public static function label(int $creatorId, int $viewerId): string
    {
        $code = strtoupper(substr(hash('sha256', 'nx-wm:' . $viewerId), 0, 8));
        $handle = '@' . self::handle($creatorId);
        return 'Paid content · ' . $handle . ' · ' . $code;
    }

    /**
     * The full instruction the client needs to render the watermark.
     *
     * @return array<string,mixed>
     */
    public static function instructions(int $mediaId, int $viewerId, int $creatorId): array
    {
        return [
            'enabled'  => true,
            'text'     => self::label($creatorId, $viewerId),
            'position' => self::POSITION,
            'opacity'  => self::OPACITY,
            'token'    => self::token($mediaId, $viewerId),
        ];
    }

    /**
     * A signed token that binds an instruction to one file and one viewer.
     */
    public static function token(int $mediaId, int $viewerId): string
    {
        return hash_hmac('sha256', $mediaId . ':' . $viewerId, self::secret());
    }

    /**
     * Check a token that a client sends back (a CDN may verify it).
     */
    public static function verifyToken(string $token, int $mediaId, int $viewerId): bool
    {
        if ($token === '') {
            return false;
        }
        return hash_equals(self::token($mediaId, $viewerId), $token);
    }

    /**
     * The secret used to sign the tokens.
     *
     * A dedicated setting wins, otherwise the token is derived from the
     * application key so it is stable but not guessable.
     */
    private static function secret(): string
    {
        $configured = Settings::settingString(self::SETTING_SECRET, null, '');
        if ($configured !== '') {
            return $configured;
        }
        return hash('sha256', 'jiso.watermark.secret:' . Config::str('APP_KEY', 'change-me'));
    }

    /** The public handle of a creator (used inside the watermark). */
    private static function handle(int $creatorId): string
    {
        $username = Db::val(
            'SELECT `username` FROM `users` WHERE `id` = ? LIMIT 1',
            [$creatorId]
        );
        return $username === null ? 'creator' : (string) $username;
    }
}
