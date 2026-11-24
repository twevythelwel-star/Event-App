<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Cache-busting URLs for the static assets in public/ (CSS, JS, icons, images).
 *
 * Every stylesheet and script tag should use @vasset('css/...') (or AssetVersion::url()): the file's modified
 * time is appended as ?v=, so a deploy that changes a file gives it a new URL and browsers and CDNs fetch the
 * new copy instead of a stale cached one. Files served through the media routes already carry their own ?v=
 * (see App\Support\ResponsiveImage); this is for the handful of first-party static files.
 */
final class AssetVersion
{
    /** Modified times are read once per path per request (a layout asks for the same file more than once). */
    private static array $versions = [];

    /** asset($path) with a ?v=<filemtime> version, or plain asset() when the file is not on disk. */
    public static function url(string $path): string
    {
        $url = asset($path);
        if (! array_key_exists($path, self::$versions)) {
            $file = public_path(ltrim($path, '/'));
            self::$versions[$path] = is_file($file) ? (string) filemtime($file) : null;
        }

        return self::$versions[$path] === null ? $url : $url.'?v='.self::$versions[$path];
    }
}
