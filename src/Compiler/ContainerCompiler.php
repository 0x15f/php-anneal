<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use ReflectionClass;
use ReflectionNamedType;

final class ContainerCompiler
{
    public array $diagnostics = [];

    public array $dependencies = [];

    public function compile(array $classes, ?string $root = null, bool $noopAttributes = false, bool $stockHelpers = false): string
    {
        if (! $stockHelpers) {
            $this->diagnostics[] = new Diagnostic('container', 'fallback', 'namespace-helper-binding', 'Native construction preserves SDK namespace helper binding; specialization requires framework.stock-helpers.');

            return "<?php namespace Elide\\Generated; final class BuildCallbackPolicy { public const POLICY = []; public const BUILD = []; } trait BuildsServices {}\n";
        }
        if ($noopAttributes && ! CallbackPolicy::classCallbacks()) {
            $noopAttributes = false;
            $this->diagnostics[] = new Diagnostic('attributes', 'fallback', 'class callbacks', 'Unproven SDK callback bodies retain native class-attribute handling.');
        }
        $cases = [];
        $argumentMethods = [];
        $literalOverrides = BuildHelperPolicy::literalOverrides();
        $guards = ['resolveDependencies', 'resolveClass', 'resolvePrimitive', 'unresolvablePrimitive', 'resolveVariadicClass', 'hasParameterOverride', 'getParameterOverride', 'getLastParameterOverride', 'getAlias', 'isAlias', 'getContextualConcrete', 'findInContextualBindings'];
        if (! ClassResolutionPolicy::boundOnlyForDefaults()) {
            $guards[] = 'bound';
        }
        $callbackPolicy = CallbackPolicy::forContainer($guards);
        if ($literalOverrides && $callbackPolicy !== []) {
            $callbackPolicy['storage'] = ['with'];
        }
        $helperPolicy = BuildHelperPolicy::capture();
        if ($helperPolicy === []) {
            $callbackPolicy = [];
            $this->diagnostics[] = new Diagnostic('container', 'fallback', 'build-helper-policy', 'Unproven SDK build/dependency protocol retains native construction.');
        }
        if ($callbackPolicy === []) {
            $this->diagnostics[] = new Diagnostic('container', 'fallback', 'attribute-callback-policy', 'Empty callback behavior is not proven; construction retains native resolution.');
        }
        if ($callbackPolicy === []) {
            return "<?php namespace Elide\\Generated; final class BuildCallbackPolicy { public const POLICY = []; public const BUILD = []; } trait BuildsServices {}\n";
        }
        $queue = array_values(array_unique($classes));
        $seen = [];
        while ($queue !== []) {
            $class = array_shift($queue);
            if (isset($seen[$class])) {
                continue;
            }
            $seen[$class] = true;
            try {
                $reflection = new ReflectionClass($class);
                $reason = $this->ineligible($reflection);
                if ($reason !== null) {
                    $this->diagnostics[] = new Diagnostic('container', 'fallback', $class, $reason);

                    continue;
                }
                $instructions = [];
                $attributed = false;
                foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                    $type = $parameter->getType();
                    if ($parameter->getAttributes() !== []) {
                        $attributed = true;
                        $instructions[] = '                    $arguments = array_merge($arguments, $this->resolveDependencies([$elideParameters['.$parameter->getPosition().']]));';

                        continue;
                    }
                    $default = $parameter->isDefaultValueAvailable() ? DefaultExpression::for($parameter) : null;
                    if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                        $missing = $parameter->isVariadic() ? '[]' : (($type?->allowsNull() ?? false) ? 'null'
                            : 'throw new \\Illuminate\\Contracts\\Container\\BindingResolutionException('.var_export('Unresolvable dependency resolving ['.$parameter.'] in class '.$parameter->getDeclaringClass()->getName(), true).')');
                        $expression = '(($elideContext = $this->getContextualConcrete('.var_export('$'.$parameter->getName(), true).')) !== null'
                            .' ? \\Illuminate\\Container\\Util::unwrapIfClosure($elideContext, $this) : '.($default ?? $missing).')';
                        $instructions[] = $parameter->isVariadic()
                            ? '                    $arguments = array_merge($arguments, '.$expression.');'
                            : '                    $arguments[] = '.$expression.';';

                        continue;
                    }
                    $dependency = $type->getName();
                    if ($dependency === 'self') {
                        $dependency = $parameter->getDeclaringClass()->getName();
                    } elseif ($dependency === 'parent') {
                        $dependency = ($parent = $parameter->getDeclaringClass()->getParentClass()) === false ? 'parent' : $parent->getName();
                    }
                    $key = $dependency === 'parent' ? var_export($dependency, true) : '\\'.$dependency.'::class';
                    if ($parameter->isVariadic()) {
                        $instructions[] = '                    try {'."\n".
                            '                        $elideAbstract = $this->getAlias('.$key.');'."\n".
                            '                        $elideConcrete = $this->getContextualConcrete($elideAbstract);'."\n".
                            '                        $elideVariadic = is_array($elideConcrete)'."\n".
                            '                            ? array_map(fn ($abstract) => $this->resolve($abstract), $elideConcrete)'."\n".
                            '                            : $this->make('.$key.');'."\n".
                            '                    } catch (\\Illuminate\\Contracts\\Container\\BindingResolutionException $error) {'."\n".
                            '                        array_pop($this->with); $elideVariadic = [];'."\n".
                            '                    }'."\n".
                            '                    $arguments = array_merge($arguments, $elideVariadic);';
                        $this->dependencies[$class][] = $dependency;

                        continue;
                    }
                    $make = '$this->make('.$key.')';
                    if ($default !== null) {
                        $policy = new \ReflectionMethod('Illuminate\\Container\\Container', 'resolveClass');
                        $source = implode('', array_slice(file($policy->getFileName()), $policy->getStartLine() - 1, $policy->getEndLine() - $policy->getStartLine() + 1));
                        $context = str_contains($source, 'findInContextualBindings')
                            ? ' || $this->findInContextualBindings('.$key.') !== null' : '';
                        $make = '($this->bound('.$key.')'.$context.' ? '.$make.' : '.$default.')';
                    }
                    $instructions[] = '                    $arguments[] = '.$make.';';
                    $this->dependencies[$class][] = $dependency;
                    // Keep interfaces and external bindings dynamic; only explicit
                    // source classes are recursively compiled by a future pass.
                }
                $parameters = $reflection->getConstructor()?->getParameters() ?? [];
                if (! $attributed) {
                    foreach ($parameters as $position => $parameter) {
                        $name = var_export($parameter->getName(), true);
                        $hasOverride = $literalOverrides ? '\\array_key_exists('.$name.', ($this->with === [] ? [] : $this->with[\\array_key_last($this->with)]))' : '$this->hasParameterOverride($elideParameters['.$position.'])';
                        $getOverride = $literalOverrides ? '$this->with[\\array_key_last($this->with)]['.$name.']' : '$this->getParameterOverride($elideParameters['.$position.'])';
                        $instructions[$position] = '                    if ('.$hasOverride.') { $arguments[] = '.$getOverride.'; } else {'."\n".$instructions[$position]."\n                    }";
                    }
                }
                $class = $reflection->getName();
                Metadata::useClass($reflection);
                $attributes = $reflection->getAttributes();
                $notify = '$this->fireAfterResolvingAttributeCallbacks((new \\ReflectionClass(\\'.$class.'::class))->getAttributes(), $instance);';
                if ($noopAttributes && $attributes !== []) {
                    $names = array_map(static fn ($attribute) => $attribute->getName(), $attributes);
                    $guard = '(self::$__elideClassAttributePolicies[$this::class] ??= \\Elide\\Runtime\\ClassAttributePlan::storage($this)) && isset($this->afterResolvingAttributeCallbacks) && $this->afterResolvingAttributeCallbacks === [] && \\Elide\\Runtime\\ClassAttributePlan::inert('.var_export($class, true).', '.var_export($names, true).')';
                    $notify = 'if (! ('.$guard.')) { '.$notify.' \\Elide\\Runtime\\ClassAttributePlan::warm(); }';
                    $this->diagnostics[] = new Diagnostic('attributes', 'compiled', $class, 'Guarded no-op class-attribute walk; cold/contextual attributes and live handlers retain native reflection.');
                }
                $construct = $attributes === [] ? '                return new \\'.$class.'(...$arguments);'
                    : '                $instance = new \\'.$class.'(...$arguments);'."\n".'                '.$notify."\n".'                return $instance;';
                $argumentMethod = '__elideArguments_'.substr(hash('sha256', $class), 0, 20);
                if ($parameters !== []) {
                    $argumentMethods[] = '    private function '.$argumentMethod.'($elideParameters) {'."\n".
                    ($attributed ? '        return $this->resolveDependencies($elideParameters);' : '        $arguments = [];'."\n".implode("\n", $instructions)."\n        return \$arguments;")."\n    }\n";
                }
                $cases[$class] = '            case \\'.$class.'::class:'."\n".
                    '                if (! (self::$__elideBuildDefinitions[$concrete] ??= \\Elide\\Runtime\\DefinitionPlan::accepts($concrete, '.var_export(Definition::of($reflection, $root), true).'))) { return parent::build($concrete); }'."\n".

                    (is_a($class, 'Illuminate\\Contracts\\Container\\SelfBuilding', true)
                        ? '                if (! in_array($concrete, $this->buildStack, true)) { return $this->buildSelfBuildingInstance($concrete, new \\ReflectionClass($concrete)); }'."\n" : '').
                    '                $this->buildStack[] = $concrete;'."\n".
                    '                try {'."\n".
                    '                    $elideParameters = '.($parameters === [] || ($literalOverrides && ! $attributed) ? '[]' : '(new \\ReflectionMethod(\\'.$class.'::class, \'__construct\'))->getParameters()').';'."\n".
                    ($parameters === [] ? '                    $arguments = [];' : '                    $arguments = $this->'.$argumentMethod.'($elideParameters);')."\n                }\n".
                    '                finally { array_pop($this->buildStack); }'."\n".
                    $construct;
                $this->diagnostics[] = new Diagnostic('container', 'compiled', $class, 'Constructor discovery compiled; Laravel retains resolution and lifetime policies.');
            } catch (\ReflectionException|\LogicException $error) {
                $this->diagnostics[] = new Diagnostic('container', 'fallback', $class, $error->getMessage());
            }
        }
        ksort($cases);

        return "<?php\n\nnamespace Elide\\Generated;\n\n".
            'final class BuildCallbackPolicy { public const POLICY = '.var_export($callbackPolicy, true).'; public const BUILD = '.var_export($helperPolicy, true)."; }\n\n".
            "trait BuildsServices\n{\n".
            '    private static array $__elideBuildCallbacks = [];'."\n".
            '    private static array $__elideBuildDefinitions = [];'."\n".
            ($noopAttributes ? '    private static array $__elideClassAttributePolicies = [];'."\n" : '').
            '    public function build($concrete)'."\n    {\n".
            '        if (! is_string($concrete)) { return parent::build($concrete); }'."\n".
            '        if (! (self::$__elideBuildCallbacks[$this::class] ??= \\Elide\\Runtime\\AttributeCallbacks::stock($this, BuildCallbackPolicy::POLICY))) { return parent::build($concrete); }'."\n".
            '        if ('.($literalOverrides ? '! \\is_array($this->with) || ($this->with === [] ? [] : $this->with[\\array_key_last($this->with)]) !== []' : '$this->getLastParameterOverride() !== []').') {'."\n".
            '            return parent::build($concrete);'."\n        }\n".
            '        switch ($concrete) {'."\n".implode("\n", $cases)."\n        }\n".
            '        return parent::build($concrete);'."\n    }\n".implode("\n", $argumentMethods)."}\n";
    }

    private function ineligible(ReflectionClass $class): ?string
    {
        if (! $class->isInstantiable() || $class->isAnonymous() || $class->isInternal()) {
            return 'Class is not a supported instantiable user class.';
        }
        if ($class->getFileName() === false || ! is_file($class->getFileName())) {
            return 'Dynamically evaluated declarations retain their original construction.';
        }
        if (! StableClass::supports($class)) {
            return 'Conditional declarations or ancestors retain runtime construction.';
        }

        return null;
    }
}
