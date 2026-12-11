<?php

declare(strict_types=1);

namespace Anneal\Support;

use Anneal\Runtime\Artifact;
use RuntimeException;

final class BuildStore
{
    public const MARKER = "Anneal generated artifact\n";

    public static function publish(string $root, string $output, array $files, array $manifest): void
    {
        $target = Filesystem::within($root, $output);
        self::locked($root, $target, static function () use ($root, $target, $files, $manifest): void {
            if (file_exists($target) || is_link($target)) {
                throw new RuntimeException('Output exists; verify it or clean it explicitly before rebuilding.');
            }
            $stage = $root.'/.anneal-staging-'.bin2hex(random_bytes(8));
            if (! mkdir($stage, 0700)) {
                throw new RuntimeException('Cannot create staging directory.');
            }
            try {
                // Ignore contents before writing any application material, even
                // when a separate Git process runs during compilation.
                Filesystem::write($stage.'/.gitignore', "*\n");
                foreach ($files as $path => $source) {
                    Filesystem::write($stage.'/'.$path, $source);
                }
                Filesystem::write($stage.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                Filesystem::write($stage.'/.anneal-build', self::MARKER);
                Artifact::verify($stage, $root);
                if (! is_dir(dirname($target))) {
                    mkdir(dirname($target), 0700, true);
                }
                if (file_exists($target) || ! rename($stage, $target)) {
                    throw new RuntimeException('Cannot atomically publish generated build.');
                }
            } finally {
                if (is_dir($stage)) {
                    Filesystem::remove($stage);
                }
            }
        });
    }

    public static function clean(string $root, string $output): void
    {
        $target = Filesystem::within($root, $output);
        self::locked($root, $target, static function () use ($target): void {
            if (! is_file($target.'/.anneal-build') || file_get_contents($target.'/.anneal-build') !== self::MARKER) {
                throw new RuntimeException('Refusing to remove a directory without Anneal ownership marker.');
            }
            Filesystem::remove($target);
        });
    }

    private static function locked(string $root, string $target, callable $callback): void
    {
        Filesystem::within($root, substr($target, strlen($root) + 1).'.lock');
        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0700, true);
        }
        $lock = fopen($target.'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open build lock.');
        }
        chmod($target.'.lock', 0600);
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another compiler process owns this build.');
            }
            $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        // Keep the inode stable so waiting/new processes cannot lock different files.
    }
}
