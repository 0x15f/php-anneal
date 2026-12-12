<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionClass;
use ReflectionNamedType;

/** Flatten only construction that cannot run application code between nodes. */
final class PureGraphCompiler
{
    public ?string $fallback = null;

    public bool $singleAllocation = false;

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
        $this->fallback = null;
        $this->singleAllocation = false;
        $definitions = $bindings = $classes = $resolved = [];
        $count = 0;
        try {
            $expression = $this->expression($root, $graph, [], $definitions, $bindings, $classes, $resolved, $count);
            if ($count < 2) {
                $this->singleAllocation = true;
                $this->fallback = 'A single allocation uses the ordinary constructor plan.';

                return null;
            }
            // build() itself does not mark the root resolved; its caller does.
            array_pop($resolved);

            return compact('root', 'expression', 'definitions', 'bindings', 'classes', 'resolved', 'count');
        } catch (\LogicException|\ReflectionException $error) {
            $this->fallback = $error->getMessage();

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
            throw new \LogicException($abstract.': graph boundary '.implode(', ', $node['boundaries']).'.');
        }
        $class = new ReflectionClass($node['concrete']);
        $this->constructor($class);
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
            foreach ($constructor->getParameters() as $parameter) {
                if (PureConstructor::omittedDefault($parameter)) {
                    continue;
                }
                $type = $parameter->getType();
                if ($parameter->getAttributes() !== [] || $parameter->isPassedByReference() || $parameter->isVariadic()
                    || $parameter->isDefaultValueAvailable() || ! $type instanceof ReflectionNamedType || $type->isBuiltin() || $type->allowsNull()) {
                    throw new \LogicException($class->getName().'::$'.$parameter->getName().': parameter attributes, defaults, references, variadics or nullable/non-class types require native resolution.');
                }
                $edge = $node['parameters'][$parameter->getPosition()];
                if ($edge['boundaries'] !== [] || $edge['dependency'] === null) {
                    throw new \LogicException($class->getName().'::$'.$parameter->getName().': graph boundary '.implode(', ', $edge['boundaries']).'.');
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

    private function constructor(ReflectionClass $class): void
    {
        $seen = [];
        for ($ancestor = $class; $ancestor !== false; $ancestor = $ancestor->getParentClass()) {
            $this->composition($ancestor, $seen);
        }
    }

    private function composition(ReflectionClass $class, array &$seen): void
    {
        if (isset($seen[$class->getName()])) {
            return;
        }
        $seen[$class->getName()] = true;
        $this->declaration($class);
        foreach ($class->getTraits() as $trait) {
            $this->composition($trait, $seen);
        }
    }

    private function declaration(ReflectionClass $class): void
    {
        $boundaries = [
            'Internal ancestors retain native construction.' => $class->isInternal(),
            'Class attributes retain live handling.' => $class->getAttributes() !== [],
            'A destructor can observe construction lifetime.' => $class->hasMethod('__destruct'),
            'Class constants retain native initialization.' => $class->getReflectionConstants() !== [],
        ];
        foreach ($boundaries as $reason => $present) {
            if ($present) {
                throw new \LogicException($class->getName().': '.$reason);
            }
        }
        foreach ((new NodeFinder)->findInstanceOf(Syntax::file($class->getFileName()), Node\Stmt\Declare_::class) as $declaration) {
            foreach ($declaration->declares as $entry) {
                if ($entry->key->toString() !== 'strict_types' || ! $entry->value instanceof Node\Scalar\Int_ || ! in_array($entry->value->value, [0, 1], true)) {
                    throw new \LogicException($class->getName().': lexical execution hooks retain native construction.');
                }
            }
        }
        if (($reason = PureConstructor::reason($class)) !== null) {
            throw new \LogicException($class->getName().': '.$reason);
        }
    }

    /** A root can reuse arbitrary services without proving their constructors. */
    public function cached(string $class, ?string $root, bool $allowEmpty = false): ?array
    {
        $this->fallback = null;
        try {
            $reflection = new ReflectionClass($class);
            $this->constructor($reflection);
            if (is_a($class, 'Illuminate\\Contracts\\Container\\SelfBuilding', true)) {
                throw new \LogicException('Self-building roots retain their factory protocol.');
            }
            $dependencies = [];
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                if (PureConstructor::omittedDefault($parameter)) {
                    continue;
                }
                $type = $parameter->getType();
                if (! $type instanceof ReflectionNamedType || $type->isBuiltin() || $type->allowsNull() || $parameter->isDefaultValueAvailable()
                    || $parameter->isVariadic() || $parameter->isPassedByReference() || $parameter->getAttributes() !== []) {
                    throw new \LogicException('Cached constructor arguments require non-null class types without overrides or parameter attributes.');
                }
                $dependencies[] = match ($type->getName()) {
                    'self' => $parameter->getDeclaringClass()->getName(),
                    'parent' => ($parameter->getDeclaringClass()->getParentClass() ?: throw new \LogicException('An unresolved parent type retains native construction.'))->getName(),
                    default => $type->getName(),
                };
            }
            if ($dependencies === [] && ! $allowEmpty) {
                return null;
            }
            Metadata::useClass($reflection);

            return ['root' => $reflection->getName(), 'definition' => Definition::of($reflection, $root), 'dependencies' => $dependencies];
        } catch (\LogicException|\ReflectionException $error) {
            $this->fallback = $error->getMessage();

            return null;
        }
    }

    public function cachedMethod(string $name, array $plan, array $branches = [], array $policy = []): string
    {
        if ($branches !== []) {
            return $this->recursiveMethod($name, $plan, $branches, $policy);
        }
        $keys = array_values(array_unique($plan['dependencies']));
        $guard = ['! (self::$__elideGraphPolicies[$this::class] ??= \\Elide\\Runtime\\GraphPolicy::accepts($this, GraphDefinition::POLICY))'];
        foreach (['instances', 'aliases', 'with', 'buildStack', 'contextual', 'globalBeforeResolvingCallbacks', 'beforeResolvingCallbacks'] as $property) {
            $guard[] = '! isset($this->'.$property.') || ! \\is_array($this->'.$property.')';
        }
        $guard[] = '$this->contextual !== [] || $this->globalBeforeResolvingCallbacks !== []';
        $guard[] = '($this->with === [] ? [] : $this->with[\\array_key_last($this->with)]) !== []';
        $guard[] = '($this instanceof \\Illuminate\\Foundation\\Application && (! isset($this->deferredServices) || ! \\is_array($this->deferredServices)))';
        foreach ($keys as $dependency) {
            $key = var_export($dependency, true);
            $guard[] = 'isset($this->aliases['.$key.'])';
            $typeGuard = '(! \\class_exists('.$key.', false) && ! \\interface_exists('.$key.', false)) || ! ($this->instances['.$key.'] instanceof \\'.$dependency.')';
            $missing = 'true';
            $guard[] = '(isset($this->instances['.$key.']) ? ('.$typeGuard.') : '.$missing.')';
        }
        $guard[] = '$this->beforeResolvingCallbacks !== [] && ! \\Elide\\Runtime\\PureCallbacks::irrelevant($this->beforeResolvingCallbacks, '.var_export($keys, true).', '.var_export(hash('sha256', implode("\0", $keys)), true).')';
        $guard[] = '(! $elideDefinitionAccepted && (! \\class_exists('.var_export($plan['root'], true).', false) || ! \\Elide\\Runtime\\DefinitionPlan::accepts('.var_export($plan['root'], true).', '.var_export($plan['definition'], true).')))';
        $arguments = array_map(static fn ($dependency) => '$this->instances['.var_export($dependency, true).']', $plan['dependencies']);
        $writes = '';

        // Cache hits do not push/pop override frames or mark dependencies resolved.
        return 'private function '.$name.'($elideDefinitionAccepted = false) { if ('.implode(' || ', $guard).') { return null; } $object = new \\'.$plan['root'].'('.implode(', ', $arguments).'); '.$writes.' \\reset($this->buildStack); return $object; }';
    }

    public function mixed(array $plan, array $graph): array
    {
        $count = 1;
        $nodes = [];
        foreach ($plan['dependencies'] as $dependency) {
            $nodes[$dependency] = $this->cachedNode($dependency, $graph, [$plan['root'] => true], $count);
        }
        $transient = array_filter($nodes, static fn ($node) => $node['plan'] !== null);
        if ($transient === [] || (count($plan['dependencies']) === 1 && reset($nodes)['children'] === [])) {
            return [];
        }

        return $nodes;
    }

    private function cachedNode(string $abstract, array $graph, array $visiting, int &$count): array
    {
        $terminal = ['abstract' => $abstract, 'plan' => null, 'children' => []];
        if (isset($visiting[$abstract]) || ++$count > 64) {
            return $terminal;
        }
        try {
            $node = $graph['nodes'][$abstract] ?? throw new \LogicException('Unknown edge.');
            if ($node['boundaries'] !== []) {
                return $terminal;
            }
            $class = new ReflectionClass($node['concrete']);
            $construction = $this->cached($class->getName(), null, true);
            if ($construction === null) {
                return $terminal;
            }
            $bindings = [];
            if ($abstract !== $class->getName()) {
                $contract = new ReflectionClass($abstract);
                if ($contract->getName() !== $abstract || ! $contract->isInterface() || ! $class->implementsInterface($abstract)) {
                    return $terminal;
                }
                Metadata::useClass($contract);
                $bindings[$abstract] = $class->getName();
            }
            $visiting[$abstract] = true;
            $children = [];
            foreach ($construction['dependencies'] as $dependency) {
                $children[] = $this->cachedNode($dependency, $graph, $visiting, $count);
            }
            $resolved = array_values(array_unique([$class->getName(), $abstract]));
            // Every node is a dependency resolve, not the outer build root.
            $plan = ['root' => '', 'class' => $class->getName(), 'definitions' => [$class->getName() => $node['definition']], 'bindings' => $bindings, 'resolved' => $resolved];

            return compact('abstract', 'plan', 'children');
        } catch (\LogicException|\ReflectionException) {
            return $terminal;
        }
    }

    private function recursiveNode(array $node, array $policy, array &$keys): array
    {
        $abstract = $node['abstract'];
        $keys[$abstract] = true;
        $key = var_export($abstract, true);
        $cached = '$this->instances['.$key.']';
        $before = '$this->beforeResolvingCallbacks !== [] && ! \\Elide\\Runtime\\PureCallbacks::irrelevant($this->beforeResolvingCallbacks, '.var_export([$abstract], true).', '.var_export(hash('sha256', $abstract), true).')';
        $cachedBad = '(! \\class_exists('.$key.', false) && ! \\interface_exists('.$key.', false)) || ! ('.$cached.' instanceof \\'.$abstract.') || ('.$before.')';
        $missingBad = 'true';
        $expression = $cached;
        $writes = '';
        if ($node['plan'] !== null) {
            $guard = $this->guards($node['plan'], $policy, false);
            // Evaluate shared preflight only for a branch that needs construction.
            array_unshift($guard, '($elideCommonBad ??= ('.implode(' || ', $this->invariantGuards()).'))');
            $arguments = [];
            $childWrites = '';
            foreach ($node['children'] as $child) {
                $lowered = $this->recursiveNode($child, $policy, $keys);
                $guard[] = $lowered['bad'];
                $arguments[] = $lowered['expression'];
                $childWrites .= $lowered['writes'];
            }
            $missingBad = '('.implode(' || ', $guard).')';
            $expression = '(isset('.$cached.') ? '.$cached.' : new \\'.$node['plan']['class'].'('.implode(', ', $arguments).'))';
            $writes = 'if (! isset('.$cached.')) {'.$childWrites;
            foreach ($node['plan']['resolved'] as $resolved) {
                $writes .= '$this->resolved['.var_export($resolved, true).'] = true;';
            }
            $writes .= '$elideTransient = true;}';
        }
        $bad = '(isset($this->aliases['.$key.']) || (isset('.$cached.') ? ('.$cachedBad.') : '.$missingBad.'))';

        return compact('bad', 'expression', 'writes');
    }

    private function recursiveMethod(string $name, array $plan, array $nodes, array $policy): string
    {
        $guard = ['! (self::$__elideGraphPolicies[$this::class] ??= \\Elide\\Runtime\\GraphPolicy::accepts($this, GraphDefinition::POLICY))'];
        foreach (['instances', 'aliases', 'with', 'buildStack', 'contextual', 'globalBeforeResolvingCallbacks', 'beforeResolvingCallbacks'] as $property) {
            $guard[] = '! isset($this->'.$property.') || ! \\is_array($this->'.$property.')';
        }
        $guard[] = '$this->contextual !== [] || $this->globalBeforeResolvingCallbacks !== []';
        $guard[] = '($this->with === [] ? [] : $this->with[\\array_key_last($this->with)]) !== []';
        $guard[] = '($this instanceof \\Illuminate\\Foundation\\Application && (! isset($this->deferredServices) || ! \\is_array($this->deferredServices)))';
        $guard[] = '(! $elideDefinitionAccepted && (! \\class_exists('.var_export($plan['root'], true).', false) || ! \\Elide\\Runtime\\DefinitionPlan::accepts('.var_export($plan['root'], true).', '.var_export($plan['definition'], true).')))';
        $keys = $lowered = [];
        foreach ($nodes as $abstract => $node) {
            $lowered[$abstract] = $this->recursiveNode($node, $policy, $keys);
        }
        $guard[] = '! ('.implode(' || ', array_map(static fn ($key) => 'isset($this->instances['.var_export($key, true).'])', array_keys($keys))).')';
        $arguments = [];
        $writes = '';
        foreach ($plan['dependencies'] as $dependency) {
            $guard[] = $lowered[$dependency]['bad'];
            $arguments[] = $lowered[$dependency]['expression'];
            $writes .= $lowered[$dependency]['writes'];
        }

        return 'private function '.$name.'($elideDefinitionAccepted = false) { if ('.implode(' || ', $guard).') { return null; } $elideTransient = false; $object = new \\'.$plan['root'].'('.implode(', ', $arguments).'); '.$writes.' \\reset($this->buildStack); if ($elideTransient) { \\reset($this->with); } return $object; }';
    }

    /** State that cannot change during storage-only graph construction. */
    private function invariantGuards(): array
    {
        $guard = ['! (self::$__elideGraphPolicies[$this::class] ??= \\Elide\\Runtime\\GraphPolicy::accepts($this, GraphDefinition::POLICY))'];
        foreach (['bindings', 'instances', 'aliases', 'extenders', 'with', 'buildStack', 'resolved', 'checkedForAttributeBindings', 'checkedForSingletonOrScopedAttributes'] as $property) {
            $guard[] = '! isset($this->'.$property.') || ! \\is_array($this->'.$property.')';
        }
        foreach (['contextual', 'globalBeforeResolvingCallbacks', 'globalResolvingCallbacks', 'globalAfterResolvingCallbacks'] as $property) {
            $guard[] = '! isset($this->'.$property.') || $this->'.$property.' !== []';
        }
        $guard[] = '($this->with === [] ? [] : $this->with[\\array_key_last($this->with)]) !== []';

        return $guard;
    }

    private function guards(array $plan, array $policy, bool $includeInvariants = true): array
    {
        $guard = $includeInvariants ? $this->invariantGuards() : [];
        if ($policy['legacy_concrete']) {
            $guard[] = '! \\array_key_exists(\'environmentResolver\', \\get_object_vars($this))';
        }
        foreach ($plan['definitions'] as $class => $definition) {
            $key = var_export($class, true);
            $definitionGuard = '! \\class_exists('.$key.', false) || ! \\Elide\\Runtime\\DefinitionPlan::accepts('.$key.', '.var_export($definition, true).')';
            $guard[] = $class === $plan['root'] ? '(! $elideDefinitionAccepted && ('.$definitionGuard.'))' : $definitionGuard;
            if ($class === $plan['root']) {
                continue;
            }
            $guard[] = 'isset($this->bindings['.$key.'])';
            $guard[] = '! \\array_key_exists('.$key.', $this->checkedForSingletonOrScopedAttributes) || $this->checkedForSingletonOrScopedAttributes['.$key.'] !== null';
            $guard[] = ($policy['legacy_concrete'] ? '($this->environmentResolver !== null && ' : '(').'($this->checkedForAttributeBindings['.$key.'] ?? false) !== true)';
        }
        foreach ($plan['bindings'] as $abstract => $concrete) {
            $key = var_export($abstract, true);
            $guard[] = '! isset($this->bindings['.$key.']) || ! \\is_array($this->bindings['.$key.']) || ($this->bindings['.$key.'][\'shared\'] ?? null) !== false || ! ($this->bindings['.$key.'][\'concrete\'] ?? null) instanceof \\Closure || ! \\Elide\\Runtime\\BindingRecipe::matches($this->bindings['.$key.'][\'concrete\'], '.$key.', '.var_export($concrete, true).', GraphDefinition::POLICY[\'binding\'])';
        }
        $keys = array_values(array_diff(array_unique([...array_keys($plan['definitions']), ...array_keys($plan['bindings'])]), [$plan['root']]));
        foreach ($keys as $abstract) {
            $key = var_export($abstract, true);
            $guard[] = 'isset($this->instances['.$key.']) || isset($this->aliases['.$key.']) || ($this->extenders['.$key.'] ?? []) !== []';
            $guard[] = '($this instanceof \\Illuminate\\Foundation\\Application && (! isset($this->deferredServices) || ! \\is_array($this->deferredServices) || isset($this->deferredServices['.$key.'])))';
            if ($policy['legacy_contextual']) {
                $guard[] = '! isset($this->abstractAliases) || ! \\is_array($this->abstractAliases) || isset($this->abstractAliases['.$key.'])';
            }
        }
        foreach (['beforeResolvingCallbacks', 'resolvingCallbacks', 'afterResolvingCallbacks'] as $property) {
            $guard[] = '! isset($this->'.$property.') || ! \\is_array($this->'.$property.') || ($this->'.$property.' !== [] && ! \\Elide\\Runtime\\PureCallbacks::irrelevant($this->'.$property.', '.var_export($keys, true).', '.var_export(hash('sha256', implode("\0", $keys)), true).'))';
        }
        foreach (array_unique($plan['resolved']) as $abstract) {
            $key = var_export($abstract, true);
            $guard[] = '\\array_key_exists('.$key.', $this->resolved) && $this->resolved['.$key.'] !== true';
        }

        return $guard;
    }

    public function method(string $name, array $plan, array $policy): string
    {
        $guard = $this->guards($plan, $policy);
        $writes = '';
        foreach ($plan['resolved'] as $abstract) {
            $writes .= '$this->resolved['.var_export($abstract, true).'] = true;';
        }

        return 'private function '.$name.'($elideDefinitionAccepted = false) { if ('.implode(' || ', $guard).') { return null; } $object = '.$plan['expression'].'; '.$writes.' \\reset($this->buildStack); \\reset($this->with); return $object; }';
    }
}
