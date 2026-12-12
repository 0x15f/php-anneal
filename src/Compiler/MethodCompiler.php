<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use ReflectionClass;
use ReflectionNamedType;

final class MethodCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes, ?string $root = null, bool $stockHelpers = false): string
    {
        if (! $stockHelpers) {
            $this->diagnostics[] = new Diagnostic('methods', 'fallback', 'namespace-helper-binding', 'Native method calls preserve SDK namespace helper binding; specialization requires framework.stock-helpers.');

            return "<?php\n\nnamespace Elide\\Generated;\n\ntrait CallsServices {}\n";
        }
        $cases = [];
        $definitions = [];
        $targets = [];
        foreach (array_unique($classes) as $target) {
            try {
                $targets[(new ReflectionClass($target))->getName()] = true;
            } catch (\ReflectionException) {
                // Missing targets retain the ordinary per-class fallback below.
            }
        }
        $projectRoot = $root === null ? null : (realpath($root) ?: rtrim($root, '/'));
        $methodPolicy = MethodPolicyProtocol::capture();
        $optionalClassDefaults = $methodPolicy['optional_class_defaults'] ?? false;
        $cleanupOnFailure = $methodPolicy['cleanup_on_failure'] ?? false;
        $callbackPolicy = CallbackPolicy::forContainer(['getClassForCallable', 'hasMethodBinding', 'callMethodBinding']);
        if ($methodPolicy === []) {
            $callbackPolicy = [];
            $this->diagnostics[] = new Diagnostic('methods', 'fallback', 'method-protocol', 'Installed method dependency or call cleanup protocol is unsupported.');
        }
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
                    || $method->isAbstract()
                    || (str_starts_with($method->getName(), '__') && $method->getName() !== '__invoke')) {
                    continue;
                }
                $owner = $method->getDeclaringClass();
                $ownerFile = $owner->getFileName();
                // Expanding an untargeted SDK ancestor can inflate every hot call's temporary frame.
                // Omitted methods still use the existing native callback normalization and resolution.
                if ($projectRoot !== null && $owner->getName() !== $class && ! isset($targets[$owner->getName()])
                    && ($ownerFile === false || ! str_starts_with($ownerFile, $projectRoot.'/') || str_starts_with($ownerFile, $projectRoot.'/vendor/'))) {
                    $this->diagnostics[] = new Diagnostic('methods', 'fallback', $class.'::'.$method->getName(),
                        'Inherited external methods retain native resolution to keep the generated dispatcher small; explicitly target the declaring class to specialize them.');

                    continue;
                }
                $instructions = [];
                $attributed = false;
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    if ($parameter->getAttributes() !== []) {
                        $attributed = true;
                        $instructions[] = '                    \\Elide\\Runtime\\MethodParameters::append($this, $elideParameters['.$parameter->getPosition().'], $remaining, $arguments);';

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
                    ($method->isStatic() ? '' : '                if (! is_object($callback[0])) { return $this->__elideCallFallback($elideOriginalCallback, $callback, $parameters, $defaultMethod, $elideMode === 1); }'."\n").
                    '                if (! (self::$__elideCallDefinitions[$elideClass] ??= \\Elide\\Runtime\\DefinitionPlan::accepts($elideClass, \\Elide\\Generated\\MethodDefinitions::TYPES[$elideClass]))) { return $this->__elideCallFallback($elideOriginalCallback, $callback, $parameters, $defaultMethod, $elideMode === 1); }'."\n".
                    '                $class = \\'.$method->getDeclaringClass()->getName().'::class;'."\n".
                    '                $pushed = $elideMode !== 1 && ! in_array($class, $this->buildStack, true);'."\n".
                    '                if ($pushed) { $this->buildStack[] = $class; }'."\n".
                    ($cleanupOnFailure ? '' : '                $completed = false;'."\n").
                    '                try {'."\n".
                    '                    $remaining = $parameters; $arguments = [];'."\n".
                    ($attributed ? '                    $elideParameters = (new \\ReflectionMethod(\\'.$class.'::class, '.var_export($method->getName(), true).'))->getParameters();'."\n" : '').
                    implode("\n", $instructions)."\n".
                    ($attributed ? '                    unset($elideParameters);'."\n" : '').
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

        return "<?php\n\nnamespace Elide\\Generated;\n\nfinal class MethodDefinitions\n{\n".
            '    public const TYPES = '.var_export($definitions, true).";\n".
            '    public const CALLBACKS = '.var_export($callbackPolicy, true).";\n}\n\ntrait CallsServices\n{\n".
            '    private static array $__elideCallCallbacks = [];'."\n".
            '    private static array $__elideCallDefinitions = [];'."\n".
            '    public function call($callback, array $parameters = [], $defaultMethod = null)'."\n    {\n".
            '        if (! (self::$__elideCallCallbacks[$this::class] ??= \\Elide\\Runtime\\AttributeCallbacks::stock($this, MethodDefinitions::CALLBACKS))) { return parent::call($callback, $parameters, $defaultMethod); }'."\n".
            '        $elideOriginalCallback = $callback; $elideMode = 0;'."\n".
            '        // Modes: original/array=0, resolved factory=1, invokable object=2, static string=3.'."\n".
            '        if (! is_array($callback)) {'."\n".
            '            if (is_object($callback) && $defaultMethod === null && ! $callback instanceof \\Closure) {'."\n".
            '                $callback = [$callback, \'__invoke\']; $elideMode = 2;'."\n".
            '            } elseif (is_string($callback) && ! str_contains($callback, \'::\')'."\n".
            '                && (substr_count($callback, \'@\') === 1 || ($defaultMethod && ! str_contains($callback, \'@\'))'."\n".
            '                    || (! $defaultMethod && isset(MethodDefinitions::TYPES[$callback]) && class_exists($callback, false) && method_exists($callback, \'__invoke\')))) {'."\n".
            '                $elideDefault = $defaultMethod;'."\n".
            '                if (! $elideDefault && method_exists($callback, \'__invoke\')) { $elideDefault = \'__invoke\'; }'."\n".
            '                $elideSegments = explode(\'@\', $callback);'."\n".
            '                $elideMethod = count($elideSegments) === 2 ? $elideSegments[1] : $elideDefault;'."\n".
            '                $callback = [$this->make($elideSegments[0]), $elideMethod];'."\n".
            '                $elideMode = 1; $defaultMethod = null;'."\n            }\n".

            '            if (is_string($callback) && substr_count($callback, \'::\') === 1) {'."\n".
            '                $callback = explode(\'::\', $callback); $elideMode = 3;'."\n            }\n".
            '        }'."\n".
            '        if (! is_array($callback) || count($callback) !== 2 || ! isset($callback[0], $callback[1])'."\n".
            '            || (! is_object($callback[0]) && ! is_string($callback[0])) || ! is_string($callback[1]) || $defaultMethod !== null) {'."\n".
            '            return $this->__elideCallFallback($elideOriginalCallback, $callback, $parameters, $defaultMethod, $elideMode === 1);'."\n        }\n".
            '        $elideClass = is_object($callback[0]) ? $callback[0]::class : $callback[0];'."\n".
            '        if ($elideMode < 2 && $this->hasMethodBinding($elideClass.\'@\'.$callback[1])) {'."\n".
            '            return $this->__elideCallFallback($elideOriginalCallback, $callback, $parameters, $defaultMethod, $elideMode === 1);'."\n        }\n".
            '        switch ($elideClass.\'::\'.$callback[1]) {'."\n".implode("\n", $cases)."\n        }\n".
            '        return $this->__elideCallFallback($elideOriginalCallback, $callback, $parameters, $defaultMethod, $elideMode === 1);'."\n    }\n".
            '    private function __elideCallFallback($original, $callback, array $parameters, $defaultMethod, bool $factory)'."\n    {\n".
            '        return $factory ? \\Illuminate\\Container\\BoundMethod::call($this, $callback, $parameters)'."\n".
            '            : parent::call($original, $parameters, $defaultMethod);'."\n    }\n}\n";
    }
}
