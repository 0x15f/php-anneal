<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use PhpParser\Node;
use ReflectionClass;
use ReflectionException;

/** Elide pure root lookup calls only for a live warm array entry. */
final class FacadeRootRecipe
{
    private const BASE = 'Illuminate\\Support\\Facades\\Facade';

    public static function supported(): bool
    {
        return class_exists(self::BASE)
            && NativeMethod::matches(NativeMethod::read(self::BASE, 'getFacadeRoot'), <<<'SOURCE'
public static function getFacadeRoot()
{
    return static::resolveFacadeInstance(static::getFacadeAccessor());
}
SOURCE)
            && NativeMethod::matches(NativeMethod::read(self::BASE, 'resolveFacadeInstance'), <<<'SOURCE'
protected static function resolveFacadeInstance($name)
{
    if (isset(static::$resolvedInstance[$name])) {
        return static::$resolvedInstance[$name];
    }
    if (static::$app) {
        if (static::$cached) {
            return static::$resolvedInstance[$name] = static::$app[$name];
        }
        return static::$app[$name];
    }
}
SOURCE);
    }

    /** Replace the original `$instance = static::getFacadeRoot()` statement. */
    public static function statements(array $classes, string $root): array
    {
        if (! self::supported()) {
            return [];
        }
        $arms = [];
        foreach (array_unique($classes) as $name) {
            try {
                $class = new ReflectionClass($name);
            } catch (ReflectionException) {
                continue;
            }
            if (! $class->isSubclassOf(self::BASE) || ! StableClass::supports($class)
                || $class->getMethod('getFacadeRoot')->getDeclaringClass()->getName() !== self::BASE
                || $class->getMethod('resolveFacadeInstance')->getDeclaringClass()->getName() !== self::BASE) {
                continue;
            }
            $accessor = $class->getMethod('getFacadeAccessor');
            if (! $accessor->isStatic() || $accessor->returnsReference() || $accessor->getNumberOfParameters() !== 0) {
                continue;
            }
            $method = NativeMethod::read($class->getName(), 'getFacadeAccessor');
            if (count($method->stmts ?? []) !== 1 || ! $method->stmts[0] instanceof Node\Stmt\Return_
                || ! $method->stmts[0]->expr instanceof Node\Scalar\String_) {
                continue;
            }
            $key = var_export($method->stmts[0]->expr->value, true);
            $literal = var_export($class->getName(), true);
            $definition = var_export(Definition::of($class, $root), true);
            $arms[] = $literal.' => (($__elideFacadeRoots['.$literal.'] ??= \\Elide\\Runtime\\DefinitionPlan::accepts('.$literal.', '.$definition.'))'
                .' && \\is_array(static::$resolvedInstance) && isset(static::$resolvedInstance['.$key.'])'
                .' ? static::$resolvedInstance['.$key.'] : static::getFacadeRoot())';
            Metadata::useClass($class);
        }
        if ($arms === []) {
            return [];
        }

        return GeneratedSyntax::method('public static function dispatch() { static $__elideFacadeRoots = []; $instance = match (static::class) { '.implode(', ', $arms).', default => static::getFacadeRoot() }; }')->stmts;
    }
}
