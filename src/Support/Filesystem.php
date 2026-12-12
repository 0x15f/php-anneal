<?php

declare(strict_types=1);

namespace Anneal\Support;

use RuntimeException;

final class Filesystem
{
    public static function within(string $root, string $relative): string
    {
        $root = realpath($root) ?: throw new RuntimeException('Project directory does not exist.');
        $path = $root.'/'.$relative;
        // Resolve existing ancestors too, so an output symlink cannot escape.
        $ancestor = $path;
        while (true) {
            while (! file_exists($ancestor) && ! is_link($ancestor)) {
                $parent = dirname($ancestor);
                if ($parent === $ancestor) {
                    throw new RuntimeException('Cannot resolve project path.');
                }
                $ancestor = $parent;
            }
            $resolved = realpath($ancestor);
            if ($resolved !== false) {
                break;
            }
            // A competing cleaner can remove an observed ancestor before
            // realpath(). Only a vanished path may move to its parent.
            clearstatcache(true, $ancestor);
            if (file_exists($ancestor) || is_link($ancestor)) {
                throw new RuntimeException('Path escapes the project directory.');
            }
            $parent = dirname($ancestor);
            if ($parent === $ancestor) {
                throw new RuntimeException('Cannot resolve project path.');
            }
            $ancestor = $parent;
        }
        if ($resolved !== $root && ! str_starts_with($resolved, $root.'/')) {
            throw new RuntimeException('Path escapes the project directory.');
        }

        return $path;
    }

    public static function write(string $path, string $contents): void
    {
        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0700, true) && ! is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create output directory.');
        }
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write output file.');
        }
        chmod($path, 0600);
    }

    public static function files(string $root, array $sources, string $output): array
    {
        $files = [];
        foreach ($sources as $source) {
            $path = self::within($root, $source);
            if (! is_dir($path)) {
                throw new RuntimeException('Source directory does not exist: '.$source);
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root) + 1);
                if ($relative === $output || str_starts_with($relative, $output.'/')
                    || preg_match('~(^|/)(vendor|\.git|node_modules)/~', $relative)) {
                    continue;
                }
                self::within($root, $relative);
                $files[$relative] = file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (new \FilesystemIterator($path) as $child) {
                self::remove($child->getPathname());
            }
            rmdir($path);
        }
    }
}
