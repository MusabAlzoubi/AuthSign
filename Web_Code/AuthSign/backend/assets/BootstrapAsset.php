<?php

declare(strict_types=1);

namespace backend\assets;

use backend\components\Ui;

/**
 * Bootstrap 5.3.8 (Composer twbs/bootstrap, MIT) for the dashboard: CSS only, no
 * Bootstrap or jQuery JavaScript.
 *
 * The files are copied once, at `composer install` / `composer update`, to
 * backend/web/vendor/bootstrap-<version>/ (git-ignored). The URL depends on the
 * version only, so every dashboard node behind the load balancer serves the same
 * path: no per-node asset hash, no write into the web root at run time (the code
 * tree can be mounted read-only), no CDN.
 */
final class BootstrapAsset
{
    public const VERSION = '5.3.8';
    public const DIR = 'vendor/bootstrap-' . self::VERSION;

    /** Copied from vendor/twbs/bootstrap (paths relative to it). */
    private const FILES = [
        'dist/css/bootstrap.min.css' => 'css/bootstrap.min.css',
        'dist/css/bootstrap.min.css.map' => 'css/bootstrap.min.css.map',
        'dist/css/bootstrap.rtl.min.css' => 'css/bootstrap.rtl.min.css',
        'dist/css/bootstrap.rtl.min.css.map' => 'css/bootstrap.rtl.min.css.map',
        'LICENSE' => 'LICENSE',
    ];

    /** The stylesheet for the page direction (the official RTL build for Arabic). */
    public static function cssUrl(bool $rtl): string
    {
        return Ui::url('/' . self::DIR . '/css/bootstrap' . ($rtl ? '.rtl' : '') . '.min.css');
    }

    /**
     * Copy the pinned Bootstrap files into backend/web. Refuses a different installed
     * version, so the URL and the files never disagree.
     *
     * @return string the directory written
     */
    public static function publish(string $appRoot): string
    {
        $src = $appRoot . '/vendor/twbs/bootstrap';
        $package = json_decode((string) @file_get_contents($src . '/package.json'), true);
        $installed = is_array($package) ? (string) ($package['version'] ?? '') : '';
        if ($installed !== self::VERSION) {
            throw new \RuntimeException('twbs/bootstrap ' . self::VERSION . ' expected in vendor/, found ' . ($installed === '' ? 'none' : $installed) . '.');
        }
        $dst = $appRoot . '/backend/web/' . self::DIR;
        foreach (self::FILES as $from => $to) {
            $target = $dst . '/' . $to;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
                throw new \RuntimeException('Cannot create ' . dirname($target));
            }
            if (!copy($src . '/' . $from, $target . '.tmp') || !rename($target . '.tmp', $target)) {
                throw new \RuntimeException('Cannot copy ' . $from);
            }
            chmod($target, 0644);
        }

        return $dst;
    }
}
