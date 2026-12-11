<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Metadata;
use Anneal\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionClass;

/** Constructor wiring must prove the helpers it replaces, not just their owner. */
final class DependencyProtocol
{
    public static function supported(): bool
    {
        try {
            if (! ClassResolutionPolicy::boundOnlyForDefaults()) {
                return false;
            }
            $dependencies = <<<'SOURCE'
protected function resolveDependencies(array $dependencies) {
    $results = [];
    foreach ($dependencies as $dependency) {
        if ($this->hasParameterOverride($dependency)) { $results[] = $this->getParameterOverride($dependency); continue; }
        $result = null;
        if (! is_null($attribute = \Illuminate\Container\Util::getContextualAttributeFromDependency($dependency))) { $result = $this->resolveFromAttribute($attribute, $dependency); }
        $result ??= is_null($className = \Illuminate\Container\Util::getParameterClassName($dependency)) ? $this->resolvePrimitive($dependency) : $this->resolveClass($dependency, $className);
        $this->fireAfterResolvingAttributeCallbacks($dependency->getAttributes(), $result);
        if ($dependency->isVariadic()) { $results = array_merge($results, $result); } else { $results[] = $result; }
    }
    return $results;
}
SOURCE;
            $container = 'Illuminate\\Container\\Container';
            if (! NativeMethod::matches(NativeMethod::read($container, 'resolveDependencies'), $dependencies, str_replace('resolveFromAttribute($attribute, $dependency)', 'resolveFromAttribute($attribute)', $dependencies))) {
                return false;
            }
            $recipes = [
                'resolvePrimitive' => 'protected function resolvePrimitive(\\ReflectionParameter $parameter) { if (! is_null($concrete = $this->getContextualConcrete(\'$\'.$parameter->getName()))) { return \\Illuminate\\Container\\Util::unwrapIfClosure($concrete, $this); } if ($parameter->isDefaultValueAvailable()) { return $parameter->getDefaultValue(); } if ($parameter->isVariadic()) { return []; } if ($parameter->hasType() && $parameter->allowsNull()) { return null; } $this->unresolvablePrimitive($parameter); }',
                'resolveVariadicClass' => 'protected function resolveVariadicClass(\\ReflectionParameter $parameter) { $className = \\Illuminate\\Container\\Util::getParameterClassName($parameter); $abstract = $this->getAlias($className); if (! is_array($concrete = $this->getContextualConcrete($abstract))) { return $this->make($className); } return array_map(fn ($abstract) => $this->resolve($abstract), $concrete); }',
                'unresolvablePrimitive' => 'protected function unresolvablePrimitive(\\ReflectionParameter $parameter) { $message = "Unresolvable dependency resolving [$parameter] in class {$parameter->getDeclaringClass()->getName()}"; throw new \\Illuminate\\Contracts\\Container\\BindingResolutionException($message); }',
            ];
            foreach ($recipes as $method => $recipe) {
                if (! NativeMethod::matches(NativeMethod::read($container, $method), $recipe)) {
                    return false;
                }
            }
            $util = 'Illuminate\\Container\\Util';
            foreach ((new NodeFinder)->findInstanceOf(Syntax::file((new ReflectionClass($util))->getFileName()), Node\Stmt\Declare_::class) as $declaration) {
                foreach ($declaration->declares as $entry) {
                    if ($entry->key->toString() !== 'strict_types' || ! $entry->value instanceof Node\Scalar\Int_ || ! in_array($entry->value->value, [0, 1], true)) {
                        return false;
                    }
                }
            }
            $helpers = [
                'getParameterClassName' => 'public static function getParameterClassName($parameter) { $type = $parameter->getType(); if (! $type instanceof \\ReflectionNamedType || $type->isBuiltin()) { return null; } $name = $type->getName(); if (! is_null($class = $parameter->getDeclaringClass())) { if ($name === \'self\') { return $class->getName(); } if ($name === \'parent\' && $parent = $class->getParentClass()) { return $parent->getName(); } } return $name; }',
                'getContextualAttributeFromDependency' => 'public static function getContextualAttributeFromDependency($dependency) { return $dependency->getAttributes(\\Illuminate\\Contracts\\Container\\ContextualAttribute::class, \\ReflectionAttribute::IS_INSTANCEOF)[0] ?? null; }',
            ];
            foreach ($helpers as $method => $recipe) {
                if (! NativeMethod::matches(NativeMethod::read($util, $method), $recipe)) {
                    return false;
                }
            }
            Metadata::useClass(new ReflectionClass($util));

            return true;
        } catch (\LogicException|\ReflectionException) {
            return false;
        }
    }
}
