<?php
declare(strict_types=1);

namespace App\Domain\Media;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Domain\Origin\OriginService;
use App\Domain\Premium\PremiumService;

/**
 * The media module.
 *
 * Files live in storage/media/<yyyy>/<mm>/<random>.<ext>, outside the
 * document root, and are only ever handed out through deliver() - a caller
 * never learns a file path.
 *
 * Flow of an upload
 *   1. the real type of the bytes is sniffed (never the browser content type)
 *   2. the size limit of the kind is applied and the quota is checked
 *   3. the sha256 of the bytes is looked up in the origin table; an already
 *      known file is NOT stored a second time
 *   4. images are decoded and written again (EXIF and payload are gone) and a
 *      thumbnail is generated
 *   5. the media row is written, the origin is registered and the perceptual
 *      matching is queued in `job_queue`
 *
 * Perceptual matching runs in the background on purpose: comparing a picture
 * against every known fingerprint is far too slow for a request. The upload
 * writes a row into `job_queue` with job_type = 'media_fingerprint' and the
 * payload {"media_id": <id>}; cron/process_jobs.php picks it up, computes the
 * perceptual hash if it is missing and registers the near duplicates through
 * OriginService::registerMedia().
 */
final class MediaService
{
    /* ------------------------------------------------------------------ */
    /* Setting keys                                                        */
    /* ------------------------------------------------------------------ */

    public const SETTING_MAX_IMAGE = 'media.max_image_mb';
    public const SETTING_MAX_VIDEO = 'media.max_video_mb';
    public const SETTING_MAX_AUDIO = 'media.max_audio_mb';
    public const SETTING_MAX_FILE = 'media.max_file_mb';
    public const SETTING_QUOTA = 'media.storage_quota_mb';
    public const SETTING_THUMBNAIL_WIDTH = 'media.thumbnail_width';
    public const SETTING_QUALITY = 'media.compress_quality';

    /** Job type of the background perceptual matching. */
    public const JOB_FINGERPRINT = 'media_fingerprint';

    /** Status of a job that is not needed any more. */
    public const JOB_STATUS_CANCELLED = 'cancelled';

    /** Directory below the storage root that holds every media file. */
    public const STORAGE_SUBDIR = 'media';

    /**
     * The item type of a premium media file.
     *
     * The premium module owns the spelling of its item types; this constant
     * only mirrors the value that is stored in `premium_items.item_type`.
     */
    public const PREMIUM_ITEM_MEDIA = 'media';

    /* ------------------------------------------------------------------ */
    /* Contract (CONVENTIONS.md section 11)                                */
    /* ------------------------------------------------------------------ */

    /**
     * Store an uploaded file.
     *
     * @param array<string,mixed> $file    one $_FILES entry
     * @param array<string,mixed> $options kind, duration_ms, upload_anyway, ...
     * @return array<string,mixed> the media row, or a duplicate report
     */
    public static function store(int $ownerId, array $file, array $options = []): array
    {
        Uploader::assertValidUpload($file);

        $source = (string) ($file['tmp_name'] ?? '');
        $clientName = (string) ($file['name'] ?? '');
        $requestedKind = isset($options['kind']) ? (string) $options['kind'] : null;
        if ($requestedKind !== null && $requestedKind !== '' && !in_array($requestedKind, Uploader::KINDS, true)) {
            throw HttpException::validation(['kind' => 'Unknown media kind.']);
        }

        // 1. The real type of the bytes decides, not the browser.
        $mime = Uploader::detectMime($source);
        if ($mime === null) {
            throw new HttpException(415, 'UNSUPPORTED_MEDIA_TYPE', 'That file type is not accepted.', ['detected_type' => 'unknown']);
        }
        $detectedKind = Uploader::kindForMime($mime);
        $kind = $requestedKind !== null && $requestedKind !== '' ? $requestedKind : $detectedKind;
        if ($kind === null) {
            throw new HttpException(415, 'UNSUPPORTED_MEDIA_TYPE', 'That file type is not accepted.', [
                'detected_type' => $mime,
                'allowed_types' => array_values(array_unique(array_merge(...array_values(Uploader::ALLOWED)))),
            ]);
        }
        Uploader::assertSafe($source, $mime, $clientName, $kind);

        // 2. Size limit of the kind and the storage quota of the account.
        $size = (int) (filesize($source) ?: 0);
        $maxBytes = self::maxBytes($kind, $ownerId);
        if ($size > $maxBytes) {
            throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'That file is larger than this server accepts.', [
                'size_bytes' => $size,
                'max_bytes' => $maxBytes,
                'kind' => $kind,
            ]);
        }
        $quota = self::quotaBytes($ownerId);
        $used = self::quotaUsed($ownerId);
        if ($used + $size > $quota) {
            throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Your storage quota is used up. Delete something first.', [
                'used_bytes' => $used,
                'quota_bytes' => $quota,
                'size_bytes' => $size,
            ]);
        }

        // 3. The bytes decide whether we have seen this file before.
        $sha256 = Hashing::sha256File($source);
        $origin = OriginService::findExactMatch($sha256);
        $uploadAnyway = (bool) ($options['upload_anyway'] ?? false);
        if ($origin !== null && !$uploadAnyway) {
            // Nothing is written to disk - the caller decides what to do.
            return self::duplicateReport($origin, $options);
        }

        // 4. Write the file (outside the document root) and sanitise images.
        $stored = Uploader::storeToMediaDir($source, $mime, $maxBytes);
        $width = null;
        $height = null;
        $thumbPath = null;
        $phash = null;

        if ($kind === Uploader::KIND_IMAGE) {
            $processed = self::processImage($stored['path'], $stored['relative'], $mime, $ownerId);
            $width = $processed['width'];
            $height = $processed['height'];
            $thumbPath = $processed['thumb_path'];
            $phash = $processed['phash'];
            $stored['size'] = (int) (filesize($stored['path']) ?: $stored['size']);
        }

        // 5. The media row.
        $mediaId = Db::insert('media', [
            'owner_id' => $ownerId,
            'kind' => $kind,
            'original_name' => self::safeName($clientName),
            'mime_type' => $mime,
            'size_bytes' => $stored['size'],
            'width' => $width,
            'height' => $height,
            'duration_ms' => isset($options['duration_ms']) ? max(0, (int) $options['duration_ms']) : null,
            'storage_path' => $stored['relative'],
            'thumb_path' => $thumbPath,
            'sha256' => $sha256,
            'phash' => $phash,
            'origin_id' => null,
            'visibility' => (string) ($options['visibility'] ?? 'private'),
            'is_locked' => 0,
            'created_at' => Db::now(),
            'deleted_at' => null,
        ]);

        // The origin record is written straight away so the next upload of
        // the same file is recognised. The perceptual matching is queued.
        $originRecord = OriginService::registerMedia($mediaId, $sha256, null, $ownerId);
        $originId = (int) ($originRecord['id'] ?? 0);
        if ($originId > 0) {
            Db::update('media', ['origin_id' => $originId], '`id` = ?', [$mediaId]);
        }

        if ($origin !== null && $uploadAnyway) {
            // The caller insisted on a second copy: keep it, but link it to
            // the origin of the first copy.
            OriginService::linkReshare((int) $origin['id'], null, $mediaId, null, $ownerId, OriginService::LINK_RESHARE);
        } elseif ($originId > 0) {
            OriginService::linkReshare($originId, null, $mediaId, null, $ownerId, OriginService::LINK_ORIGINAL);
        }

        // The perceptual matching happens in the background.
        self::enqueueFingerprint($mediaId);

        $media = self::find($mediaId);
        $result = self::publicShape($media ?? []);
        $result['duplicate'] = false;
        $result['stored'] = true;
        $result['origin_id'] = $originId > 0 ? $originId : null;
        if ($origin !== null) {
            $result['shared_from_origin_id'] = (int) $origin['id'];
        }
        return $result;
    }

    /**
     * Deliver the bytes of a media file.
     *
     * The caller is checked against the ownership, the memberships and the
     * unlocks of the file. The returned path is absolute and must never be
     * put into an API response.
     *
     * @return array{path:string,mime:string,name:string,size:int}
     */
    public static function deliver(int $mediaId, int $viewerId): array
    {
        $media = self::find($mediaId);
        if ($media === null) {
            throw HttpException::notFound('That file is no longer available.');
        }
        // The premium gate comes first: a locked file is never delivered, not
        // even by its direct URL.
        PremiumService::authorizeMedia($mediaId, $viewerId);
        if (!self::canView($media, $viewerId)) {
            throw HttpException::forbidden('You are not allowed to open this file.');
        }

        $path = self::absolutePath((string) $media['storage_path']);
        if ($path === '' || !is_file($path)) {
            throw HttpException::notFound('That file is no longer available.');
        }

        return [
            'path' => $path,
            'mime' => (string) $media['mime_type'],
            'name' => (string) $media['original_name'],
            'size' => (int) $media['size_bytes'],
        ];
    }

    /**
     * A signed, expiring URL that delivers the file without a bearer token.
     */
    public static function signedUrl(int $mediaId, int $viewerId, int $ttl = 300): string
    {
        $media = self::find($mediaId);
        if ($media === null) {
            throw HttpException::notFound('That file is no longer available.');
        }
        PremiumService::authorizeMedia($mediaId, $viewerId);
        if (!self::canView($media, $viewerId)) {
            throw HttpException::forbidden('You are not allowed to open this file.');
        }
        return SignedUrl::url($mediaId, $viewerId, $ttl);
    }

    /**
     * Soft delete: the row is marked as deleted, the bytes stay on disk
     * because a message that was already sent may still point at them.
     */
    public static function delete(int $mediaId, int $ownerId): void
    {
        $media = self::find($mediaId);
        if ($media === null) {
            throw HttpException::notFound('That file is no longer available.');
        }
        if ((int) $media['owner_id'] !== $ownerId) {
            throw HttpException::forbidden('Only the owner can delete this file.');
        }
        Db::update('media', ['deleted_at' => Db::now()], '`id` = ?', [$mediaId]);

        // The queued fingerprint of a file that no longer exists is not worth
        // any work - cancel it before the worker picks it up.
        Db::update(
            'job_queue',
            ['status' => self::JOB_STATUS_CANCELLED, 'last_error' => 'The file was deleted.', 'updated_at' => Db::now()],
            '`job_type` = ? AND `status` = ? AND `payload` = ?',
            [self::JOB_FINGERPRINT, 'pending', json_encode(['media_id' => $mediaId], JSON_UNESCAPED_SLASHES)]
        );
    }

    /**
     * How many bytes of live media the account owns.
     */
    public static function quotaUsed(int $ownerId): int
    {
        return (int) Db::val(
            'SELECT COALESCE(SUM(`size_bytes`), 0) FROM `media` WHERE `owner_id` = ? AND `deleted_at` IS NULL',
            [$ownerId],
            0
        );
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /** The media row of a live (not deleted) file. */
    public static function find(int $mediaId): ?array
    {
        if ($mediaId <= 0) {
            return null;
        }
        return Db::one('SELECT * FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$mediaId]);
    }

    /** The quota of an account in bytes. */
    public static function quotaBytes(?int $userId = null): int
    {
        $megabytes = Settings::settingInt(self::SETTING_QUOTA, $userId, 500);
        return max(1, $megabytes) * 1024 * 1024;
    }

    /** The size limit of a media kind in bytes. */
    public static function maxBytes(string $kind, ?int $userId = null): int
    {
        $key = match ($kind) {
            Uploader::KIND_IMAGE => self::SETTING_MAX_IMAGE,
            Uploader::KIND_VIDEO => self::SETTING_MAX_VIDEO,
            Uploader::KIND_AUDIO, Uploader::KIND_VOICE => self::SETTING_MAX_AUDIO,
            default => self::SETTING_MAX_FILE,
        };
        $megabytes = Settings::settingInt($key, $userId, 5);
        return max(1, $megabytes) * 1024 * 1024;
    }

    /**
     * May the viewer see this file?
     *
     * Allowed are: the owner, a member of a conversation the file was shared
     * in, a member of the group the file belongs to and everybody when the
     * file is public. The premium gate (a file that is for sale) is not part
     * of this check - it is enforced by PremiumService::authorizeMedia(),
     * which deliver() and thumb() call before this method.
     */
    /**
     * Whether the file is the logo or the cover of a business that is live.
     */
    private static function isPublicBusinessMedia(int $mediaId): bool
    {
        if ($mediaId <= 0) {
            return false;
        }

        return Db::exists(
            'business_profiles',
            '(`logo_media_id` = ? OR `cover_media_id` = ?) AND `status` = ? AND `deleted_at` IS NULL',
            [$mediaId, $mediaId, 'active']
        );
    }

    public static function canView(array $media, int $viewerId): bool
    {
        if ($viewerId <= 0) {
            // The logo and the cover of a live business profile are public:
            // they belong to the shop-front that anybody may look at, and a
            // link preview service must be able to fetch them.
            return self::isPublicBusinessMedia((int) ($media['id'] ?? 0));
        }
        if ((int) ($media['owner_id'] ?? 0) === $viewerId) {
            return true;
        }
        if ((string) ($media['visibility'] ?? '') === 'public') {
            return true;
        }
        $mediaId = (int) ($media['id'] ?? 0);

        // A file shared in a conversation is visible to the members.
        $inConversation = Db::one(
            'SELECT 1 AS `ok` FROM `message_media` mm
               JOIN `messages` m ON m.`id` = mm.`message_id`
               JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id`
              WHERE mm.`media_id` = ? AND cm.`user_id` = ? AND cm.`status` = ?
                AND m.`deleted_at` IS NULL LIMIT 1',
            [$mediaId, $viewerId, 'active']
        );
        if ($inConversation !== null) {
            return true;
        }

        // A file attached to a post follows the visibility of the post.
        $post = Db::one(
            'SELECT p.`author_id`, p.`visibility` FROM `post_media` pm
               JOIN `posts` p ON p.`id` = pm.`post_id`
              WHERE pm.`media_id` = ? AND p.`deleted_at` IS NULL LIMIT 1',
            [$mediaId]
        );
        if ($post !== null) {
            if ((int) $post['author_id'] === $viewerId) {
                return true;
            }
            $visibility = (string) $post['visibility'];
            if (in_array($visibility, ['public', 'everyone', 'open'], true)) {
                return true;
            }
            if ($visibility === 'friends') {
                return Db::one(
                    'SELECT 1 AS `ok` FROM `contacts`
                      WHERE `owner_id` = ? AND `contact_id` = ? AND `status` = ? LIMIT 1',
                    [$viewerId, (int) $post['author_id'], 'accepted']
                ) !== null;
            }
        }

        // A file of a group is visible to the members of the group.
        $inGroup = Db::one(
            'SELECT 1 AS `ok` FROM `group_media` gm
               JOIN `group_members` gmm ON gmm.`group_id` = gm.`group_id`
              WHERE gm.`media_id` = ? AND gmm.`user_id` = ? AND gmm.`status` = ? LIMIT 1',
            [$mediaId, $viewerId, 'active']
        );
        if ($inGroup !== null) {
            return true;
        }

        // The receipt of a bank transfer is private, but the member cannot
        // confirm their own payment: the administrator who reads the request
        // has to be able to open the picture of the receipt.
        if (self::viewerIsStaff($viewerId) && self::isPaymentEvidence($mediaId)) {
            return true;
        }

        // Premium content: the viewer has to hold an unlock for every offer
        // that protects this file.
        $offers = self::premiumOffers($mediaId);
        if ($offers !== []) {
            foreach ($offers as $offer) {
                if (!PremiumService::hasAccess($viewerId, (string) $offer['item_type'], (int) $offer['ref_id'])) {
                    return false;
                }
            }
            return true;
        }

        return false;
    }

    /**
     * True when the file is the picture of the receipt of a bank transfer.
     */
    private static function isPaymentEvidence(int $mediaId): bool
    {
        if ($mediaId <= 0) {
            return false;
        }
        return Db::exists('payment_requests', '`evidence_media_id` = ?', [$mediaId]);
    }

    /**
     * True when the viewer is one of the staff who run the platform.
     */
    private static function viewerIsStaff(int $viewerId): bool
    {
        if ($viewerId <= 0) {
            return false;
        }
        $role = Db::val('SELECT `role` FROM `users` WHERE `id` = ? LIMIT 1', [$viewerId], '');
        return in_array((string) $role, ['super_admin', 'moderator'], true);
    }

    /**
     * The price offers that protect one media file.
     *
     * @return array<int,array{item_type:string,ref_id:int}>
     */
    private static function premiumOffers(int $mediaId): array
    {
        $offers = Db::all(
            'SELECT `item_type`, `ref_id` FROM `premium_items`
              WHERE `item_type` IN (?, ?, ?) AND `ref_id` = ? AND `is_active` = 1',
            [self::PREMIUM_ITEM_MEDIA, 'video', 'image', $mediaId]
        );

        // A post that contains the file protects it as well.
        $postIds = array_map(
            'intval',
            array_column(
                Db::all('SELECT `post_id` FROM `post_media` WHERE `media_id` = ? LIMIT 50', [$mediaId]),
                'post_id'
            )
        );
        if ($postIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($postIds), '?'));
            $params = array_merge(['post', 'bundle'], $postIds);
            foreach (Db::all(
                'SELECT `item_type`, `ref_id` FROM `premium_items`
                  WHERE `item_type` IN (?, ?) AND `ref_id` IN (' . $placeholders . ') AND `is_active` = 1',
                $params
            ) as $row) {
                $offers[] = $row;
            }
        }
        return $offers;
    }

    /**
     * The thumbnail of a file, with the same entitlement rules as the file.
     *
     * @return array{path:string,mime:string,name:string,size:int}
     */
    public static function thumb(int $mediaId, int $viewerId): array
    {
        $media = self::find($mediaId);
        if ($media === null) {
            throw HttpException::notFound('That file is no longer available.');
        }
        PremiumService::authorizeMedia($mediaId, $viewerId);
        if (!self::canView($media, $viewerId)) {
            throw HttpException::forbidden('You are not allowed to open this file.');
        }
        $thumb = (string) ($media['thumb_path'] ?? '');
        if ($thumb === '') {
            throw HttpException::notFound('This file has no thumbnail.');
        }
        $path = self::absolutePath($thumb);
        if ($path === '' || !is_file($path)) {
            throw HttpException::notFound('This file has no thumbnail.');
        }
        return [
            'path' => $path,
            'mime' => ImageProcessor::THUMBNAIL_MIME,
            'name' => pathinfo((string) $media['original_name'], PATHINFO_FILENAME) . '.jpg',
            'size' => (int) (filesize($path) ?: 0),
        ];
    }

    /**
     * Attach a media file to a message the actor may write in.
     */
    public static function attachToMessage(int $mediaId, int $messageId, int $actorId): void
    {
        $message = Db::one(
            'SELECT `id`, `conversation_id` FROM `messages` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$messageId]
        );
        if ($message === null) {
            throw HttpException::notFound('That message does not exist.');
        }
        $member = Db::one(
            'SELECT 1 AS `ok` FROM `conversation_members`
              WHERE `conversation_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
            [(int) $message['conversation_id'], $actorId, 'active']
        );
        if ($member === null) {
            throw HttpException::forbidden('You are not a member of that conversation.');
        }

        $position = (int) Db::val(
            'SELECT COALESCE(MAX(`position`), -1) + 1 FROM `message_media` WHERE `message_id` = ?',
            [$messageId],
            0
        );
        $exists = Db::one(
            'SELECT 1 AS `ok` FROM `message_media` WHERE `message_id` = ? AND `media_id` = ? LIMIT 1',
            [$messageId, $mediaId]
        );
        if ($exists === null) {
            Db::insert('message_media', [
                'message_id' => $messageId,
                'media_id' => $mediaId,
                'position' => $position,
            ]);
        }
        Db::update('messages', ['media_id' => $mediaId], '`id` = ? AND `media_id` IS NULL', [$messageId]);
    }

    /**
     * Attach a media file to a post of the actor.
     */
    public static function attachToPost(int $mediaId, int $postId, int $actorId): void
    {
        $post = Db::one('SELECT `id`, `author_id` FROM `posts` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$postId]);
        if ($post === null) {
            throw HttpException::notFound('That post does not exist.');
        }
        if ((int) $post['author_id'] !== $actorId) {
            throw HttpException::forbidden('You can only attach media to your own posts.');
        }

        $position = (int) Db::val(
            'SELECT COALESCE(MAX(`position`), -1) + 1 FROM `post_media` WHERE `post_id` = ?',
            [$postId],
            0
        );
        $exists = Db::one(
            'SELECT 1 AS `ok` FROM `post_media` WHERE `post_id` = ? AND `media_id` = ? LIMIT 1',
            [$postId, $mediaId]
        );
        if ($exists === null) {
            Db::insert('post_media', [
                'post_id' => $postId,
                'media_id' => $mediaId,
                'position' => $position,
            ]);
        }
    }

    /**
     * Queue the perceptual matching of a file.
     */
    public static function enqueueFingerprint(int $mediaId): void
    {
        Db::insert('job_queue', [
            'job_type' => self::JOB_FINGERPRINT,
            'payload' => json_encode(['media_id' => $mediaId], JSON_UNESCAPED_SLASHES),
            'status' => 'pending',
            'attempts' => 0,
            'run_at' => Db::now(),
            'locked_at' => null,
            'last_error' => null,
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
    }

    /**
     * The public shape of a media row.
     *
     * Only relative paths are returned - the absolute location of a file on
     * the server never leaves the application.
     *
     * @return array<string,mixed>
     */
    public static function publicShape(array $media): array
    {
        $id = (int) ($media['id'] ?? 0);
        return [
            'id' => $id,
            'owner_id' => (int) ($media['owner_id'] ?? 0),
            'kind' => (string) ($media['kind'] ?? ''),
            'original_name' => (string) ($media['original_name'] ?? ''),
            'mime_type' => (string) ($media['mime_type'] ?? ''),
            'size_bytes' => (int) ($media['size_bytes'] ?? 0),
            'width' => $media['width'] !== null ? (int) $media['width'] : null,
            'height' => $media['height'] !== null ? (int) $media['height'] : null,
            'duration_ms' => $media['duration_ms'] !== null ? (int) $media['duration_ms'] : null,
            'path' => (string) ($media['storage_path'] ?? ''),
            'thumb_path' => $media['thumb_path'] !== null ? (string) $media['thumb_path'] : null,
            'sha256' => (string) ($media['sha256'] ?? ''),
            'phash' => $media['phash'] !== null ? (string) $media['phash'] : null,
            'origin_id' => $media['origin_id'] !== null ? (int) $media['origin_id'] : null,
            'visibility' => (string) ($media['visibility'] ?? 'private'),
            'is_locked' => (bool) ($media['is_locked'] ?? false),
            'created_at' => (string) ($media['created_at'] ?? ''),
            'url' => $id > 0 ? '/api/v1/media/' . $id . '/file' : null,
            'thumb_url' => ($media['thumb_path'] ?? null) !== null ? '/api/v1/media/' . $id . '/thumb' : null,
        ];
    }

    /**
     * The report of a file that is already known.
     *
     * @param array<string,mixed> $origin
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private static function duplicateReport(array $origin, array $options = []): array
    {
        $senderId = (int) ($origin['first_sender_id'] ?? 0);
        $sender = Db::one('SELECT `id`, `username` FROM `users` WHERE `id` = ? LIMIT 1', [$senderId]);
        $originalMediaId = (int) ($origin['media_id'] ?? 0);

        return [
            'duplicate' => true,
            'stored' => false,
            'media' => null,
            'origin_id' => (int) ($origin['id'] ?? 0),
            'original_media_id' => $originalMediaId > 0 ? $originalMediaId : null,
            'first_shared_by' => [
                'id' => $senderId,
                'username' => (string) ($sender['username'] ?? ''),
            ],
            'first_shared_at' => (string) ($origin['first_shared_at'] ?? ''),
            'content_hash' => (string) ($origin['content_hash'] ?? ''),
            'can_upload_anyway' => true,
            // How the caller can attach the original copy to a message or a
            // post without sending the bytes again.
            'attach_hint' => [
                'media_id' => $originalMediaId > 0 ? $originalMediaId : null,
                'message_id' => isset($options['message_id']) ? (int) $options['message_id'] : null,
                'post_id' => isset($options['post_id']) ? (int) $options['post_id'] : null,
            ],
            'url' => null,
        ];
    }

    /**
     * Re-encode an image, build its thumbnail and compute its perceptual
     * hash.
     *
     * @return array{width:?int,height:?int,thumb_path:?string,phash:?string}
     */
    private static function processImage(string $path, string $relative, string $mime, int $ownerId): array
    {
        $processor = new ImageProcessor();
        $image = $processor->load($path);
        if ($image === null) {
            throw new HttpException(415, 'UNSUPPORTED_MEDIA_TYPE', 'That image could not be decoded.');
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $quality = Settings::settingInt(self::SETTING_QUALITY, $ownerId, 82);
        $thumbWidth = Settings::settingInt(self::SETTING_THUMBNAIL_WIDTH, $ownerId, 320);

        // Write the picture again without any metadata.
        $temporary = $path . '.rebuild';
        if (!$processor->reencode($image, $mime, $temporary, $quality)) {
            imagedestroy($image);
            @unlink($temporary);
            throw HttpException::internal('The image could not be processed.');
        }
        imagedestroy($image);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw HttpException::internal('The image could not be stored.');
        }

        // The thumbnail lives next to the file so both share the same folder
        // structure and the same life cycle.
        $thumbRelative = preg_replace('/(\.[a-z0-9]+)$/i', '.thumb.jpg', $relative);
        $thumbRelative = is_string($thumbRelative) ? $thumbRelative : $relative . '.thumb.jpg';
        $thumbPath = dirname($path) . '/' . basename($thumbRelative);

        $rebuilt = $processor->load($path);
        if ($rebuilt !== null) {
            $processor->thumbnail($rebuilt, $thumbPath, $thumbWidth, $quality);
            imagedestroy($rebuilt);
        }

        $phash = $processor->perceptualHash($path);

        return [
            'width' => $width,
            'height' => $height,
            'thumb_path' => is_file($thumbPath) ? $thumbRelative : null,
            'phash' => $phash,
        ];
    }

    /**
     * Turn a stored relative path into an absolute one.
     *
     * The result is guaranteed to stay inside the storage root, so a
     * manipulated path can never escape the media directory.
     */
    public static function absolutePath(string $relative): string
    {
        if ($relative === '') {
            return '';
        }
        $storageRoot = ImageProcessor::storageRoot();
        if ($storageRoot === '') {
            return '';
        }
        if ($relative[0] === '/') {
            return '';
        }
        $candidate = $storageRoot . '/' . $relative;
        $real = realpath($candidate);
        $root = realpath($storageRoot);
        if ($real === false || $root === false) {
            return '';
        }
        $rootNorm = str_replace('\\', '/', $root);
        $realNorm = str_replace('\\', '/', $real);
        if (!str_starts_with($realNorm, $rootNorm . '/')) {
            return '';
        }
        return $real;
    }

    /**
     * A file name that is safe to store and to send in a header.
     */
    private static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\p{L}\p{N}._\- ]+/u', '_', $name) ?? 'file';
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'file';
        }
        return mb_substr($name, 0, 180);
    }
}
