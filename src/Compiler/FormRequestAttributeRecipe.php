<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Resolve immutable attribute locations; native callers still instantiate attributes live. */
final class FormRequestAttributeRecipe
{
    private const BASE = 'Illuminate\\Foundation\\Http\\FormRequest';

    public static function supported(): bool
    {
        if (! class_exists(self::BASE) || ! (new ReflectionClass(self::BASE))->hasMethod('nearestClassWithAttribute')) {
            return false;
        }

        return hash('sha256', (new Standard)->prettyPrint([NativeMethod::read(self::BASE, 'nearestClassWithAttribute')])) === 'f0e10aef79d18ea6f55da7c6530f5d73c8575f817c6b1690569056db737dc790';
    }

    public static function prefix(array $classes, string $root): array
    {
        $body = '';
        foreach (array_unique($classes) as $name) {
            try {
                $class = new ReflectionClass($name);
            } catch (\ReflectionException) {
                continue;
            }
            if (! $class->isSubclassOf(self::BASE) || ! StableClass::supports($class)
                || $class->getMethod('nearestClassWithAttribute')->getDeclaringClass()->getName() !== self::BASE) {
                continue;
            }
            $namespace = 'Illuminate\\Foundation\\Http\\Attributes\\';
            $cases = [
                [[$namespace.'StopOnFirstFailure'], ['stopOnFirstFailure']],
                [[$namespace.'RedirectTo', $namespace.'RedirectToRoute'], ['redirect', 'redirectRoute', 'redirectAction']],
                [[$namespace.'ErrorBag'], ['errorBag']],
                [[$namespace.'FailOnUnknownFields'], []],
            ];
            $body .= 'case '.var_export($class->getName(), true).':'."\n";
            $definition = var_export(Definition::of($class, $root), true);
            $body .= 'if (! ($__elide_identity[$__elide_class] ??= \\Elide\\Runtime\\DefinitionPlan::accepts($__elide_class, '.$definition.'))) { break; }';
            foreach ($cases as [$attributes, $properties]) {
                $owner = self::nearest($class, $attributes, $properties);
                $body .= 'if ($attributes === '.var_export($attributes, true).' && $properties === '.var_export($properties, true).') { return '.($owner === null ? 'null' : 'new \\ReflectionClass('.var_export($owner, true).')').'; }'."\n";
            }
            $body .= 'break;'."\n";
            Metadata::useClass($class);
        }
        if ($body === '') {
            return [];
        }

        return GeneratedSyntax::method('protected function prefix() { static $__elide_identity = []; $__elide_class = \\get_class($this); switch ($__elide_class) {'.$body.'} }')->stmts;
    }

    private static function nearest(ReflectionClass $class, array $attributes, array $properties): ?string
    {
        do {
            foreach ($attributes as $attribute) {
                if ($class->getAttributes($attribute) !== []) {
                    return $class->getName();
                }
            }
            foreach ($properties as $property) {
                if ($class->hasProperty($property) && $class->getProperty($property)->class === $class->name) {
                    return null;
                }
            }
        } while (($class = $class->getParentClass()) && $class->name !== self::BASE);

        return null;
    }
}
