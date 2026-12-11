<?php

declare(strict_types=1);

namespace Anneal\Source;

use ReflectionClass;

final class Metadata
{
    private static array $classes = [];

    public static function reset(): void
    {
        self::$classes = [];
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
        ksort($files);
        ksort($external);

        return ['files' => $files, 'external' => $external];
    }
}
