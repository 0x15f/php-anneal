<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Definition;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use ReflectionClass;
use ReflectionNamedType;

final class MethodCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes, ?string $root = null): string
    {
        $cases = [];
        $definitions = [];
        $policy = new \ReflectionMethod('Illuminate\\Container\\BoundMethod', 'addDependencyForCallParameter');
        $policySource = implode('', array_slice(file($policy->getFileName()), $policy->getStartLine() - 1, $policy->getEndLine() - $policy->getStartLine() + 1));
        $optionalClassDefaults = preg_match('/isDefaultValueAvailable\\(\\)\\s*&&\\s*!\\s*\\$container->bound\\(/', $policySource) === 1;
        $callPolicy = new \ReflectionMethod('Illuminate\\Container\\Container', 'call');
        $callSource = implode('', array_slice(file($callPolicy->getFileName()), $callPolicy->getStartLine() - 1, $callPolicy->getEndLine() - $callPolicy->getStartLine() + 1));
        $cleanupOnFailure = str_contains($callSource, 'finally');
        $callbackPolicy = CallbackPolicy::forContainer(['getClassForCallable', 'hasMethodBinding', 'callMethodBinding']);
        if ($callbackPolicy === []) {
            $this->diagnostics[] = new Diagnostic('methods', 'fallback', 'attribute-callback-policy', 'Empty callback behavior is not proven; method calls retain native resolution.');
        }
        foreach ($callbackPolicy === [] ? [] : array_unique($classes) as $class) {
            try {
                $reflection = new ReflectionClass($class);
            } catch (\ReflectionException) {
                continue;
            }
            if ($reflection->isAnonymous() || $reflection->getFileName() === false || ! is_file($reflection->getFileName()) || ! StableClass::supports($reflection)) {
                $this->diagnostics[] = new Diagnostic('methods', 'fallback', $class, 'Dynamic declarations retain their original method resolution.');

                continue;
            }
            $class = $reflection->getName();
            $definition = Definition::of($reflection, $root);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->isDestructor()
                    || $method->isAbstract() || $method->returnsReference()
                    || (str_starts_with($method->getName(), '__') && $method->getName() !== '__invoke')) {
                    continue;
                }
                $instructions = [];
                $attributed = false;
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    if ($parameter->getAttributes() !== []) {
                        $attributed = true;
                        $instructions[] = '                    \\Anneal\\Runtime\\MethodParameters::append($this, $annealParameters['.$parameter->getPosition().'], $remaining, $arguments);';

                        continue;
                    }
                    $dependency = $type instanceof ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;
                    if ($dependency === 'self') {
                        $dependency = $parameter->getDeclaringClass()->getName();
                    } elseif ($dependency === 'parent') {
                        $dependency = ($parent = $parameter->getDeclaringClass()->getParentClass()) === false ? 'parent' : $parent->getName();
                    }
                    try {
                        $default = $parameter->isDefaultValueAvailable() ? DefaultExpression::for($parameter) : null;
                    } catch (\ReflectionException|\LogicException $error) {
                        $this->diagnostics[] = new Diagnostic('methods', 'fallback', $class.'::'.$method->getName(), $error->getMessage());

                        continue 2;
                    }
                    $name = var_export($parameter->getName(), true);
                    $instruction = '                    if (array_key_exists('.$name.', $remaining)) {'."\n".
                        '                        $arguments[] = $remaining['.$name.']; unset($remaining['.$name.']);'."\n";
                    if ($dependency !== null) {
                        $key = $dependency === 'parent' ? var_export($dependency, true) : '\\'.$dependency.'::class';
                        $instruction .= '                    } elseif (array_key_exists('.$key.', $remaining)) {'."\n".
                            '                        $arguments[] = $remaining['.$key.']; unset($remaining['.$key.']);'."\n";
                        $value = '$this->make('.$key.')';
                        if ($default !== null && $optionalClassDefaults) {
                            $value = '($this->bound('.$key.') ? '.$value.' : '.$default.')';
                        }
                    } else {
                        $value = $default ?? 'throw new \\Illuminate\\Contracts\\Container\\BindingResolutionException('.var_export('Unable to resolve dependency ['.$parameter.'] in class '.$parameter->getDeclaringClass()->getName(), true).')';
                    }
                    if ($parameter->isVariadic() && $dependency !== null) {
                        $instructions[] = $instruction.'                    } else {'."\n".
                            '                        $variadic = $this->make('.$key.');'."\n".
                            '                        $arguments = array_merge($arguments, is_array($variadic) ? $variadic : [$variadic]);'."\n".
                            '                    }';
                    } elseif ($parameter->isVariadic()) {
                        $instructions[] = $instruction.'                    }';
                    } else {
                        $instructions[] = $instruction.'                    } else { $arguments[] = '.$value.'; }';
                    }
                }
                $key = $class.'::'.$method->getName();
                if (! isset($definitions[$class])) {
                    Metadata::useClass($reflection);
                    $definitions[$class] = $definition;
                }
                $cases[$key] = '            case '.var_export($key, true).':'."\n".
                    ($method->isStatic() ? '' : '                if (! is_object($callback[0])) { return $this->__annealCallFallback($annealOriginalCallback, $callback, $parameters, $defaultMethod, $annealMode === 1); }'."\n").
                    '                if (! \\Anneal\\Runtime\\DefinitionPlan::accepts($annealClass, \\Anneal\\Generated\\MethodDefinitions::TYPES[$annealClass])) { return $this->__annealCallFallback($annealOriginalCallback, $callback, $parameters, $defaultMethod, $annealMode === 1); }'."\n".
                    '                $class = \\'.$method->getDeclaringClass()->getName().'::class;'."\n".
                    '                $pushed = $annealMode !== 1 && ! in_array($class, $this->buildStack, true);'."\n".
                    '                if ($pushed) { $this->buildStack[] = $class; }'."\n".
                    ($cleanupOnFailure ? '' : '                $completed = false;'."\n").
                    '                try {'."\n".
                    '                    $remaining = $parameters; $arguments = [];'."\n".
                    ($attributed ? '                    $annealParameters = (new \\ReflectionMethod(\\'.$class.'::class, '.var_export($method->getName(), true).'))->getParameters();'."\n" : '').
                    implode("\n", $instructions)."\n".
                    ($attributed ? '                    unset($annealParameters);'."\n" : '').
                    '                    '.($cleanupOnFailure ? 'return ' : '$result = ').'$callback[0]'.($method->isStatic() ? '::' : '->').$method->getName().'(...array_values(array_merge($arguments, array_values($remaining))));'."\n".
                    ($cleanupOnFailure ? '' : '                    $completed = true; return $result;'."\n").
                    '                }'."\n".
                    '                finally { if ($pushed'.($cleanupOnFailure ? '' : ' && $completed').') { array_pop($this->buildStack); } }';
                $this->diagnostics[] = new Diagnostic('methods', 'compiled', $key,
                    'Method parameters compiled with declaring-class context, named/type overrides and defaults; receiver-specific method bindings remain dynamic.');
            }
        }
        ksort($cases);
        ksort($definitions);

        return "<?php\n\nnamespace Anneal\\Generated;\n\nfinal class MethodDefinitions\n{\n".
            '    public const TYPES = '.var_export($definitions, true).";\n".
            '    public const CALLBACKS = '.var_export($callbackPolicy, true).";\n}\n\ntrait CallsServices\n{\n".
            '    private static array $__annealCallCallbacks = [];'."\n".
            '    public function call($callback, array $parameters = [], $defaultMethod = null)'."\n    {\n".
            '        if (! (self::$__annealCallCallbacks[$this::class] ??= \\Anneal\\Runtime\\AttributeCallbacks::stock($this, MethodDefinitions::CALLBACKS))) { return parent::call($callback, $parameters, $defaultMethod); }'."\n".
            '        $annealOriginalCallback = $callback; $annealMode = 0;'."\n".
            '        // Modes: original/array=0, resolved factory=1, invokable object=2, static string=3.'."\n".
            '        if (! is_array($callback)) {'."\n".
            '            if (is_object($callback) && $defaultMethod === null && ! $callback instanceof \\Closure) {'."\n".
            '                $callback = [$callback, \'__invoke\']; $annealMode = 2;'."\n".
            '            } elseif (is_string($callback) && ! str_contains($callback, \'::\')'."\n".
            '                && (substr_count($callback, \'@\') === 1 || ($defaultMethod && ! str_contains($callback, \'@\'))'."\n".
            '                    || (! $defaultMethod && isset(MethodDefinitions::TYPES[$callback]) && class_exists($callback, false) && method_exists($callback, \'__invoke\')))) {'."\n".
            '                $annealDefault = $defaultMethod;'."\n".
            '                if (! $annealDefault && method_exists($callback, \'__invoke\')) { $annealDefault = \'__invoke\'; }'."\n".
            '                $annealSegments = explode(\'@\', $callback);'."\n".
            '                $annealMethod = count($annealSegments) === 2 ? $annealSegments[1] : $annealDefault;'."\n".
            '                $callback = [$this->make($annealSegments[0]), $annealMethod];'."\n".
            '                $annealMode = 1; $defaultMethod = null;'."\n            }\n".

            '            if (is_string($callback) && substr_count($callback, \'::\') === 1) {'."\n".
            '                $callback = explode(\'::\', $callback); $annealMode = 3;'."\n            }\n".
            '        }'."\n".
            '        if (! is_array($callback) || count($callback) !== 2 || ! isset($callback[0], $callback[1])'."\n".
            '            || (! is_object($callback[0]) && ! is_string($callback[0])) || ! is_string($callback[1]) || $defaultMethod !== null) {'."\n".
            '            return $this->__annealCallFallback($annealOriginalCallback, $callback, $parameters, $defaultMethod, $annealMode === 1);'."\n        }\n".
            '        $annealClass = is_object($callback[0]) ? $callback[0]::class : $callback[0];'."\n".
            '        if ($annealMode < 2 && $this->hasMethodBinding($annealClass.\'@\'.$callback[1])) {'."\n".
            '            return $this->__annealCallFallback($annealOriginalCallback, $callback, $parameters, $defaultMethod, $annealMode === 1);'."\n        }\n".
            '        switch ($annealClass.\'::\'.$callback[1]) {'."\n".implode("\n", $cases)."\n        }\n".
            '        return $this->__annealCallFallback($annealOriginalCallback, $callback, $parameters, $defaultMethod, $annealMode === 1);'."\n    }\n".
            '    private function __annealCallFallback($original, $callback, array $parameters, $defaultMethod, bool $factory)'."\n    {\n".
            '        return $factory ? \\Illuminate\\Container\\BoundMethod::call($this, $callback, $parameters)'."\n".
            '            : parent::call($original, $parameters, $defaultMethod);'."\n    }\n}\n";
    }
}
