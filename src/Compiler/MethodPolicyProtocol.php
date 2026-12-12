<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Metadata;
use ReflectionClass;

/** Installed call semantics, selected by method syntax rather than framework version. */
final class MethodPolicyProtocol
{
    public static function capture(string $boundMethod = 'Illuminate\\Container\\BoundMethod', string $container = 'Illuminate\\Container\\Container'): array
    {
        try {
            $dependency = NativeMethod::read($boundMethod, 'addDependencyForCallParameter');
            $current = self::DEPENDENCY;
            $withoutOptionalClassDefault = str_replace(self::OPTIONAL_CLASS_DEFAULT, '', $current);
            $oneArgumentAttributes = str_replace('resolveFromAttribute($attribute, $parameter)', 'resolveFromAttribute($attribute)', $withoutOptionalClassDefault);
            $currentOneArgumentAttributes = str_replace('resolveFromAttribute($attribute, $parameter)', 'resolveFromAttribute($attribute)', $current);
            $optionalClassDefaults = NativeMethod::matches($dependency, $current, $currentOneArgumentAttributes);
            if (! $optionalClassDefaults && ! NativeMethod::matches($dependency, $withoutOptionalClassDefault, $oneArgumentAttributes)) {
                return [];
            }
            $call = NativeMethod::read($container, 'call');
            $cleanupOnFailure = NativeMethod::matches($call, self::CALL_FINALLY);
            if (! $cleanupOnFailure && ! NativeMethod::matches($call, self::CALL_SUCCESS)) {
                return [];
            }
            Metadata::useClass(new ReflectionClass($boundMethod));
            Metadata::useClass(new ReflectionClass($container));

            return ['optional_class_defaults' => $optionalClassDefaults, 'cleanup_on_failure' => $cleanupOnFailure];
        } catch (\LogicException|\ReflectionException) {
            return [];
        }
    }

    private const OPTIONAL_CLASS_DEFAULT = <<<'PHP'
        } elseif ($parameter->isDefaultValueAvailable() && ! $container->bound($className)) {
            $pendingDependencies[] = $parameter->getDefaultValue();
PHP;

    private const DEPENDENCY = <<<'PHP'
protected static function addDependencyForCallParameter($container, $parameter, array &$parameters, &$dependencies) {
    $pendingDependencies = [];
    if (array_key_exists($paramName = $parameter->getName(), $parameters)) {
        $pendingDependencies[] = $parameters[$paramName];
        unset($parameters[$paramName]);
    } elseif ($attribute = \Illuminate\Container\Util::getContextualAttributeFromDependency($parameter)) {
        $pendingDependencies[] = $container->resolveFromAttribute($attribute, $parameter);
    } elseif (! is_null($className = \Illuminate\Container\Util::getParameterClassName($parameter))) {
        if (array_key_exists($className, $parameters)) {
            $pendingDependencies[] = $parameters[$className];
            unset($parameters[$className]);
        } elseif ($parameter->isVariadic()) {
            $variadicDependencies = $container->make($className);
            $pendingDependencies = array_merge($pendingDependencies, is_array($variadicDependencies) ? $variadicDependencies : [$variadicDependencies]);
        } elseif ($parameter->isDefaultValueAvailable() && ! $container->bound($className)) {
            $pendingDependencies[] = $parameter->getDefaultValue();
        } else {
            $pendingDependencies[] = $container->make($className);
        }
    } elseif ($parameter->isDefaultValueAvailable()) {
        $pendingDependencies[] = $parameter->getDefaultValue();
    } elseif (! $parameter->isOptional() && ! array_key_exists($paramName, $parameters)) {
        $message = "Unable to resolve dependency [{$parameter}] in class {$parameter->getDeclaringClass()->getName()}";
        throw new \Illuminate\Contracts\Container\BindingResolutionException($message);
    }
    foreach ($pendingDependencies as $dependency) {
        $container->fireAfterResolvingAttributeCallbacks($parameter->getAttributes(), $dependency);
    }
    $dependencies = array_merge($dependencies, $pendingDependencies);
}
PHP;

    private const CALL_FINALLY = <<<'PHP'
public function call($callback, array $parameters = [], $defaultMethod = null) {
    $pushedToBuildStack = false;
    if (($className = $this->getClassForCallable($callback)) && ! in_array($className, $this->buildStack, true)) {
        $this->buildStack[] = $className;
        $pushedToBuildStack = true;
    }
    try {
        return \Illuminate\Container\BoundMethod::call($this, $callback, $parameters, $defaultMethod);
    } finally {
        if ($pushedToBuildStack) { array_pop($this->buildStack); }
    }
}
PHP;

    private const CALL_SUCCESS = <<<'PHP'
public function call($callback, array $parameters = [], $defaultMethod = null) {
    $pushedToBuildStack = false;
    if (($className = $this->getClassForCallable($callback)) && ! in_array($className, $this->buildStack, true)) {
        $this->buildStack[] = $className;
        $pushedToBuildStack = true;
    }
    $result = \Illuminate\Container\BoundMethod::call($this, $callback, $parameters, $defaultMethod);
    if ($pushedToBuildStack) { array_pop($this->buildStack); }
    return $result;
}
PHP;
}
