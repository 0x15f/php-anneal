<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use ReflectionClass;
use ReflectionNamedType;

final class ContainerCompiler
{
    public array $diagnostics = [];

    public array $dependencies = [];

    public function compile(array $classes): string
    {
        $cases = [];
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
                        $instructions[] = '                    $arguments = array_merge($arguments, $this->resolveDependencies([$annealParameters['.$parameter->getPosition().']]));';

                        continue;
                    }
                    $default = $parameter->isDefaultValueAvailable() ? DefaultExpression::for($parameter) : null;
                    if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                        $missing = $parameter->isVariadic() ? '[]' : (($type?->allowsNull() ?? false) ? 'null'
                            : 'throw new \\Illuminate\\Contracts\\Container\\BindingResolutionException('.var_export('Unresolvable dependency resolving ['.$parameter.'] in class '.$parameter->getDeclaringClass()->getName(), true).')');
                        $expression = '(($annealContext = $this->getContextualConcrete('.var_export('$'.$parameter->getName(), true).')) !== null'
                            .' ? \\Illuminate\\Container\\Util::unwrapIfClosure($annealContext, $this) : '.($default ?? $missing).')';
                        $instructions[] = $parameter->isVariadic()
                            ? '                    $arguments = array_merge($arguments, '.$expression.');'
                            : '                    $arguments[] = '.$expression.';';

                        continue;
                    }
                    $dependency = $type->getName();
                    if ($dependency === 'self') {
                        $dependency = $parameter->getDeclaringClass()->getName();
                    } elseif ($dependency === 'parent') {
                        $dependency = $parameter->getDeclaringClass()->getParentClass()->getName();
                    }
                    if ($parameter->isVariadic()) {
                        $instructions[] = '                    try {'."\n".
                            '                        $annealAbstract = $this->getAlias(\\'.$dependency.'::class);'."\n".
                            '                        $annealConcrete = $this->getContextualConcrete($annealAbstract);'."\n".
                            '                        $annealVariadic = is_array($annealConcrete)'."\n".
                            '                            ? array_map(fn ($abstract) => $this->resolve($abstract), $annealConcrete)'."\n".
                            '                            : $this->make(\\'.$dependency.'::class);'."\n".
                            '                    } catch (\\Illuminate\\Contracts\\Container\\BindingResolutionException $error) {'."\n".
                            '                        array_pop($this->with); $annealVariadic = [];'."\n".
                            '                    }'."\n".
                            '                    $arguments = array_merge($arguments, $annealVariadic);';
                        $this->dependencies[$class][] = $dependency;

                        continue;
                    }
                    $make = '$this->make(\\'.$dependency.'::class)';
                    if ($default !== null) {
                        $policy = new \ReflectionMethod('Illuminate\\Container\\Container', 'resolveClass');
                        $source = implode('', array_slice(file($policy->getFileName()), $policy->getStartLine() - 1, $policy->getEndLine() - $policy->getStartLine() + 1));
                        $context = str_contains($source, 'findInContextualBindings')
                            ? ' || $this->findInContextualBindings(\\'.$dependency.'::class) !== null' : '';
                        $make = '($this->bound(\\'.$dependency.'::class)'.$context.' ? '.$make.' : '.$default.')';
                    }
                    $instructions[] = '                    $arguments[] = '.$make.';';
                    $this->dependencies[$class][] = $dependency;
                    // Keep interfaces and external bindings dynamic; only explicit
                    // source classes are recursively compiled by a future pass.
                }
                $class = $reflection->getName();
                Metadata::useClass($reflection);
                $construct = $reflection->getAttributes() === []
                    ? '                return new \\'.$class.'(...$arguments);'
                    : '                $instance = new \\'.$class.'(...$arguments);'."\n".
                        '                $this->fireAfterResolvingAttributeCallbacks((new \\ReflectionClass(\\'.$class.'::class))->getAttributes(), $instance);'."\n".
                        '                return $instance;';
                $cases[$class] = '            case \\'.$class.'::class:'."\n".
                    '                try { if (! \\class_exists($concrete, false)) { new \\ReflectionClass($concrete); } }'."\n".
                    '                catch (\\ReflectionException $error) { throw new \\Illuminate\\Contracts\\Container\\BindingResolutionException("Target class [$concrete] does not exist.", 0, $error); }'."\n".
                    '                $this->buildStack[] = $concrete;'."\n".
                    '                try {'."\n".
                    '                    $arguments = [];'."\n".
                    ($attributed ? '                    $annealParameters = (new \\ReflectionMethod(\\'.$class.'::class, \'__construct\'))->getParameters();'."\n" : '').
                    implode("\n", $instructions)."\n                }\n".
                    '                finally { array_pop($this->buildStack); }'."\n".
                    $construct;
                $this->diagnostics[] = new Diagnostic('container', 'compiled', $class, 'Constructor discovery compiled; Laravel retains resolution and lifetime policies.');
            } catch (\ReflectionException|\LogicException $error) {
                $this->diagnostics[] = new Diagnostic('container', 'fallback', $class, $error->getMessage());
            }
        }
        ksort($cases);

        return "<?php\n\nnamespace Anneal\\Generated;\n\n".
            "trait BuildsServices\n{\n".
            '    public function build($concrete)'."\n    {\n".
            '        if (! is_string($concrete) || $this->getLastParameterOverride() !== []) {'."\n".
            '            return parent::build($concrete);'."\n        }\n".
            '        switch ($concrete) {'."\n".implode("\n", $cases)."\n        }\n".
            '        return parent::build($concrete);'."\n    }\n}\n";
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
        if (is_a($class->getName(), 'Illuminate\\Contracts\\Container\\SelfBuilding', true)) {
            return 'SelfBuilding supplies its own construction policy.';
        }

        return null;
    }
}
