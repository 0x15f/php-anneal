<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Metadata;
use Anneal\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionClass;
use ReflectionNamedType;

/** Flatten only construction that cannot run application code between nodes. */
final class PureGraphCompiler
{
    public static function supported(): bool
    {
        if (! BuildHelperPolicy::literalOverrides() || ! GraphStages::supported()) {
            return false;
        }
        try {
            $prefix = NativeMethod::read('Illuminate\\Container\\Container', 'getScopedTyped');
            $prefix->stmts = array_slice($prefix->stmts, 0, 2);

            return NativeMethod::matches($prefix, 'protected function getScopedTyped(\\ReflectionClass|string $reflection): ?string { $className = $reflection instanceof \\ReflectionClass ? $reflection->getName() : $reflection; if (array_key_exists($className, $this->checkedForSingletonOrScopedAttributes)) { return $this->checkedForSingletonOrScopedAttributes[$className]; } }');
        } catch (\LogicException|\ReflectionException) {
            return false;
        }
    }

    public function plan(string $root, array $graph): ?array
    {
        $definitions = $bindings = $classes = $resolved = [];
        $count = 0;
        try {
            $expression = $this->expression($root, $graph, [], $definitions, $bindings, $classes, $resolved, $count);
            if ($count < 2) {
                return null;
            }
            // build() itself does not mark the root resolved; its caller does.
            array_pop($resolved);

            return compact('expression', 'definitions', 'bindings', 'classes', 'resolved', 'count');
        } catch (\LogicException|\ReflectionException) {
            return null;
        }
    }

    private function expression(string $abstract, array $graph, array $visiting, array &$definitions, array &$bindings, array &$classes, array &$resolved, int &$count): string
    {
        if (isset($visiting[$abstract]) || ++$count > 64) {
            throw new \LogicException('Cyclic or oversized pure graph.');
        }
        $visiting[$abstract] = true;
        $node = $graph['nodes'][$abstract] ?? throw new \LogicException('Unknown graph edge.');
        if ($node['boundaries'] !== []) {
            throw new \LogicException('Dynamic graph node.');
        }
        $class = new ReflectionClass($node['concrete']);
        if ($class->getParentClass() !== false || $class->getTraits() !== [] || $class->getAttributes() !== [] || $class->hasMethod('__destruct') || $class->getReflectionConstants() !== []) {
            throw new \LogicException('Construction has application behavior.');
        }
        foreach ((new NodeFinder)->findInstanceOf(Syntax::file($class->getFileName()), Node\Stmt\Declare_::class) as $declaration) {
            foreach ($declaration->declares as $entry) {
                if ($entry->key->toString() !== 'strict_types' || ! $entry->value instanceof Node\Scalar\Int_ || ! in_array($entry->value->value, [0, 1], true)) {
                    throw new \LogicException('Lexical execution hooks retain native construction.');
                }
            }
        }
        foreach ($class->getProperties() as $property) {
            if (! $property->isPromoted() || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                throw new \LogicException('Property hooks are dynamic.');
            }
        }
        if ($abstract !== $class->getName()) {
            $contract = new ReflectionClass($abstract);
            if ($contract->getName() !== $abstract || ! $contract->isInterface() || ! $class->implementsInterface($abstract)) {
                throw new \LogicException('Unproven binding assignment.');
            }
            Metadata::useClass($contract);
            $bindings[$abstract] = $class->getName();
        }
        Metadata::useClass($class);
        $definitions[$class->getName()] = $node['definition'];
        $classes[$class->getName()] = true;
        $arguments = [];
        if (($constructor = $class->getConstructor()) !== null) {
            $method = NativeMethod::read($class->getName(), '__construct');
            if ($constructor->getAttributes() !== [] || array_filter($method->stmts ?? [], static fn ($statement) => ! $statement instanceof Node\Stmt\Nop) !== []) {
                throw new \LogicException('Constructor body is not empty.');
            }
            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (! $parameter->isPromoted() || $parameter->getAttributes() !== [] || $parameter->isPassedByReference() || $parameter->isVariadic()
                    || $parameter->isDefaultValueAvailable() || ! $type instanceof ReflectionNamedType || $type->isBuiltin() || $type->allowsNull()) {
                    throw new \LogicException('Dynamic constructor parameter.');
                }
                $edge = $node['parameters'][$parameter->getPosition()];
                if ($edge['boundaries'] !== [] || $edge['dependency'] === null) {
                    throw new \LogicException('Dynamic constructor edge.');
                }
                $arguments[] = $this->expression($edge['dependency'], $graph, $visiting, $definitions, $bindings, $classes, $resolved, $count);
            }
        }
        $resolved[] = $class->getName();
        if ($abstract !== $class->getName()) {
            $resolved[] = $abstract;
        }

        return 'new \\'.$class->getName().'('.implode(', ', $arguments).')';
    }

    public function method(string $name, array $plan, array $policy): string
    {
        $guard = ['! (self::$__annealGraphPolicies[$this::class] ??= \\Anneal\\Runtime\\GraphPolicy::accepts($this, GraphDefinition::POLICY))'];
        foreach (['bindings', 'instances', 'aliases', 'extenders', 'with', 'buildStack', 'resolved', 'checkedForAttributeBindings', 'checkedForSingletonOrScopedAttributes'] as $property) {
            $guard[] = '! \\is_array($this->'.$property.')';
        }
        foreach (['contextual', 'globalBeforeResolvingCallbacks', 'globalResolvingCallbacks', 'globalAfterResolvingCallbacks'] as $property) {
            $guard[] = '$this->'.$property.' !== []';
        }
        $guard[] = '($this->with === [] ? [] : $this->with[\\array_key_last($this->with)]) !== []';
        foreach ($plan['definitions'] as $class => $definition) {
            $key = var_export($class, true);
            $guard[] = '! \\class_exists('.$key.', false) || ! \\Anneal\\Runtime\\DefinitionPlan::accepts('.$key.', '.var_export($definition, true).')';
            $guard[] = 'isset($this->bindings['.$key.'])';
            $guard[] = '! \\array_key_exists('.$key.', $this->checkedForSingletonOrScopedAttributes) || $this->checkedForSingletonOrScopedAttributes['.$key.'] !== null';
            $guard[] = ($policy['legacy_concrete'] ? '($this->environmentResolver !== null && ' : '(').'($this->checkedForAttributeBindings['.$key.'] ?? false) !== true)';
        }
        foreach ($plan['bindings'] as $abstract => $concrete) {
            $key = var_export($abstract, true);
            $guard[] = '! isset($this->bindings['.$key.']) || ! \\is_array($this->bindings['.$key.']) || ($this->bindings['.$key.'][\'shared\'] ?? null) !== false || ! ($this->bindings['.$key.'][\'concrete\'] ?? null) instanceof \\Closure || ! \\Anneal\\Runtime\\BindingRecipe::matches($this->bindings['.$key.'][\'concrete\'], '.$key.', '.var_export($concrete, true).', GraphDefinition::POLICY[\'binding\'])';
        }
        $keys = array_unique([...array_keys($plan['definitions']), ...array_keys($plan['bindings'])]);
        foreach ($keys as $abstract) {
            $key = var_export($abstract, true);
            $guard[] = 'isset($this->instances['.$key.']) || isset($this->aliases['.$key.']) || ($this->extenders['.$key.'] ?? []) !== []';
            $guard[] = '($this instanceof \\Illuminate\\Foundation\\Application && (! \\is_array($this->deferredServices) || isset($this->deferredServices['.$key.'])))';
            if ($policy['legacy_contextual']) {
                $guard[] = '! \\is_array($this->abstractAliases) || isset($this->abstractAliases['.$key.'])';
            }
        }
        foreach (['beforeResolvingCallbacks', 'resolvingCallbacks', 'afterResolvingCallbacks'] as $property) {
            $guard[] = '! \\is_array($this->'.$property.') || ($this->'.$property.' !== [] && ! \\Anneal\\Runtime\\PureCallbacks::irrelevant($this->'.$property.', '.var_export(array_values($keys), true).', '.var_export(hash('sha256', implode("\0", $keys)), true).'))';
        }
        foreach (array_unique($plan['resolved']) as $abstract) {
            $key = var_export($abstract, true);
            $guard[] = '\\array_key_exists('.$key.', $this->resolved) && $this->resolved['.$key.'] !== true';
        }
        $writes = '';
        foreach ($plan['resolved'] as $abstract) {
            $writes .= '$this->resolved['.var_export($abstract, true).'] = true;';
        }

        return 'private function '.$name.'() { if ('.implode(' || ', $guard).') { return null; } $object = '.$plan['expression'].'; '.$writes.' \\reset($this->buildStack); \\reset($this->with); return $object; }';
    }
}
