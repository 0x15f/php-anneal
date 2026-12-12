<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use ReflectionClass;
use ReflectionNamedType;

final class ControllerCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes, ?string $root = null): string
    {
        $cases = [];
        $definitions = [];
        if (! (new ReflectionClass('Illuminate\\Container\\Container'))->hasMethod('fireAfterResolvingAttributeCallbacks')) {
            $classes = [];
            $this->diagnostics[] = new Diagnostic('controllers', 'fallback', 'attribute callbacks', 'Installed container has no attribute callback API; route dependency resolution remains native.');
        }
        foreach (array_unique($classes) as $class) {
            try {
                $reflection = new ReflectionClass($class);
            } catch (\ReflectionException) {
                continue;
            }
            if (! $reflection->isInstantiable() || $reflection->isAnonymous() || $reflection->getFileName() === false || ! is_file($reflection->getFileName()) || ! StableClass::supports($reflection)) {
                continue;
            }
            $class = $reflection->getName();
            $definition = Definition::of($reflection, $root);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isStatic() || $method->isConstructor() || $method->isDestructor() || $method->isAbstract()

                    || (str_starts_with($method->getName(), '__') && $method->getName() !== '__invoke')) {
                    continue;
                }
                $body = [];
                $attributed = false;
                foreach ($method->getParameters() as $key => $parameter) {
                    $type = $parameter->getType();
                    if ($parameter->getAttributes() !== []) {
                        $attributed = true;
                        $body[] = '                $elideParameter = $elideParameters['.$key.'];'."\n".
                            '                $elideInstance = $this->transformDependency($elideParameter, $parameters, $skippableValue);'."\n".
                            '                if ($elideInstance !== $skippableValue) {'."\n".
                            '                    $injected++; $this->spliceIntoParameters($parameters, '.$key.', $elideInstance);'."\n".
                            '                } elseif (! isset($values['.$key.' - $injected]) && $elideParameter->isDefaultValueAvailable()) {'."\n".
                            '                    $this->spliceIntoParameters($parameters, '.$key.', $elideParameter->getDefaultValue());'."\n                }\n".
                            '                $this->container->fireAfterResolvingAttributeCallbacks($elideParameter->getAttributes(), $elideInstance);';

                        continue;
                    }
                    $body[] = '                $elideInstance = $skippableValue;';
                    try {
                        $defaultCode = $parameter->isDefaultValueAvailable() ? DefaultExpression::for($parameter) : 'null';
                    } catch (\LogicException|\ReflectionException $error) {
                        $this->diagnostics[] = new Diagnostic('controllers', 'fallback', $class.'::'.$method->getName(), $error->getMessage());

                        continue 2;
                    }
                    $fallback = $parameter->isDefaultValueAvailable()
                        ? 'if (! isset($values['.$key.' - $injected])) { $this->spliceIntoParameters($parameters, '.$key.', '.$defaultCode.'); }' : '';
                    if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                        $name = $type->getName();
                        if ($name === 'self') {
                            $name = $parameter->getDeclaringClass()->getName();
                        } elseif ($name === 'parent') {
                            $name = ($parent = $parameter->getDeclaringClass()->getParentClass()) === false ? 'parent' : $parent->getName();
                        }
                        $typeKey = $name === 'parent' ? var_export($name, true) : '\\'.$name.'::class';
                        $value = $parameter->isDefaultValueAvailable() ? '($elideEnum ? '.$defaultCode.' : null)' : '$this->container->make('.$typeKey.')';
                        $body[] = '                if (! $this->alreadyInParameters('.$typeKey.', $parameters)) {'."\n".
                            '                    $elideEnum = \\Elide\\Runtime\\RouteParameters::isEnum('.$typeKey.');'."\n".
                            '                    $elideInstance = '.$value.';'."\n".
                            '                    $this->spliceIntoParameters($parameters, '.$key.', $elideInstance); $injected++;'."\n".
                            '                }'.($fallback === '' ? '' : ' else { '.$fallback.' }');
                    } elseif ($fallback !== '') {
                        $body[] = '                '.$fallback;
                    }
                    $body[] = '                $this->container->fireAfterResolvingAttributeCallbacks([], $elideInstance);';
                }
                $key = $class.'::'.$method->getName();
                if (! isset($definitions[$class])) {
                    Metadata::useClass($reflection);
                    $definitions[$class] = $definition;
                }
                $cases[$key] = '            case '.var_export($key, true).':'."\n".
                    '                if (! (self::$__elideDefinitions[$instance::class] ??= \\Elide\\Runtime\\DefinitionPlan::accepts($instance::class, \\Elide\\Generated\\ControllerDefinitions::TYPES[$instance::class]))) { return parent::resolveClassMethodDependencies($parameters, $instance, $method); }'."\n".
                    '                $values = array_values($parameters); $injected = 0; $skippableValue = new \\stdClass;'."\n".
                    ($attributed ? '                $elideParameters = (new \\ReflectionMethod($instance, $method))->getParameters();'."\n" : '').
                    implode("\n", $body)."\n".
                    '                return $parameters;';
                $this->diagnostics[] = new Diagnostic('controllers', 'compiled', $key,
                    'Route dependency metadata compiled; route model bindings and container resolution retained.');
            }
        }
        ksort($cases);
        ksort($definitions);
        $dispatcher = new ReflectionClass('Illuminate\\Routing\\ControllerDispatcher');
        Metadata::useClass($dispatcher);

        return "<?php\n\nnamespace Elide\\Generated;\n\n".
            "final class ControllerDefinitions\n{\n".
            '    public const TYPES = '.var_export($definitions, true).";\n".
            '    public const DISPATCHER = '.var_export(Definition::of($dispatcher, $root), true).";\n}\n\n".
            "class ControllerDispatcher extends \\Illuminate\\Routing\\ControllerDispatcher\n{\n".
            '    private static array $__elideRoutePolicies = [];'."\n".
            '    private static array $__elideDefinitions = [];'."\n".
            '    protected function resolveClassMethodDependencies(array $parameters, $instance, $method)'."\n    {\n".
            '        if (! (self::$__elideRoutePolicies[static::class] ??= \\Elide\\Runtime\\RouteParameters::stock($this, ControllerDefinitions::DISPATCHER))) { return parent::resolveClassMethodDependencies($parameters, $instance, $method); }'."\n".
            '        switch ($instance::class.\'::\'.$method) {'."\n".implode("\n", $cases)."\n        }\n".
            '        return parent::resolveClassMethodDependencies($parameters, $instance, $method);'."\n    }\n}\n";
    }
}
