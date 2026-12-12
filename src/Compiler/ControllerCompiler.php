<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Definition;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use ReflectionClass;
use ReflectionNamedType;

final class ControllerCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes, ?string $root = null): string
    {
        $cases = [];
        $definitions = [];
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
                        $body[] = '                $annealParameter = $annealParameters['.$key.'];'."\n".
                            '                $annealInstance = $this->transformDependency($annealParameter, $parameters, $skippableValue);'."\n".
                            '                if ($annealInstance !== $skippableValue) {'."\n".
                            '                    $injected++; $this->spliceIntoParameters($parameters, '.$key.', $annealInstance);'."\n".
                            '                } elseif (! isset($values['.$key.' - $injected]) && $annealParameter->isDefaultValueAvailable()) {'."\n".
                            '                    $this->spliceIntoParameters($parameters, '.$key.', $annealParameter->getDefaultValue());'."\n                }\n".
                            '                $this->container->fireAfterResolvingAttributeCallbacks($annealParameter->getAttributes(), $annealInstance);';

                        continue;
                    }
                    $body[] = '                $annealInstance = $skippableValue;';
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
                        $value = $parameter->isDefaultValueAvailable() ? '($annealEnum ? '.$defaultCode.' : null)' : '$this->container->make('.$typeKey.')';
                        $body[] = '                if (! $this->alreadyInParameters('.$typeKey.', $parameters)) {'."\n".
                            '                    $annealEnum = \\Anneal\\Runtime\\RouteParameters::isEnum('.$typeKey.');'."\n".
                            '                    $annealInstance = '.$value.';'."\n".
                            '                    $this->spliceIntoParameters($parameters, '.$key.', $annealInstance); $injected++;'."\n".
                            '                }'.($fallback === '' ? '' : ' else { '.$fallback.' }');
                    } elseif ($fallback !== '') {
                        $body[] = '                '.$fallback;
                    }
                    $body[] = '                $this->container->fireAfterResolvingAttributeCallbacks([], $annealInstance);';
                }
                $key = $class.'::'.$method->getName();
                if (! isset($definitions[$class])) {
                    Metadata::useClass($reflection);
                    $definitions[$class] = $definition;
                }
                $cases[$key] = '            case '.var_export($key, true).':'."\n".
                    '                if (! (self::$__annealDefinitions[$instance::class] ??= \\Anneal\\Runtime\\DefinitionPlan::accepts($instance::class, \\Anneal\\Generated\\ControllerDefinitions::TYPES[$instance::class]))) { return parent::resolveClassMethodDependencies($parameters, $instance, $method); }'."\n".
                    '                $values = array_values($parameters); $injected = 0; $skippableValue = new \\stdClass;'."\n".
                    ($attributed ? '                $annealParameters = (new \\ReflectionMethod($instance, $method))->getParameters();'."\n" : '').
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

        return "<?php\n\nnamespace Anneal\\Generated;\n\n".
            "final class ControllerDefinitions\n{\n".
            '    public const TYPES = '.var_export($definitions, true).";\n".
            '    public const DISPATCHER = '.var_export(Definition::of($dispatcher, $root), true).";\n}\n\n".
            "class ControllerDispatcher extends \\Illuminate\\Routing\\ControllerDispatcher\n{\n".
            '    private static array $__annealRoutePolicies = [];'."\n".
            '    private static array $__annealDefinitions = [];'."\n".
            '    protected function resolveClassMethodDependencies(array $parameters, $instance, $method)'."\n    {\n".
            '        if (! (self::$__annealRoutePolicies[static::class] ??= \\Anneal\\Runtime\\RouteParameters::stock($this, ControllerDefinitions::DISPATCHER))) { return parent::resolveClassMethodDependencies($parameters, $instance, $method); }'."\n".
            '        switch ($instance::class.\'::\'.$method) {'."\n".implode("\n", $cases)."\n        }\n".
            '        return parent::resolveClassMethodDependencies($parameters, $instance, $method);'."\n    }\n}\n";
    }
}
