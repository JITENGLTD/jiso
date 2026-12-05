<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\RawResponse;
use App\Core\Request;
use App\Domain\Media\MediaService;
use App\Domain\Media\SignedUrl;
use App\Domain\Media\Uploader;

/**
 * Media endpoints.
 *
 * The bytes of a file are only ever served by GET /media/{id}/file and
 * GET /media/{id}/thumb, and both go through MediaService, which checks the
 * entitlement of the caller first. No endpoint ever returns a path of the
 * file system.
 */
final class MediaController extends Controller
{
    /** The name of the multipart field the file is read from. */
    public const FILE_FIELD = 'file';

    /** Number of bars of the placeholder waveform of a voice note. */
    public const WAVEFORM_BARS = 32;

    /**
     * POST /api/v1/media - upload a file.
     */
    public function upload(Request $request): array
    {
        $userId = $this->userId();

        $existingMediaId = (int) $request->input('media_id', 0);
        $messageId = (int) $request->input('message_id', 0);
        $postId = (int) $request->input('post_id', 0);

        // A file that was uploaded before can be attached to a message or a
        // post without sending the bytes a second time.
        if ($existingMediaId > 0) {
            return $this->attachExisting($userId, $existingMediaId, $messageId, $postId);
        }

        $file = $this->fileField($request);
        $options = [
            'kind' => $this->kindParameter($request),
            'upload_anyway' => $this->flagParameter($request, 'upload_anyway'),
            'message_id' => $messageId > 0 ? $messageId : null,
            'post_id' => $postId > 0 ? $postId : null,
        ];
        $duration = (int) $request->input('duration_ms', 0);
        if ($duration > 0) {
            $options['duration_ms'] = $duration;
        }

        $result = MediaService::store($userId, $file, $options);

        // The file is already known - the caller decides whether to store a
        // second copy ("upload_anyway") or to reuse the original.
        if ((bool) ($result['duplicate'] ?? false)) {
            return $result;
        }

        $mediaId = (int) ($result['id'] ?? 0);
        if ($mediaId > 0) {
            if ($messageId > 0) {
                MediaService::attachToMessage($mediaId, $messageId, $userId);
            }
            if ($postId > 0) {
                MediaService::attachToPost($mediaId, $postId, $userId);
            }
            $result['attached'] = [
                'message_id' => $messageId > 0 ? $messageId : null,
                'post_id' => $postId > 0 ? $postId : null,
            ];
        }

        return $result;
    }

    /**
     * POST /api/v1/media/voice - upload a voice note.
     */
    public function voice(Request $request): array
    {
        $userId = $this->userId();
        $file = $this->fileField($request);

        $durationMs = (int) $request->input('duration_ms', 0);
        if ($durationMs <= 0) {
            // The client usually knows the length; without it the duration is
            // estimated from the size (a voice note is roughly 128 kbit/s).
            $durationMs = (int) round(((int) ($file['size'] ?? 0)) * 1000 / 16000);
        }

        $result = MediaService::store($userId, $file, [
            'kind' => Uploader::KIND_VOICE,
            'duration_ms' => $durationMs,
        ]);

        if ((bool) ($result['duplicate'] ?? false)) {
            return $result;
        }

        $result['duration_ms'] = $durationMs;
        // The waveform is a placeholder: the real peaks are extracted by the
        // audio worker later on. It is derived from the file hash so the same
        // note always renders the same way.
        $result['waveform'] = self::waveform(self::WAVEFORM_BARS, (string) ($result['sha256'] ?? ''));
        $result['waveform_is_placeholder'] = true;

        return $result;
    }

    /**
     * GET /api/v1/media/{id} - the metadata of a file.
     */
    public function show(Request $request, array $params): array
    {
        $userId = $this->userId();
        $mediaId = (int) ($params['id'] ?? 0);

        $media = MediaService::find($mediaId);
        if ($media === null) {
            throw HttpException::notFound('That file is no longer available.');
        }
        if (!MediaService::canView($media, $userId)) {
            throw HttpException::forbidden('You are not allowed to open this file.');
        }

        $shape = MediaService::publicShape($media);
        $shape['signed_url'] = MediaService::signedUrl($mediaId, $userId);
        return $shape;
    }

    /**
     * GET /api/v1/media/{id}/file - deliver the bytes.
     *
     * The caller may authenticate with the bearer token or with the signed
     * token of signed_url; both are checked against the entitlement of the
     * file.
     */
    public function file(Request $request, array $params): RawResponse
    {
        $mediaId = (int) ($params['id'] ?? 0);
        $viewerId = $this->resolveViewer($request, $mediaId);

        $file = MediaService::deliver($mediaId, $viewerId);
        return $this->stream($file);
    }

    /**
     * GET /api/v1/media/{id}/thumb - deliver the thumbnail.
     */
    public function thumb(Request $request, array $params): RawResponse
    {
        $mediaId = (int) ($params['id'] ?? 0);
        $viewerId = $this->resolveViewer($request, $mediaId);

        $thumb = MediaService::thumb($mediaId, $viewerId);
        return $this->stream($thumb);
    }

    /**
     * DELETE /api/v1/media/{id} - soft delete, owner only.
     */
    public function destroy(Request $request, array $params): array
    {
        $userId = $this->userId();
        $mediaId = (int) ($params['id'] ?? 0);

        MediaService::delete($mediaId, $userId);

        return [
            'deleted' => true,
            'id' => $mediaId,
            'quota' => $this->quotaPayload($userId),
        ];
    }

    /**
     * GET /api/v1/media/quota - how much storage the caller uses.
     */
    public function quota(Request $request): array
    {
        return $this->quotaPayload($this->userId());
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * The multipart file of the request.
     *
     * @return array<string,mixed>
     */
    private function fileField(Request $request): array
    {
        $files = $request->files();
        $file = $files[self::FILE_FIELD] ?? null;
        if (!is_array($file) || $file === []) {
            throw HttpException::validation(['file' => 'Choose a file to upload.']);
        }
        if (isset($file['name']) && is_array($file['name'])) {
            throw HttpException::validation(['file' => 'Upload one file at a time.']);
        }
        return $file;
    }

    /**
     * The requested media kind (null lets the server sniff the type).
     */
    private function kindParameter(Request $request): ?string
    {
        $kind = $request->input('kind', null);
        if ($kind === null || $kind === '') {
            return null;
        }
        $kind = strtolower(trim((string) $kind));
        if (!in_array($kind, Uploader::KINDS, true)) {
            throw HttpException::validation(['kind' => 'Choose one of: ' . implode(', ', Uploader::KINDS) . '.']);
        }
        return $kind;
    }

    /**
     * A boolean form field.
     */
    private function flagParameter(Request $request, string $name): bool
    {
        $value = $request->input($name, false);
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Attach a file that was uploaded before to a message or a post.
     *
     * @return array<string,mixed>
     */
    private function attachExisting(int $userId, int $mediaId, int $messageId, int $postId): array
    {
        $media = MediaService::find($mediaId);
        if ($media === null) {
            throw HttpException::notFound('That file is no longer available.');
        }
        if ((int) $media['owner_id'] !== $userId) {
            throw HttpException::forbidden('You can only attach your own files.');
        }
        if ($messageId <= 0 && $postId <= 0) {
            throw HttpException::validation(['message_id' => 'Give a message_id or a post_id to attach the file to.']);
        }
        if ($messageId > 0) {
            MediaService::attachToMessage($mediaId, $messageId, $userId);
        }
        if ($postId > 0) {
            MediaService::attachToPost($mediaId, $postId, $userId);
        }

        $shape = MediaService::publicShape($media);
        $shape['duplicate'] = false;
        $shape['stored'] = false;
        $shape['attached'] = [
            'message_id' => $messageId > 0 ? $messageId : null,
            'post_id' => $postId > 0 ? $postId : null,
        ];
        return $shape;
    }

    /**
     * Who is asking for the bytes.
     *
     * Either the bearer token or a signed delivery token identifies the
     * viewer. An invalid or expired token is refused with 403, a missing one
     * with 401.
     */
    private function resolveViewer(Request $request, int $mediaId): int
    {
        $viewerId = Auth::id();
        if ($viewerId !== null) {
            return $viewerId;
        }

        $token = $request->query('token');
        if ($token === null || $token === '') {
            throw HttpException::unauthorized('Sign in to open this file.');
        }
        $claims = SignedUrl::verify((string) $token);
        if ((int) $claims['mid'] !== $mediaId) {
            throw HttpException::forbidden('This delivery link belongs to another file.');
        }
        return (int) $claims['uid'];
    }

    /**
     * Send a file, honouring HTTP range requests.
     *
     * @param array{path:string,mime:string,name:string,size:int} $file
     */
    private function stream(array $file): RawResponse
    {
        $path = (string) $file['path'];
        $mime = (string) $file['mime'];
        $name = (string) $file['name'];
        $size = (int) $file['size'];
        if ($size <= 0) {
            $size = (int) (filesize($path) ?: 0);
        }

        $headers = [
            'Content-Type' => $mime !== '' ? $mime : 'application/octet-stream',
            'Accept-Ranges' => 'bytes',
            'Content-Length' => (string) $size,
            'Content-Disposition' => 'inline; filename="' . $this->headerName($name) . '"',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $start = 0;
        $end = max(0, $size - 1);
        $status = 200;

        $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
        if ($range !== '' && preg_match('/bytes=(\d*)-(\d*)/', $range, $matches) === 1) {
            if ($matches[1] !== '') {
                $start = (int) $matches[1];
                if ($matches[2] !== '') {
                    $end = min((int) $matches[2], $size - 1);
                }
            } else {
                // suffix range: bytes=-N (the last N bytes)
                $length = (int) $matches[2];
                $start = max(0, $size - $length);
            }
            if ($size <= 0 || $start > $end || $start >= $size) {
                return new RawResponse('', 416, ['Content-Range' => 'bytes */' . $size]);
            }
            $status = 206;
            $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
            $headers['Content-Length'] = (string) ($end - $start + 1);
        }

        $length = $end - $start + 1;
        $streamer = static function () use ($path, $start, $length): void {
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                return;
            }
            fseek($handle, $start);
            $remaining = $length;
            while ($remaining > 0 && !feof($handle)) {
                $chunk = fread($handle, (int) min(262144, $remaining));
                if ($chunk === false) {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
                flush();
            }
            fclose($handle);
        };

        return new RawResponse('', $status, $headers, $streamer);
    }

    /**
     * A file name that is safe inside a Content-Disposition header.
     */
    private function headerName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\p{L}\p{N}._\- ]+/u', '_', $name) ?? 'file';
        $name = str_replace(['"', "\r", "\n"], '_', $name);
        return trim($name) === '' ? 'file' : $name;
    }

    /**
     * The quota report of an account.
     *
     * @return array<string,mixed>
     */
    private function quotaPayload(int $userId): array
    {
        $used = MediaService::quotaUsed($userId);
        $quota = MediaService::quotaBytes($userId);
        $count = (int) Db::val(
            'SELECT COUNT(*) FROM `media` WHERE `owner_id` = ? AND `deleted_at` IS NULL',
            [$userId],
            0
        );

        return [
            'used_bytes' => $used,
            'quota_bytes' => $quota,
            'remaining_bytes' => max(0, $quota - $used),
            'used_mb' => round($used / 1048576, 3),
            'quota_mb' => round($quota / 1048576, 3),
            'remaining_mb' => round(max(0, $quota - $used) / 1048576, 3),
            'percent_used' => $quota > 0 ? round(($used / $quota) * 100, 2) : 0.0,
            'file_count' => $count,
        ];
    }

    /**
     * A placeholder waveform of a voice note.
     *
     * The bars are derived from the hash of the file, so they are stable but
     * they do not describe the audio yet - the audio worker replaces them
     * with the real peaks.
     *
     * @return array<int,int>
     */
    public static function waveform(int $bars, string $seed): array
    {
        $hash = hash('sha256', $seed, true);
        $out = [];
        for ($i = 0; $i < $bars; $i++) {
            $byte = ord($hash[$i % strlen($hash)]);
            $out[] = 12 + (int) round(($byte / 255) * 88);
        }
        return $out;
    }
}
