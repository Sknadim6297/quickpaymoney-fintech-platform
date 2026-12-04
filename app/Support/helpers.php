<?php

if (! function_exists('versioned_asset')) {
    /**
     * Generate a public asset URL with a filemtime cache-buster.
     */
    function versioned_asset(string $path): string
    {
        $relative = ltrim(str_replace('\\', '/', $path), '/');
        $url = asset($relative);
        $fullPath = public_path($relative);

        if (! is_file($fullPath)) {
            return $url;
        }

        $version = (string) filemtime($fullPath);

        return $url.(str_contains($url, '?') ? '&' : '?').'v='.$version;
    }
}
