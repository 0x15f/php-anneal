<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use Elide\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Resolve immutable attribute locations; native callers still instantiate attributes live. */
final class FormRequestAttributeRecipe
{
    private const BASE = 'Illuminate\\Foundation\\Http\\FormRequest';

    public static function supported(): bool
    {
        if (! class_exists(self::BASE)) {
            return false;
        }
        $class = new ReflectionClass(self::BASE);
        if ($class->getName() !== self::BASE || ! $class->hasMethod('nearestClassWithAttribute')) {
            return false;
        }
        $file = $class->getFileName();
        if ($file === false) {
            return false;
        }
        // A method-body match does not prove its lexical execution policy.
        // Eliding reflection would also elide ticks declared outside the method.
        $nodes = Syntax::file($file);
        $finder = new NodeFinder;
        if ($finder->findFirst($nodes, static fn (Node $node): bool => $node instanceof Node\Expr\Include_ || $node instanceof Node\Expr\Eval_
            || $node instanceof Node\Stmt\HaltCompiler || ($node instanceof Node\Stmt\Class_ && $node->isAnonymous())) !== null) {
            return false;
        }
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\Declare_::class) as $declaration) {
            foreach ($declaration->declares as $entry) {
                if ($entry->key->toString() !== 'strict_types' || ! $entry->value instanceof Node\Scalar\Int_
                    || ! in_array($entry->value->value, [0, 1], true)) {
                    return false;
                }
            }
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
