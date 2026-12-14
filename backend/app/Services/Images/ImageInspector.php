<?php

declare(strict_types=1);

namespace App\Services\Images;

use GdImage;

/**
 * Looks at a generated image the way a person would at a glance, using GD only:
 * a perceptual hash to spot two events with lookalike pictures, and a vibrancy reading
 * to spot dull, dark, grey or empty ones.
 */
class ImageInspector
{
    /** Bits in a perceptual hash: an 8x8 grid of brightness comparisons. */
    public const HASH_BITS = 64;

    /**
     * A 64-bit difference hash (dHash) as 16 hex characters. The picture is shrunk to 9x8 greys and each
     * pixel is compared with its right-hand neighbour, so re-encoding, resizing or small edits barely
     * change it while a different picture changes about half its bits.
     */
    public function perceptualHash(string $bytes): string
    {
        $image = $this->load($bytes);
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $image, 0, 0, 0, 0, 9, 8, imagesx($image), imagesy($image));

        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= $this->luma($small, $x, $y) > $this->luma($small, $x + 1, $y) ? '1' : '0';
            }
        }

        $hex = '';
        foreach (str_split($bits, 4) as $nibble) {
            $hex .= dechex((int) bindec($nibble));
        }

        return $hex;
    }

    /** How many of the 64 bits differ between two hashes: 0 is the same picture, about 32 unrelated ones. */
    public function distance(string $firstHash, string $secondHash): int
    {
        $distance = 0;
        foreach (str_split(strtolower($firstHash)) as $index => $nibble) {
            $distance += substr_count(decbin(hexdec($nibble) ^ hexdec($secondHash[$index] ?? '0')), '1');
        }

        return $distance;
    }

    /**
     * How lively the picture reads, from a 64x48 sample. Brightness is the mean luma (0-255);
     * colourfulness is Hasler and Süsstrunk's metric (under 15 is nearly grey, over 60 is vivid);
     * contrast is the luma standard deviation (low means a flat, empty frame).
     *
     * @return array{brightness: float, colourfulness: float, contrast: float}
     */
    public function vibrancy(string $bytes): array
    {
        $image = $this->load($bytes);
        $sample = imagecreatetruecolor(64, 48);
        imagecopyresampled($sample, $image, 0, 0, 0, 0, 64, 48, imagesx($image), imagesy($image));

        $lumas = $redGreen = $yellowBlue = [];
        for ($y = 0; $y < 48; $y++) {
            for ($x = 0; $x < 64; $x++) {
                $rgb = imagecolorat($sample, $x, $y);
                [$red, $green, $blue] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
                $lumas[] = 0.299 * $red + 0.587 * $green + 0.114 * $blue;
                $redGreen[] = $red - $green;
                $yellowBlue[] = 0.5 * ($red + $green) - $blue;
            }
        }

        return [
            'brightness' => round($this->mean($lumas), 1),
            'colourfulness' => round(
                sqrt($this->deviation($redGreen) ** 2 + $this->deviation($yellowBlue) ** 2)
                + 0.3 * sqrt($this->mean($redGreen) ** 2 + $this->mean($yellowBlue) ** 2),
                1,
            ),
            'contrast' => round($this->deviation($lumas), 1),
        ];
    }

    private function load(string $bytes): GdImage
    {
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw new \InvalidArgumentException('The image could not be read for inspection.');
        }

        return $image;
    }

    private function luma(GdImage $image, int $x, int $y): float
    {
        $rgb = imagecolorat($image, $x, $y);

        return 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
    }

    /** @param list<float|int> $values */
    private function mean(array $values): float
    {
        return array_sum($values) / max(1, count($values));
    }

    /** @param list<float|int> $values */
    private function deviation(array $values): float
    {
        $mean = $this->mean($values);

        return sqrt($this->mean(array_map(fn (float|int $value): float => ($value - $mean) ** 2, $values)));
    }
}
