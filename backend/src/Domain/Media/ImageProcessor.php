<?php
declare(strict_types=1);

namespace App\Domain\Media;

use App\Core\Config;

/**
 * Image handling on top of GD.
 *
 * Every image that enters the platform is decoded and written again from
 * scratch. That kills three problems at once:
 *
 *  - EXIF (GPS coordinates, camera serial, preview thumbnails) is dropped,
 *    because GD never copies it into the new file.
 *  - A polyglot file (a valid PNG that also contains PHP code) is reduced to
 *    pure pixels.
 *  - The stored bytes are always a format we can decode ourselves.
 *
 * A thumbnail is generated in the same pass so the client never has to
 * download a full size picture to render a list.
 */
final class ImageProcessor
{
    /** The image formats the platform accepts and re-encodes. */
    public const SUPPORTED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** Thumbnails are always JPEG - they are small, widely supported and never animated. */
    public const THUMBNAIL_MIME = 'image/jpeg';

    /**
     * The root of the storage area.
     *
     * config/config.php ships an empty STORAGE_PATH, so the application root
     * is used as the fallback - the media files always live in
     * <app root>/storage, never inside the document root.
     */
    public static function storageRoot(): string
    {
        $configured = rtrim((string) Config::get('STORAGE_PATH', ''), '/');
        if ($configured !== '') {
            return $configured;
        }
        $root = rtrim((string) Config::get('APP_ROOT', ''), '/');
        return $root !== '' ? $root . '/storage' : '';
    }

    /**
     * Resolve a stored (relative) media path to an absolute filesystem path.
     *
     * `media.storage_path` is kept relative so the database survives a move of
     * the application root; the cron worker hands that value straight to
     * perceptualHash(), so the resolution has to happen here.
     */
    public static function resolvePath(string $path): string
    {
        if ($path === '') {
            return '';
        }
        if ($path[0] === '/') {
            return $path;
        }
        $storage = self::storageRoot();
        if ($storage !== '' && is_file($storage . '/' . $path)) {
            return $storage . '/' . $path;
        }
        $root = rtrim((string) Config::get('APP_ROOT', ''), '/');
        if ($root !== '' && is_file($root . '/' . $path)) {
            return $root . '/' . $path;
        }
        return $path;
    }

    public static function supports(string $mime): bool
    {
        return isset(self::SUPPORTED_MIMES[$mime]);
    }

    /**
     * Decode an image file.
     *
     * The MIME type is taken from the file itself (getimagesize), never from
     * the upload headers, so a renamed .php cannot slip through.
     */
    public function load(string $path): ?\GdImage
    {
        $info = @getimagesize($path);
        if ($info === false) {
            return null;
        }
        $mime = (string) ($info['mime'] ?? '');
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => false,
        };
        return $image === false ? null : $image;
    }

    /** Read the pixel dimensions without decoding the whole image. */
    public function dimensions(string $path): ?array
    {
        $info = @getimagesize($path);
        if ($info === false) {
            return null;
        }
        return ['width' => (int) $info[0], 'height' => (int) $info[1]];
    }

    /**
     * Write the image again, dropping every metadata block.
     *
     * @return bool true when the file was written
     */
    public function reencode(\GdImage $image, string $mime, string $destination, int $quality): bool
    {
        $quality = max(1, min(100, $quality));
        switch ($mime) {
            case 'image/jpeg':
                // JPEG has no alpha channel: flatten on white so transparent
                // PNG areas do not turn black.
                $flat = $this->flatten($image);
                $ok = imagejpeg($flat, $destination, $quality);
                imagedestroy($flat);
                return $ok;
            case 'image/png':
                imagesavealpha($image, true);
                imagealphablending($image, false);
                return imagepng($image, $destination, 6);
            case 'image/webp':
                imagesavealpha($image, true);
                return imagewebp($image, $destination, $quality);
            default:
                return false;
        }
    }

    /**
     * Create a thumbnail that fits into $maxWidth (the height follows the
     * aspect ratio). The image is never enlarged.
     *
     * @return array{width:int,height:int}|null
     */
    public function thumbnail(\GdImage $image, string $destination, int $maxWidth, int $quality): ?array
    {
        $srcW = imagesx($image);
        $srcH = imagesy($image);
        if ($srcW <= 0 || $srcH <= 0) {
            return null;
        }
        $maxWidth = max(1, $maxWidth);
        $targetW = min($maxWidth, $srcW);
        $targetH = max(1, (int) round($srcH * ($targetW / $srcW)));

        $thumb = imagecreatetruecolor($targetW, $targetH);
        if ($thumb === false) {
            return null;
        }
        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);

        // The thumbnail is JPEG, so the transparency is flattened on white.
        $flat = $this->flatten($thumb);
        imagedestroy($thumb);
        $ok = imagejpeg($flat, $destination, max(1, min(100, $quality)));
        imagedestroy($flat);

        return $ok ? ['width' => $targetW, 'height' => $targetH] : null;
    }

    /**
     * Perceptual hash of a file.
     *
     * The background worker (cron/process_jobs.php) calls this with the raw
     * `media.storage_path` value, so relative paths have to be supported.
     */
    public function perceptualHash(string $path): ?string
    {
        $resolved = self::resolvePath($path);
        if ($resolved === '' || !is_file($resolved)) {
            return null;
        }
        $image = $this->load($resolved);
        if ($image === null) {
            return null;
        }
        $hash = Hashing::phashOf($image);
        imagedestroy($image);
        return $hash === '' ? null : $hash;
    }

    /**
     * Copy the image onto an opaque white canvas.
     */
    private function flatten(\GdImage $image): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $flat = imagecreatetruecolor($width, $height);
        if ($flat === false) {
            return $image;
        }
        $white = imagecolorallocate($flat, 255, 255, 255);
        if ($white !== false) {
            imagefilledrectangle($flat, 0, 0, $width, $height, $white);
        }
        imagealphablending($flat, true);
        imagecopy($flat, $image, 0, 0, 0, 0, $width, $height);
        return $flat;
    }
}
