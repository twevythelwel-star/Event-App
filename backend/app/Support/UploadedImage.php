<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\UploadedFile;

/** Small uploaded images (profile photos, organizer logos), checked by content and re-encoded before storing. */
final class UploadedImage
{
    /**
     * Verify an uploaded image by its content, downscale it to $maxEdge pixels
     * (never upscaling) and re-encode it, which drops metadata and any payload.
     *
     * @return array{bytes: string, ext: string}|string The image, or a message for the user.
     */
    public static function reencode(UploadedFile $file, int $maxEdge): array|string
    {
        $info = @getimagesize($file->getRealPath());
        $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        if ($info === false || ! isset($extensions[$info[2]])) {
            return 'Upload a JPEG, PNG or WebP image.';
        }

        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($source === false) {
            return 'The image could not be read.';
        }

        $scale = min(1, $maxEdge / max(imagesx($source), imagesy($source)));
        $w = max(1, (int) round(imagesx($source) * $scale));
        $h = max(1, (int) round(imagesy($source) * $scale));
        $resized = imagecreatetruecolor($w, $h);
        if ($info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_WEBP) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
        }
        imagecopyresampled($resized, $source, 0, 0, 0, 0, $w, $h, imagesx($source), imagesy($source));

        ob_start();
        match ($info[2]) {
            IMAGETYPE_JPEG => imagejpeg($resized, null, 85),
            IMAGETYPE_PNG => imagepng($resized, null, 6),
            default => imagewebp($resized, null, 85),
        };
        $bytes = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($resized);

        return ['bytes' => $bytes, 'ext' => $extensions[$info[2]]];
    }
}
