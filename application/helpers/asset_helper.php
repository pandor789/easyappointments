<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.3.0
 * ---------------------------------------------------------------------------- */

/**
 * Assets URL helper function.
 *
 * This function will create an asset file URL that includes a cache busting parameter in order
 * to invalidate the browser cache in case of an update.
 *
 * @param string $uri Relative URI (just like the one used in the base_url helper).
 * @param string|null $protocol Valid URI protocol.
 *
 * @param bool $minify Use the compiled variant for legacy assets.
 * @return string Returns the final asset URL.
 */
function asset_url(string $uri = '', ?string $protocol = null, bool $minify = true): string
{
    $debug = config('debug');

    if ($minify && str_contains(basename($uri), '.js') && !str_contains(basename($uri), '.min.js') && !$debug) {
        $uri = str_replace('.js', '.min.js', $uri);
    }

    if ($minify && str_contains(basename($uri), '.css') && !str_contains(basename($uri), '.min.css') && !$debug) {
        $uri = str_replace('.css', '.min.css', $uri);
    }

    // The application version can stay identical across downstream builds.
    // Fingerprint the actual served file (including the production minified variant)
    // so stale JavaScript never survives a change of content.
    $token = (string) config('cache_busting_token');
    $assets = realpath(FCPATH . 'assets');
    $file = realpath(FCPATH . ltrim($uri, '/'));
    if ($assets !== false && $file !== false && str_starts_with($file, $assets . DIRECTORY_SEPARATOR) &&
        is_file($file) && is_readable($file)) {
        $digest = hash_file('sha256', $file);
        if ($digest !== false) {
            $token .= '-' . substr($digest, 0, 20);
        }
    }

    return base_url($uri . '?' . $token, $protocol);
}
