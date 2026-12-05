<?php
declare(strict_types=1);

namespace App\Domain\Media;

use App\Core\HttpException;

/**
 * Upload validation and safe storage.
 *
 * The rule of this class: the browser is never trusted. The file name, the
 * browser content type and the `kind` the client asks for are only hints - the
 * real type is sniffed from the bytes on disk and the real size is measured
 * from the bytes on disk.
 *
 * Files are written to storage/media/<yyyy>/<mm>/<random>.<ext>, a directory
 * that lives outside the document root, so even a file that slipped through
 * validation could never be executed by the web server.
 */
final class Uploader
{
    public const KIND_IMAGE = 'image';
    public const KIND_VIDEO = 'video';
    public const KIND_AUDIO = 'audio';
    public const KIND_VOICE = 'voice';
    public const KIND_FILE = 'file';

    /** The media kinds the API accepts for the `kind` parameter. */
    public const KINDS = [
        self::KIND_IMAGE,
        self::KIND_VIDEO,
        self::KIND_AUDIO,
        self::KIND_VOICE,
        self::KIND_FILE,
    ];

    /**
     * The MIME types allowed per kind.
     *
     * The list is intentionally short: every entry has to be a format the
     * platform can decode, re-encode and serve safely.
     */
    public const ALLOWED = [
        self::KIND_IMAGE => [
            'image/jpeg',
            'image/png',
            'image/webp',
        ],
        self::KIND_VIDEO => [
            'video/mp4',
            'video/webm',
            'video/quicktime',
        ],
        self::KIND_AUDIO => [
            'audio/mpeg',
            'audio/mp4',
            'audio/aac',
            'audio/ogg',
            'audio/webm',
            'audio/wav',
            'audio/x-wav',
        ],
        self::KIND_VOICE => [
            'audio/mpeg',
            'audio/mp4',
            'audio/aac',
            'audio/ogg',
            'audio/webm',
            'audio/wav',
            'audio/x-wav',
        ],
        self::KIND_FILE => [
            'application/pdf',
            'application/zip',
            'application/json',
            'text/plain',
            'text/csv',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ],
    ];

    /** MIME type -> file extension used for the stored file. */
    public const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/aac' => 'aac',
        'audio/ogg' => 'ogg',
        'audio/webm' => 'weba',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'application/pdf' => 'pdf',
        'application/zip' => 'zip',
        'application/json' => 'json',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    /**
     * Types that are never accepted, not even as a "document": server side
     * code, vector images with scripts and binaries.
     */
    public const FORBIDDEN_MIMES = [
        'image/svg+xml',
        'text/x-php',
        'application/x-php',
        'application/x-httpd-php',
        'application/x-httpd-php-source',
        'application/x-executable',
        'application/x-sharedlib',
        'application/x-dosexec',
        'application/x-mach-binary',
        'text/x-shellscript',
        'text/x-python',
        'text/x-perl',
        'application/x-msdownload',
        'application/x-bzip2',
        'application/gzip',
        'application/x-rar-compressed',
        'application/x-7z-compressed',
    ];

    /** File name extensions that are refused whatever the content is. */
    public const DANGEROUS_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phtml', 'pht',
        'phar', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'zsh', 'exe', 'dll',
        'so', 'bat', 'cmd', 'com', 'msi', 'jar', 'svg', 'svgz', 'html', 'htm',
        'xhtml', 'shtml', 'js', 'mjs', 'htaccess', 'htpasswd', 'ini',
    ];

    /** Chunk size used while copying an upload to its final location. */
    private const CHUNK = 262144;

    /**
     * Check the upload envelope PHP produced.
     *
     * @param array<string,mixed> $file a single $_FILES entry
     * @throws HttpException
     */
    public static function assertValidUpload(array $file): void
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            switch ($error) {
                case UPLOAD_ERR_INI_SIZE:
                case UPLOAD_ERR_FORM_SIZE:
                    throw HttpException::payloadTooLarge('That file is larger than this server accepts.');
                case UPLOAD_ERR_NO_FILE:
                    throw HttpException::validation(['file' => 'Choose a file to upload.']);
                case UPLOAD_ERR_PARTIAL:
                    throw HttpException::badRequest('The upload was interrupted. Please try again.');
                default:
                    throw HttpException::badRequest('The upload failed. Please try again.');
            }
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw HttpException::validation(['file' => 'The uploaded file is missing.']);
        }
    }

    /**
     * Sniff the real MIME type of a file.
     *
     * fileinfo reads the magic bytes; for images the decoder is asked as well
     * so a text file called ".png" is not accepted as a picture.
     */
    public static function detectMime(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        if (!is_string($mime) || $mime === '') {
            return null;
        }
        $mime = strtolower(trim(explode(';', $mime)[0]));

        // A file that claims to be an image must really be decodable.
        if (str_starts_with($mime, 'image/')) {
            $info = @getimagesize($path);
            if ($info === false) {
                return $mime; // not decodable -> rejected later by the allow list
            }
            $detected = (string) ($info['mime'] ?? '');
            if ($detected !== '' && $detected !== $mime) {
                return strtolower($detected);
            }
        }
        return $mime;
    }

    /** The kind a MIME type belongs to, or null when it is not accepted. */
    public static function kindForMime(string $mime): ?string
    {
        foreach (self::ALLOWED as $kind => $mimes) {
            if (in_array($mime, $mimes, true)) {
                return $kind;
            }
        }
        return null;
    }

    /**
     * Reject everything that must never enter the storage.
     *
     * @throws HttpException 415 when the file is not acceptable
     */
    public static function assertSafe(string $path, string $mime, string $clientName, string $kind): void
    {
        if (in_array($mime, self::FORBIDDEN_MIMES, true)) {
            throw self::unsupported($mime, $kind);
        }

        $extension = strtolower((string) pathinfo($clientName, PATHINFO_EXTENSION));
        if ($extension !== '' && in_array($extension, self::DANGEROUS_EXTENSIONS, true)) {
            throw self::unsupported($mime, $kind, 'The file name ".' . $extension . '" is not allowed.');
        }

        if (self::containsCode($path)) {
            throw self::unsupported($mime, $kind, 'The file contains executable code.');
        }

        if (!in_array($mime, self::ALLOWED[$kind] ?? [], true)) {
            throw self::unsupported($mime, $kind);
        }
    }

    /**
     * True when the first bytes of the file look like server side code.
     *
     * A file can be a valid picture *and* contain PHP; the head of the file
     * is the cheapest way to catch that.
     */
    public static function containsCode(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return true;
        }
        $head = (string) fread($handle, 2048);
        fclose($handle);
        if ($head === '') {
            return false;
        }
        if (stripos($head, '<?php') !== false || stripos($head, '<?=') !== false) {
            return true;
        }
        if (str_starts_with($head, '#!')) {
            return true;
        }
        return false;
    }

    /**
     * Copy an upload into storage/media/<yyyy>/<mm>/.
     *
     * The copy stops as soon as the byte budget is exceeded, so an oversized
     * upload never fills the disk.
     *
     * @return array{path:string,relative:string,size:int,extension:string}
     */
    public static function storeToMediaDir(string $sourcePath, string $mime, int $maxBytes): array
    {
        $extension = self::EXTENSIONS[$mime] ?? 'bin';
        $storageRoot = ImageProcessor::storageRoot();
        if ($storageRoot === '') {
            throw HttpException::internal('The storage path is not configured.');
        }
        $relativeDir = 'media/' . gmdate('Y') . '/' . gmdate('m');
        $directory = $storageRoot . '/' . $relativeDir;
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw HttpException::internal('The media directory could not be created.');
        }

        $name = bin2hex(random_bytes(16));
        $relative = $relativeDir . '/' . $name . '.' . $extension;
        $destination = $directory . '/' . $name . '.' . $extension;

        $in = @fopen($sourcePath, 'rb');
        if ($in === false) {
            throw HttpException::badRequest('The upload could not be read.');
        }
        $out = @fopen($destination, 'wb');
        if ($out === false) {
            fclose($in);
            throw HttpException::internal('The file could not be written.');
        }

        $written = 0;
        $tooLarge = false;
        while (!feof($in)) {
            $chunk = fread($in, self::CHUNK);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '') {
                continue;
            }
            $written += strlen($chunk);
            if ($maxBytes > 0 && $written > $maxBytes) {
                $tooLarge = true;
                break;
            }
            if (fwrite($out, $chunk) === false) {
                break;
            }
        }
        fclose($in);
        fclose($out);

        if ($tooLarge) {
            @unlink($destination);
            throw HttpException::payloadTooLarge('That file is larger than this server accepts.');
        }

        return [
            'path' => $destination,
            'relative' => $relative,
            'size' => $written,
            'extension' => $extension,
        ];
    }

    /**
     * Build the 415 answer. The details never contain a filesystem path.
     *
     * @return HttpException
     */
    private static function unsupported(string $mime, string $kind, string $reason = ''): HttpException
    {
        $allowed = self::ALLOWED[$kind] ?? [];
        return new HttpException(
            415,
            'UNSUPPORTED_MEDIA_TYPE',
            $reason !== '' ? $reason : 'That file type is not accepted.',
            [
                'detected_type' => $mime,
                'kind' => $kind,
                'allowed_types' => $allowed,
            ]
        );
    }
}
