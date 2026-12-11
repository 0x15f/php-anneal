<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Definition;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use ReflectionClass;
use ReflectionNamedType;

/** Construction recipes only. Planning never resolves a service or evaluates a default. */
final class DependencyGraph
{
    private array $nodes = [];

    private array $visiting = [];

    public function plan(array $roots, array $registrations, ?string $root = null): array
    {
        $this->nodes = $this->visiting = [];
        $roots = array_values(array_unique($roots));
        sort($roots);
        foreach ($roots as $abstract) {
            $this->visit($abstract, $registrations, $root);
        }
        ksort($this->nodes);

        return ['roots' => $roots, 'nodes' => $this->nodes];
    }

    private function visit(string $abstract, array $registrations, ?string $root): void
    {
        if (isset($this->nodes[$abstract]) || isset($this->visiting[$abstract])) {
            return;
        }
        $this->visiting[$abstract] = true;
        $registration = $registrations[$abstract] ?? null;
        $concrete = $registration === null ? $abstract : $registration['recipe'];
        $node = ['abstract' => $abstract, 'concrete' => $concrete,
            // An observation, never permission to cache a service at runtime.
            'observed_shared' => $registration['shared'] ?? false,
            'parameters' => [], 'definition' => [], 'class_attributes' => null, 'boundaries' => []];
        try {
            if ($concrete === null) {
                $node['boundaries'][] = 'opaque-factory';

                return;
            }
            $class = new ReflectionClass($concrete);
            if (! $class->isInstantiable() || $class->isInternal() || ! StableClass::supports($class)) {
                $node['boundaries'][] = 'runtime-construction';

                return;
            }
            Metadata::useClass($class);
            $node['concrete'] = $class->getName();
            $node['definition'] = Definition::of($class, $root);
            // Constructor plans preserve fresh attribute reflection and native
            // handlers; attributes alone do not block graph wiring.
            $node['class_attributes'] = $class->getAttributes() !== [];
            if (is_a($class->getName(), 'Illuminate\\Contracts\\Container\\SelfBuilding', true)) {
                $node['boundaries'][] = 'self-building';
            }
            foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $edge = ['name' => $parameter->getName(), 'position' => $parameter->getPosition(),
                    'reference' => $parameter->isPassedByReference(), 'variadic' => $parameter->isVariadic(),
                    'default' => $parameter->isDefaultValueAvailable(), 'nullable' => $parameter->allowsNull(),
                    'dependency' => null, 'boundaries' => []];
                if ($parameter->getAttributes() !== []) {
                    $edge['boundaries'][] = 'parameter-attributes';
                }
                if ($parameter->isVariadic()) {
                    $edge['boundaries'][] = 'variadic-context';
                }
                if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                    $dependency = match ($type->getName()) {
                        'self' => $parameter->getDeclaringClass()->getName(),
                        'parent' => ($parent = $parameter->getDeclaringClass()->getParentClass()) === false ? null : $parent->getName(),
                        default => $type->getName(),
                    };
                    if (is_string($dependency)) {
                        $edge['dependency'] = $dependency;
                        if (isset($this->visiting[$dependency])) {
                            $edge['boundaries'][] = 'cycle';
                        } else {
                            $this->visit($dependency, $registrations, $root);
                        }
                    }
                    if ($edge['default']) {
                        $edge['boundaries'][] = 'optional-binding';
                    }
                } else {
                    $edge['boundaries'][] = $edge['default'] ? 'default-or-context' : 'runtime-parameter';
                }
                $node['parameters'][] = $edge;
            }
        } catch (\ReflectionException|\LogicException) {
            $node['boundaries'][] = 'unavailable-definition';
        } finally {
            $this->nodes[$abstract] = $node;
            unset($this->visiting[$abstract]);
        }
    }
}
