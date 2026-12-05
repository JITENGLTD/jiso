<?php
declare(strict_types=1);

namespace App\Domain\Media;

/**
 * Content hashing.
 *
 * sha256 identifies a file byte for byte - it is the identity used for the
 * "same file uploaded twice" check.
 *
 * The perceptual hash (pHash) identifies a *picture*: the DCT of the 8x8
 * low frequency block survives re-compression and rescaling, so a JPEG that was
 * converted to PNG still hashes (nearly) the same. It is used to find
 * re-uploads that are visually identical but not byte identical.
 */
final class Hashing
{
    /** Side of the square grey image the DCT is computed on. */
    public const PHASH_SIZE = 32;

    /** Side of the low frequency block that is kept (8x8 = 64 coefficients). */
    public const PHASH_BLOCK = 8;

    /** Number of bits in a pHash. */
    public const PHASH_BITS = 64;

    /** @var array<int,array<int,float>>|null cached cosine table of the DCT */
    private static ?array $cosine = null;

    /**
     * sha256 of a file, streamed so a large upload does not have to be held
     * in memory.
     */
    public static function sha256File(string $path): string
    {
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            return '';
        }
        return $hash;
    }

    public static function sha256String(string $data): string
    {
        return hash('sha256', $data);
    }

    /**
     * Hamming distance between two hexadecimal fingerprints.
     *
     * Returns PHP_INT_MAX when one of the two is not a valid fingerprint, so
     * an unreadable value can never look like a match.
     */
    public static function hamming(string $a, string $b): int
    {
        if ($a === '' || $b === '' || strlen($a) !== strlen($b)) {
            return PHP_INT_MAX;
        }
        $binaryA = @hex2bin($a);
        $binaryB = @hex2bin($b);
        if ($binaryA === false || $binaryB === false) {
            return PHP_INT_MAX;
        }
        $distance = 0;
        for ($i = 0, $len = strlen($binaryA); $i < $len; $i++) {
            $distance += substr_count($binaryA[$i] ^ $binaryB[$i], '1');
        }
        return $distance;
    }

    /**
     * Perceptual hash of a GD image.
     *
     * The image is scaled to 32x32 grey, transformed with a 2D DCT-II and the
     * 8x8 low frequency block is compared against its own median: every
     * coefficient above the median becomes a 1 bit.
     */
    public static function phashOf(\GdImage $image): string
    {
        $size = self::PHASH_SIZE;
        $grey = imagecreatetruecolor($size, $size);
        if ($grey === false) {
            return '';
        }
        imagealphablending($grey, false);
        imagesavealpha($grey, false);
        $black = imagecolorallocate($grey, 0, 0, 0);
        if ($black !== false) {
            imagefilledrectangle($grey, 0, 0, $size, $size, $black);
        }
        $srcW = imagesx($image);
        $srcH = imagesy($image);
        if ($srcW <= 0 || $srcH <= 0) {
            imagedestroy($grey);
            return '';
        }
        imagecopyresampled($grey, $image, 0, 0, 0, 0, $size, $size, $srcW, $srcH);

        // Read the luminance of every pixel.
        $pixels = [];
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $rgb = imagecolorat($grey, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $pixels[$y][$x] = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            }
        }
        imagedestroy($grey);

        $cosine = self::cosineTable();
        $block = self::PHASH_BLOCK;

        // First pass: transform every row, keep the lowest frequencies only.
        $rows = [];
        for ($y = 0; $y < $size; $y++) {
            for ($v = 0; $v < $block; $v++) {
                $sum = 0.0;
                for ($x = 0; $x < $size; $x++) {
                    $sum += $pixels[$y][$x] * $cosine[$v][$x];
                }
                $rows[$y][$v] = $sum * ($v === 0 ? sqrt(1.0 / $size) : sqrt(2.0 / $size));
            }
        }

        // Second pass: transform the columns, which yields the 2D DCT.
        $coefficients = [];
        for ($u = 0; $u < $block; $u++) {
            for ($v = 0; $v < $block; $v++) {
                $sum = 0.0;
                for ($y = 0; $y < $size; $y++) {
                    $sum += $rows[$y][$v] * $cosine[$u][$y];
                }
                $coefficients[$u][$v] = $sum * ($u === 0 ? sqrt(1.0 / $size) : sqrt(2.0 / $size));
            }
        }

        // The median is taken over the block without the DC term, which only
        // carries the average brightness.
        $values = [];
        for ($u = 0; $u < $block; $u++) {
            for ($v = 0; $v < $block; $v++) {
                if ($u === 0 && $v === 0) {
                    continue;
                }
                $values[] = $coefficients[$u][$v];
            }
        }
        if ($values === []) {
            return '';
        }
        sort($values);
        $median = $values[intdiv(count($values), 2)];

        // Every coefficient becomes one bit, most significant bit first.
        $bits = '';
        for ($u = 0; $u < $block; $u++) {
            for ($v = 0; $v < $block; $v++) {
                $bits .= $coefficients[$u][$v] > $median ? '1' : '0';
            }
        }
        $hex = '';
        foreach (str_split($bits, 4) as $nibble) {
            $hex .= dechex(bindec($nibble));
        }
        return $hex;
    }

    /**
     * Pre-computed cosine table of the DCT-II (row/column independent).
     *
     * @return array<int,array<int,float>>
     */
    private static function cosineTable(): array
    {
        if (self::$cosine !== null) {
            return self::$cosine;
        }
        $size = self::PHASH_SIZE;
        $table = [];
        for ($u = 0; $u < $size; $u++) {
            for ($x = 0; $x < $size; $x++) {
                $table[$u][$x] = cos(((2 * $x + 1) * $u * M_PI) / (2 * $size));
            }
        }
        self::$cosine = $table;
        return $table;
    }
}
