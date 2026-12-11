<?php

declare(strict_types=1);

namespace Anneal\Source;

use ReflectionClass;

final class Metadata
{
    private static array $classes = [];

    private static array $files = [];

    public static function useFile(string $file): void
    {
        self::$files[$file] = Syntax::digest($file);
    }

    public static function reset(): void
    {
        self::$classes = [];
        self::$files = [];
    }

    public static function useClass(ReflectionClass $class): void
    {
        if ($class->isInternal()) {
            return;
        }
        $file = $class->getFileName();
        if ($file === false || ! is_file($file)) {
            throw new \LogicException('Compiled metadata must have a stable source file.');
        }
        self::$classes[$class->getName()] = ['file' => $file, 'hash' => Syntax::digest($file)];
        if (($parent = $class->getParentClass()) !== false) {
            self::useClass($parent);
        }
        foreach ($class->getInterfaces() as $interface) {
            self::useClass($interface);
        }
        foreach ($class->getTraits() as $trait) {
            self::useClass($trait);
        }
    }

    public static function provenance(string $root, array $inputs): array
    {
        $files = [];
        $external = [];
        foreach (self::$classes as $class => $entry) {
            if (str_starts_with($entry['file'], $root.'/')) {
                $relative = substr($entry['file'], strlen($root) + 1);
                if (isset($inputs[$relative])) {
                    if ($inputs[$relative] !== $entry['hash']) {
                        throw new \RuntimeException('Metadata source changed during compilation.');
                    }
                } else {
                    $files[$relative] = $entry['hash'];
                }
            } else {
                $external[$class] = $entry['hash'];
            }
        }
        $externalFiles = [];
        foreach (self::$files as $file => $hash) {
            if (str_starts_with($file, $root.'/')) {
                $relative = substr($file, strlen($root) + 1);
                if (isset($inputs[$relative]) && $inputs[$relative] !== $hash) {
                    throw new \RuntimeException('Metadata source changed during compilation.');
                }
                if (! isset($inputs[$relative])) {
                    $files[$relative] = $hash;
                }
            } else {
                $externalFiles[$file] = $hash;
            }
        }
        ksort($externalFiles);
        ksort($files);
        ksort($external);

        return ['files' => $files, 'external' => $external, 'external_files' => $externalFiles];
    }
}
