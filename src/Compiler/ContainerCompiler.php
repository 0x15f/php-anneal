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
                $arguments = [];
                foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                    $type = $parameter->getType();
                    if (($type !== null && ! $type instanceof ReflectionNamedType)
                        || $parameter->isVariadic() || $parameter->isPassedByReference() || $parameter->getAttributes() !== []) {
                        throw new \LogicException('Constructor requires runtime parameter policies.');
                    }
                    $default = $parameter->isDefaultValueAvailable() ? DefaultExpression::for($parameter) : null;
                    if ($type === null || $type->isBuiltin()) {
                        if ($default === null && ! ($type?->allowsNull() ?? false)) {
                            throw new \LogicException('Required primitive parameters retain Laravel reflection and error behavior.');
                        }
                        $arguments[] = '(($annealContext = $this->getContextualConcrete('.var_export('$'.$parameter->getName(), true).')) !== null'
                            .' ? \\Illuminate\\Container\\Util::unwrapIfClosure($annealContext, $this) : '.($default ?? 'null').')';

                        continue;
                    }
                    $dependency = $type->getName();
                    if ($dependency === 'self') {
                        $dependency = $parameter->getDeclaringClass()->getName();
                    } elseif ($dependency === 'parent') {
                        $dependency = $parameter->getDeclaringClass()->getParentClass()->getName();
                    }
                    $make = '$this->make(\\'.$dependency.'::class)';
                    if ($default !== null) {
                        $policy = new \ReflectionMethod('Illuminate\\Container\\Container', 'resolveClass');
                        $source = implode('', array_slice(file($policy->getFileName()), $policy->getStartLine() - 1, $policy->getEndLine() - $policy->getStartLine() + 1));
                        $context = str_contains($source, 'findInContextualBindings')
                            ? ' || $this->findInContextualBindings(\\'.$dependency.'::class) !== null' : '';
                        $make = '($this->bound(\\'.$dependency.'::class)'.$context.' ? '.$make.' : '.$default.')';
                    }
                    $arguments[] = $make;
                    $this->dependencies[$class][] = $dependency;
                    // Keep interfaces and external bindings dynamic; only explicit
                    // source classes are recursively compiled by a future pass.
                }
                $class = $reflection->getName();
                Metadata::useClass($reflection);
                $cases[$class] = '            case \\'.$class.'::class:'."\n".
                    '                $this->buildStack[] = $concrete;'."\n".
                    '                try { $arguments = ['.implode(', ', $arguments).']; }'."\n".
                    '                finally { array_pop($this->buildStack); }'."\n".
                    '                return new \\'.$class.'(...$arguments);';
                $this->diagnostics[] = new Diagnostic('container', 'compiled', $class, 'Constructor discovery compiled; Laravel retains resolution and lifetime policies.');
            } catch (\ReflectionException|\LogicException $error) {
                $this->diagnostics[] = new Diagnostic('container', 'fallback', $class, $error->getMessage());
            }
        }
        ksort($cases);

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace Anneal\\Generated;\n\n".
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
        if ($class->getAttributes() !== [] || ($class->getConstructor()?->getAttributes() ?? []) !== []) {
            return 'Class or constructor attributes require runtime handling.';
        }
        if (is_a($class->getName(), 'Illuminate\\Contracts\\Container\\SelfBuilding', true)) {
            return 'SelfBuilding supplies its own construction policy.';
        }

        return null;
    }
}
