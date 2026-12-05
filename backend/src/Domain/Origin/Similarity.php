<?php
declare(strict_types=1);

namespace App\Domain\Origin;

/**
 * Text and image similarity primitives used by the origin (provenance) system.
 *
 * The module needs two very different comparisons:
 *
 *  - Images are compared through a 64 bit perceptual hash (pHash). Two hashes
 *    that describe the same picture differ in a handful of bits, so the
 *    distance is measured with a Hamming distance and a threshold of <= 10.
 *
 *  - Texts are compared through a normalised token stream. The text is
 *    normalised (case, diacritics, punctuation and whitespace are noise when
 *    looking for a copy), turned into overlapping word shingles, and hashed
 *    into a simhash. Two estimates are combined:
 *
 *      * the fraction of matching simhash bits (robust against small edits),
 *      * a minhash/Jaccard estimate over the shingle sets (robust against
 *        reordered sentences).
 *
 * Everything here is pure and side effect free so it can be unit tested and
 * reused by the workers.
 */
final class Similarity
{
    /** Number of bits in a perceptual hash. */
    public const HASH_BITS = 64;

    /** Maximum Hamming distance that still counts as "the same picture". */
    public const PHASH_MAX_DISTANCE = 10;

    /** Words per shingle. */
    public const SHINGLE_SIZE = 3;

    /** Number of minhash permutations used for the Jaccard estimate. */
    public const MINHASH_PERMUTATIONS = 64;

    /**
     * The score is the share of the content the two texts have in common.
     * Two estimators are combined:
     *
     *  - the Dice coefficient over the words - this is what the threshold
     *    is calibrated on ("three quarters of the words are the same"),
     *  - the minhash/Jaccard estimate over the shingle sets - this catches
     *    copies whose sentences were reordered.
     *
     * The simhash is not part of the score itself: it is order insensitive
     * and therefore too forgiving (two unrelated English texts already
     * share about 70% of their simhash bits). It is used to narrow the
     * candidates down and is reported as a diagnostic.
     */
    private const WEIGHT_OVERLAP = 1.0;
    private const WEIGHT_CONTAINMENT = 1.0;
    private const WEIGHT_JACCARD = 1.0;

    /** @var array<int,array<int,int>> */
    private static array $minhashSeeds = [];

    /* ------------------------------------------------------------------ */
    /* Text normalisation                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Reduce a text to its comparable form.
     *
     * Case, diacritics, punctuation and repeated whitespace carry no meaning
     * when we are looking for a copy, so they are removed before any hashing
     * happens. Two texts that differ only in punctuation therefore produce
     * the same normalised string and the same content hash.
     */
    public static function normalise(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        // Lowercase with multibyte support so accented letters survive.
        $text = mb_strtolower($text, 'UTF-8');

        // Strip diacritics: NFD splits the accent from the base letter, the
        // combining marks are then dropped.
        if (class_exists('\Normalizer')) {
            $normalised = \Normalizer::normalize($text, \Normalizer::FORM_D);
            if (is_string($normalised)) {
                $text = $normalised;
            }
        }
        $text = preg_replace('/\p{Mn}+/u', '', $text) ?? $text;

        // Everything that is not a letter, a digit or a space becomes a space.
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;

        // Collapse whitespace.
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Split a normalised text into its words.
     *
     * @return string[]
     */
    public static function tokens(string $text): array
    {
        $normalised = self::normalise($text);
        if ($normalised === '') {
            return [];
        }
        $parts = preg_split('/\s+/u', $normalised) ?: [];
        return array_values(array_filter($parts, static fn(string $t): bool => $t !== ''));
    }

    /**
     * Build the overlapping word shingles of a text.
     *
     * A text shorter than the shingle size yields one shingle so that short
     * texts still have a comparable representation.
     *
     * @return string[]
     */
    public static function shingles(string $text, int $size = self::SHINGLE_SIZE): array
    {
        $size = max(1, $size);
        $tokens = self::tokens($text);
        if ($tokens === []) {
            return [];
        }
        if (count($tokens) < $size) {
            return [implode(' ', $tokens)];
        }

        $out = [];
        $count = count($tokens);
        for ($i = 0; $i <= $count - $size; $i++) {
            $out[] = implode(' ', array_slice($tokens, $i, $size));
        }
        return array_values(array_unique($out));
    }

    /* ------------------------------------------------------------------ */
    /* Hashing                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * 64 bit simhash of a text.
     *
     * Every token contributes to every bit of the hash; the bit is set when
     * the token weight is positive. The result is returned as a 16 character
     * lower-case hex string so it can be stored in a plain TEXT column and
     * compared with SQL.
     */
    public static function simhash(string $text): string
    {
        $tokens = self::tokens($text);
        if ($tokens === []) {
            return str_repeat('0', 16);
        }

        $vector = array_fill(0, self::HASH_BITS, 0.0);
        foreach (array_count_values($tokens) as $token => $weight) {
            $hash = self::hash64($token);
            for ($bit = 0; $bit < self::HASH_BITS; $bit++) {
                $isSet = ($hash >> $bit) & 1;
                $vector[$bit] += $isSet === 1 ? $weight : -$weight;
            }
        }

        $out = 0;
        for ($bit = 0; $bit < self::HASH_BITS; $bit++) {
            if ($vector[$bit] > 0) {
                $out |= (1 << $bit);
            }
        }
        return str_pad(dechex($out), 16, '0', STR_PAD_LEFT);
    }

    /**
     * A stable 62 bit hash of a string.
     *
     * Two CRC32 runs with different salts are combined into one 62 bit
     * value. CRC32 is used because it is a native C function: the minhash
     * signature needs thousands of hashes per comparison and a cryptographic
     * hash would dominate the request time.
     */
    private static function hash64(string $value): int
    {
        $low = crc32($value) & 0xFFFFFFFF;
        $high = crc32($value . "\x00jiso") & 0x3FFFFFFF;
        return (($high << 32) | $low) & 0x3FFFFFFFFFFFFFFF;
    }

    /**
     * Hamming distance between two hex encoded 64 bit hashes.
     *
     * Accepts the hex strings produced by simhash()/the image fingerprinter
     * and also raw binary strings. Different lengths are compared over the
     * common prefix, which keeps the function total.
     */
    public static function hammingDistance(string $a, string $b): int
    {
        $a = self::toBinary($a);
        $b = self::toBinary($b);

        $length = min(strlen($a), strlen($b));
        $distance = 0;
        for ($i = 0; $i < $length; $i++) {
            $distance += self::popcount(ord($a[$i]) ^ ord($b[$i]));
        }
        // Bytes that only exist in the longer hash count as different bits.
        $distance += abs(strlen($a) - strlen($b)) * 8;
        return $distance;
    }

    /** Popcount of a single byte. */
    private static function popcount(int $byte): int
    {
        $count = 0;
        while ($byte !== 0) {
            $byte &= $byte - 1;
            $count++;
        }
        return $count;
    }

    /** Convert a hex hash (or a raw hash) into its binary representation. */
    private static function toBinary(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[0-9a-fA-F]+$/', $value) === 1 && strlen($value) % 2 === 0) {
            $binary = @hex2bin($value);
            if ($binary !== false) {
                return $binary;
            }
        }
        return $value;
    }

    /* ------------------------------------------------------------------ */
    /* Set similarity                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Jaccard index of two shingle sets (|A ∩ B| / |A ∪ B|).
     *
     * @param string[] $a
     * @param string[] $b
     */
    public static function jaccard(array $a, array $b): float
    {
        $setA = array_fill_keys($a, true);
        $setB = array_fill_keys($b, true);
        if ($setA === [] && $setB === []) {
            return 0.0;
        }
        $union = array_unique(array_merge(array_keys($setA), array_keys($setB)));
        if ($union === []) {
            return 0.0;
        }
        $intersection = 0;
        foreach ($union as $value) {
            if (isset($setA[$value]) && isset($setB[$value])) {
                $intersection++;
            }
        }
        return $intersection / count($union);
    }

    /**
     * Containment of the smaller set in the larger one
     * (|A ∩ B| / min(|A|, |B|)).
     *
     * Two texts of very different length cannot be compared with the Dice
     * coefficient - a long text that contains a short one completely would
     * only score 0.5. Containment catches that case: "the whole original is
     * in there".
     *
     * @param string[] $a
     * @param string[] $b
     */
    public static function containment(array $a, array $b): float
    {
        $setA = array_fill_keys($a, true);
        $setB = array_fill_keys($b, true);
        if ($setA === [] || $setB === []) {
            return 0.0;
        }
        $intersection = 0;
        foreach ($setA as $value => $_) {
            if (isset($setB[$value])) {
                $intersection++;
            }
        }
        $smaller = min(count($setA), count($setB));
        return $smaller === 0 ? 0.0 : $intersection / $smaller;
    }

    /**
     * Dice coefficient of two shingle sets (2|A ∩ B| / (|A| + |B|)).
     *
     * @param string[] $a
     * @param string[] $b
     */
    public static function dice(array $a, array $b): float
    {
        $setA = array_fill_keys($a, true);
        $setB = array_fill_keys($b, true);
        if ($setA === [] || $setB === []) {
            return 0.0;
        }
        $intersection = 0;
        foreach ($setA as $value => $_) {
            if (isset($setB[$value])) {
                $intersection++;
            }
        }
        $total = count($setA) + count($setB);
        return $total === 0 ? 0.0 : (2 * $intersection) / $total;
    }

    /**
     * Minhash signature of a shingle set.
     *
     * The signature is a fixed number of "minimum hashes" - one per
     * permutation - and can be compared with another signature to estimate
     * the Jaccard index without shipping the whole set around.
     *
     * @param string[] $shingles
     * @return int[]
     */
    public static function minhash(array $shingles, int $permutations = self::MINHASH_PERMUTATIONS): array
    {
        $permutations = max(1, min($permutations, 256));
        if ($shingles === []) {
            return array_fill(0, $permutations, PHP_INT_MAX);
        }

        $signature = [];
        for ($i = 0; $i < $permutations; $i++) {
            $seed = self::permutationSeed($i);
            $minimum = PHP_INT_MAX;
            foreach ($shingles as $shingle) {
                $value = self::hash64($shingle . ':' . $seed);
                if ($value < $minimum) {
                    $minimum = $value;
                }
            }
            $signature[] = $minimum;
        }
        return $signature;
    }

    /**
     * Estimate the Jaccard index of two shingle sets from their minhash
     * signatures.
     *
     * @param int[] $signatureA
     * @param int[] $signatureB
     */
    public static function minhashEstimate(array $signatureA, array $signatureB): float
    {
        $length = min(count($signatureA), count($signatureB));
        if ($length === 0) {
            return 0.0;
        }
        $equal = 0;
        for ($i = 0; $i < $length; $i++) {
            if ($signatureA[$i] === $signatureB[$i]) {
                $equal++;
            }
        }
        return $equal / $length;
    }

    /**
     * Deterministic permutation seeds (a 31 bit linear congruential generator
     * keeps the signature reproducible across requests and hosts).
     *
     * @return int[]
     */
    private static function permutationSeeds(): array
    {
        if (self::$minhashSeeds !== []) {
            return self::$minhashSeeds;
        }
        $state = 0x1F123BB5;
        for ($i = 0; $i < self::MINHASH_PERMUTATIONS; $i++) {
            // 31 bit LCG - the product still fits into a signed 64 bit int.
            $state = (int) (($state * 1103515245 + 12345) & 0x7FFFFFFF);
            self::$minhashSeeds[] = $state;
        }
        return self::$minhashSeeds;
    }

    private static function permutationSeed(int $index): int
    {
        $seeds = self::permutationSeeds();
        return $seeds[$index % count($seeds)];
    }

    /* ------------------------------------------------------------------ */
    /* Combined score                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Similarity of two texts as a number between 0.0 and 1.0.
     *
     * 1.0 means "the same words", 0.0 means "nothing in common". The score
     * is the share of the content the two texts have in common, so the
     * threshold of the settings registry can be read as a percentage of
     * copied content.
     */
    public static function textSimilarity(string $a, string $b): float
    {
        $normalisedA = self::normalise($a);
        $normalisedB = self::normalise($b);

        if ($normalisedA === '' || $normalisedB === '') {
            return 0.0;
        }
        if ($normalisedA === $normalisedB) {
            return 1.0;
        }

        // 1. How many of the words are the same (the calibrated estimate).
        $tokensA = self::tokens($normalisedA);
        $tokensB = self::tokens($normalisedB);
        $overlapScore = self::dice($tokensA, $tokensB);

        // 2. How much of the shorter text is contained in the longer one -
        //    that catches "the original plus a lot of new text".
        $containmentScore = self::containment($tokensA, $tokensB);

        // 3. The minhash estimate over the shingle sets - it recognises
        //    copies whose sentences were reordered.
        $jaccardScore = self::minhashEstimate(
            self::minhash(self::shingles($normalisedA)),
            self::minhash(self::shingles($normalisedB))
        );

        $score = max(
            self::WEIGHT_OVERLAP * $overlapScore,
            self::WEIGHT_CONTAINMENT * $containmentScore,
            self::WEIGHT_JACCARD * $jaccardScore
        );

        return max(0.0, min(1.0, $score));
    }

    /**
     * The fraction of matching simhash bits of two texts.
     *
     * This is a diagnostic, not the score: the simhash ignores the order of
     * the words, so two unrelated texts already share about 70% of their
     * bits. It is used to narrow the candidate list down quickly.
     */
    public static function structureSimilarity(string $a, string $b): float
    {
        $distance = self::hammingDistance(self::simhash($a), self::simhash($b));
        $score = 1.0 - ($distance / self::HASH_BITS);
        return max(0.0, min(1.0, $score));
    }

    /**
     * Similarity of two images given their perceptual hashes.
     *
     * The result is expressed as a 0..1 score; the raw Hamming distance is
     * returned as well because the origin system reports it verbatim.
     *
     * @return array{distance:int,similarity:float}
     */
    public static function phashSimilarity(string $phashA, string $phashB): array
    {
        $distance = self::hammingDistance($phashA, $phashB);
        $similarity = 1.0 - ($distance / self::HASH_BITS);
        return [
            'distance' => $distance,
            'similarity' => max(0.0, min(1.0, $similarity)),
        ];
    }

    /**
     * True when two perceptual hashes describe (practically) the same image.
     */
    public static function isSameImage(string $phashA, string $phashB, int $maxDistance = self::PHASH_MAX_DISTANCE): bool
    {
        return self::hammingDistance($phashA, $phashB) <= $maxDistance;
    }
}
