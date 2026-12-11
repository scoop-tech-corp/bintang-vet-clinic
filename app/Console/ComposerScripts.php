<?php

namespace App\Console;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;

/**
 * Composer script callbacks that run inside the Composer process.
 *
 * Hostinger disables proc_open, so `@php artisan ...` scripts (which Composer
 * runs as a separate process) fail there. These callbacks do the same work
 * without spawning a process.
 */
class ComposerScripts
{
    /**
     * Rebuild bootstrap/cache/packages.php, like `php artisan package:discover`.
     */
    public static function discoverPackages(): void
    {
        $basePath = dirname(__DIR__, 2);

        $manifestPath = $basePath . '/bootstrap/cache/packages.php';

        (new PackageManifest(new Filesystem, $basePath, $manifestPath))->build();

        echo 'Discovered packages: ' . implode(', ', array_keys(require $manifestPath)) . PHP_EOL;
    }
}
