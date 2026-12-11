<?php

declare(strict_types=1);

namespace Anneal\Source;

use ReflectionClass;

final class Definition
{
    public static function of(ReflectionClass $class, ?string $root): array
    {
        if ($class->isInternal()) {
            $interfaces = $class->getInterfaceNames();
            sort($interfaces);
            $parent = $class->getParentClass();

            return [$class->getName() => ['internal' => true, 'interface' => $class->isInterface(),
                'trait' => $class->isTrait(), 'enum' => $class->isEnum(), 'instantiable' => $class->isInstantiable(),
                'parent' => $parent === false ? null : $parent->getName(), 'interfaces' => $interfaces]];
        }
        $file = $class->getFileName();
        $parent = $class->getParentClass();
        $traits = $class->getTraitNames();
        sort($traits);
        $interfaces = $class->getInterfaceNames();
        sort($interfaces);
        $entry = $root !== null && str_starts_with($file, $root.'/')
            ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file];
        $result = [$class->getName() => [...$entry, 'parent' => $parent === false ? null : $parent->getName(), 'traits' => $traits, 'interfaces' => $interfaces, 'instantiable' => $class->isInstantiable()]];
        if ($parent !== false) {
            $result += self::of($parent, $root);
        }
        foreach ($class->getInterfaces() as $interface) {
            $result += self::of($interface, $root);
        }
        foreach ($class->getTraits() as $trait) {
            $result += self::of($trait, $root);
        }
        ksort($result);

        return $result;
    }
}
