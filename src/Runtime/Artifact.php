<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Anneal\Compiler\Compiler;
use Anneal\Support\Filesystem;
use Composer\Autoload\ClassLoader;
use RuntimeException;

final class Artifact
{
    public static function activate(string $directory, bool $autoloadFramework = true): array
    {
        $manifest = self::verify($directory, autoloadFramework: $autoloadFramework);
        $root = dirname($directory, $manifest['project_depth']);
        self::activateRoot($root);

        return $manifest;
    }

    /** Explicit immutable deployment contract: trust files without verification scans. */
    public static function activateImmutable(string $directory, array $header): array
    {
        if (! in_array('release.immutable', $header['intrinsics'] ?? [], true)) {
            throw new RuntimeException('Immutable activation requires the explicit release.immutable contract.');
        }
        $root = dirname($directory, $header['project_depth']);
        self::checkHeader($header, $root);
        self::activateRoot($root);

        return $header;
    }

    public static function verify(string $directory, ?string $projectRoot = null, bool $autoloadFramework = true): array
    {
        $manifest = json_decode(file_get_contents($directory.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $root = $projectRoot ?? dirname($directory, $manifest['project_depth']);
        self::checkHeader($manifest, $root);
        foreach ($manifest['framework'] as $class => $expected) {
            if ($autoloadFramework) {
                $file = (class_exists($class) || trait_exists($class)) ? (new \ReflectionClass($class))->getFileName() : false;
            } elseif (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
                $file = (new \ReflectionClass($class))->getFileName();
            } else {
                $source = $manifest['framework_sources'][$class] ?? null;
                if (! is_array($source)) {
                    throw new RuntimeException('Build framework source location is missing.');
                }
                $file = isset($source['project']) ? Filesystem::within($root, $source['project']) : ($source['external'] ?? false);
            }
            $file = self::originalFrameworkFile($class, $file, $manifest, $root, $directory);
            if ($file === false || $file === null || ! is_file($file) || hash_file('sha256', $file) !== $expected) {
                throw new RuntimeException('Build is stale: framework implementation changed.');
            }
        }
        $current = Filesystem::files($root, $manifest['sources'], $manifest['output']);
        if (array_keys($current) !== array_keys($manifest['inputs'])) {
            throw new RuntimeException('Build is stale: source files were added or removed.');
        }
        foreach ($manifest['inputs'] as $path => $expected) {
            $source = Filesystem::within($root, $path);
            if (! is_file($source) || hash_file('sha256', $source) !== $expected) {
                throw new RuntimeException('Build is stale: source changed: '.$path);
            }
        }
        foreach ($manifest['provenance']['files'] as $path => $expected) {
            $source = Filesystem::within($root, $path);
            if (! is_file($source) || hash_file('sha256', $source) !== $expected) {
                throw new RuntimeException('Build is stale: metadata input changed: '.$path);
            }
        }
        foreach ($manifest['provenance']['external_files'] as $file => $expected) {
            if (! is_file($file) || hash_file('sha256', $file) !== $expected) {
                throw new RuntimeException('Build is stale: external metadata file changed.');
            }
        }
        $externalHashes = [];
        foreach ($manifest['provenance']['external'] as $class => $expected) {
            $file = self::originalFrameworkFile($class, self::externalFile($class), $manifest, $root, $directory);
            if ($file === null) {
                throw new RuntimeException('Build metadata dependency cannot be located.');
            }
            $externalHashes[$file] ??= hash_file('sha256', $file);
            if ($externalHashes[$file] !== $expected) {
                throw new RuntimeException('Build is stale: metadata dependency changed.');
            }
        }
        $lock = is_file($root.'/composer.lock') ? hash_file('sha256', $root.'/composer.lock') : null;
        if ($manifest['lock'] !== $lock) {
            throw new RuntimeException('Build is stale: Composer lock changed.');
        }
        $composer = is_file($root.'/composer.json') ? hash_file('sha256', $root.'/composer.json') : null;
        if ($manifest['composer'] !== $composer) {
            throw new RuntimeException('Build is stale: Composer metadata changed.');
        }
        foreach ($manifest['artifacts'] as $path => $expected) {
            if (! is_file($directory.'/'.$path) || hash_file('sha256', $directory.'/'.$path) !== $expected) {
                throw new RuntimeException('Generated artifact changed: '.$path);
            }
        }

        return $manifest;
    }

    private static function originalFrameworkFile(string $class, string|false|null $file, array $manifest, string $root, string $directory): string|false|null
    {
        $overlay = $manifest['framework_overlays'][$class] ?? null;
        if ($overlay !== null && $file === $directory.'/'.$overlay['file']) {
            return isset($overlay['original']['project']) ? Filesystem::within($root, $overlay['original']['project']) : $overlay['original']['external'];
        }

        return $file;
    }

    private static function checkHeader(array $manifest, string $root): void
    {
        if (($manifest['format'] ?? null) !== Compiler::FORMAT || ($manifest['compiler'] ?? null) !== Compiler::VERSION) {
            throw new RuntimeException('Build format/compiler changed; recompile the application.');
        }
        if (($manifest['php'] ?? null) !== PHP_VERSION) {
            throw new RuntimeException('Build PHP version changed; compile with the deployment runtime.');
        }
        if (($manifest['int_size'] ?? null) !== PHP_INT_SIZE) {
            throw new RuntimeException('Build integer width changed; compile with the deployment runtime.');
        }
        if (! hash_equals($manifest['location'], hash('sha256', $root))) {
            throw new RuntimeException('Build location changed; compile in the final release path.');
        }
    }

    private static function activateRoot(string $root): void
    {
        if (defined('Anneal\\Generated\\PROJECT_ROOT') && constant('Anneal\\Generated\\PROJECT_ROOT') !== $root) {
            throw new RuntimeException('A different generated application is already active.');
        }
        if (! defined('Anneal\\Generated\\PROJECT_ROOT')) {
            define('Anneal\\Generated\\PROJECT_ROOT', $root);
        }
    }

    private static function externalFile(string $class): ?string
    {
        // Avoid autoloading original application classes before the overlay.
        if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
            $file = (new \ReflectionClass($class))->getFileName();

            return $file !== false && is_file($file) ? $file : null;
        }
        if (class_exists(ClassLoader::class, false)) {
            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                $file = $loader->findFile($class);
                if ($file !== false && is_file($file)) {
                    return $file;
                }
            }
        }

        return null;
    }
}
