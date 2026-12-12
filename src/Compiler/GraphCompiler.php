<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;
use ReflectionMethod;

/** Executable graph factories, with live native boundaries at every dependency. */
final class GraphCompiler
{
    public array $diagnostics = [];

    public array $plans = [];

    public function compile(string $builds, array $graph, string $root, bool $stockHelpers = false, bool $stages = false, bool $pure = false, bool $instances = false): array
    {
        $this->plans = [];
        try {
            $policy = $this->policy($root);
            $inlineStages = $stages && $stockHelpers && GraphStages::supported();
            $policy['inline_stages'] = $inlineStages;
            $inlinePure = $pure && $inlineStages && PureGraphCompiler::supported();
            $policy['pure'] = $inlinePure;
            if ($inlinePure) {
                $policy['methods'][] = 'getScopedTyped';
                $policy['properties'][] = 'checkedForSingletonOrScopedAttributes';
            } elseif ($pure) {
                $this->diagnostics[] = new Diagnostic('graphs', 'fallback', 'pure graphs', 'Unproven SDK warm-cache protocol retains ordinary graph factories.');
            }
            $policy['legacy_concrete'] = $inlineStages && GraphStages::legacyConcrete();
            if ($inlineStages) {
                $policy['methods'] = [...$policy['methods'], 'getConcrete', 'getExtenders', 'isShared'];
                $policy['properties'] = [...$policy['properties'], 'bindings', 'checkedForAttributeBindings', 'extenders', 'scopedInstances', ...($policy['legacy_concrete'] ? ['environmentResolver'] : [])];
            } elseif ($stages) {
                $this->diagnostics[] = new Diagnostic('graphs', 'fallback', 'helper stages', 'Unproven SDK binding/extender/sharing helpers retain their native methods.');
            }
            $helpers = ['is_null', 'array_pop', $policy['binding_marker'], ...($policy['legacy_contextual'] ? ['end'] : []), ...($inlineStages ? ['is_string', 'class_exists', 'in_array'] : []), ...($inlinePure ? ['array_key_exists', 'count', 'array_last', 'is_a', 'is_subclass_of'] : [])];
            if ($stockHelpers) {
                foreach ($helpers as $helper) {
                    if (function_exists('Illuminate\\Container\\'.$helper)) {
                        throw new LogicException('Graph factories require stock SDK helper namespaces under framework.stock-helpers.');
                    }
                }
            }
        } catch (LogicException|\ReflectionException $error) {
            $this->diagnostics[] = new Diagnostic('graphs', 'fallback', 'resolve', $error->getMessage());

            return ['builds' => $builds, 'factories' => "<?php namespace Elide\\Generated; trait GraphFactories {}\n"];
        }
        if ($policy['application'] === []) {
            $this->diagnostics[] = new Diagnostic('graphs', 'fallback', 'Illuminate\\Foundation\\Application::resolve', 'The application resolver protocol is not proven; application instances retain native dependency resolution.');
        }
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($builds) ?? [];
        $finder = new NodeFinder;
        $build = $finder->findFirst($nodes, static fn (Node $node) => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === 'build');
        if (! $build instanceof Node\Stmt\ClassMethod) {
            $this->diagnostics[] = new Diagnostic('graphs', 'fallback', 'build', 'No compatible generated constructor method is available.');

            return ['builds' => $builds, 'factories' => "<?php namespace Elide\\Generated; trait GraphFactories {}\n"];
        }
        $cases = [];
        foreach ($finder->findInstanceOf($build->stmts, Node\Stmt\Case_::class) as $case) {
            if ($case->cond instanceof Node\Expr\ClassConstFetch && $case->cond->class instanceof Node\Name) {
                $cases[$case->cond->class->toString()] = $case->stmts;
            }
        }
        $marker = $policy['binding_marker'];
        $helperGuard = $stockHelpers ? '' : ' || '.implode(' || ', array_map(static fn ($helper) => '\\function_exists('.var_export('Illuminate\\Container\\'.$helper, true).')', $helpers));
        $methods = [];
        foreach ($graph['nodes'] as $abstract => $node) {
            $cycles = array_filter($node['parameters'], static fn ($parameter) => in_array('cycle', $parameter['boundaries'], true));
            if ($node['boundaries'] === [] && $cycles === [] && isset($cases[$node['concrete']])) {
                $methods[$abstract] = '__elideGraph_'.substr(hash('sha256', $abstract), 0, 20);
            } else {
                $reason = $cycles !== [] ? 'Cyclic constructor edges retain native resolution.'
                    : ($node['boundaries'] === [] ? 'No supported constructor case is available.' : 'Native graph boundary: '.implode(', ', $node['boundaries']).'.');
                $this->diagnostics[] = new Diagnostic('graphs', 'fallback', $abstract, $reason);
            }
        }
        $rewrite = static fn (array $statements): array => (new NodeTraverser(new class($methods) extends NodeVisitorAbstract
        {
            public function __construct(private array $methods) {}

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable || $node->var->name !== 'this'
                    || ! $node->name instanceof Node\Identifier || $node->name->toString() !== 'make' || count($node->args) !== 1) {
                    return null;
                }
                if (! $node->args[0] instanceof Node\Arg) {
                    return null;
                }
                $value = $node->args[0]->value;
                if ($value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name && isset($this->methods[$value->class->toString()])) {
                    return new Node\Expr\MethodCall(new Node\Expr\Variable('this'), $this->methods[$value->class->toString()]);
                }

                return null;
            }
        }))->traverse($statements);
        $factoryMethods = [];
        $constructors = [];
        foreach ($methods as $abstract => $name) {
            $concrete = $graph['nodes'][$abstract]['concrete'];
            $construct = '__elideConstruct_'.substr(hash('sha256', $concrete), 0, 20);
            if (! isset($constructors[$concrete])) {
                $clone = (new NodeTraverser(new CloningVisitor))->traverse([$build])[0];
                if (! $clone instanceof Node\Stmt\ClassMethod) {
                    throw new LogicException('Constructor cloning failed.');
                }
                $clone->name = new Node\Identifier($construct);
                $clone->flags = Node\Stmt\Class_::MODIFIER_PRIVATE;
                $clone->params = [];
                // Entry through the public build method already proved the
                // immutable constructor helper policy for this runtime class.
                $body = [...GeneratedSyntax::method('private function parameters() { if ($this->getLastParameterOverride() !== []) { return parent::build($concrete); } }')->stmts, ...$cases[$concrete]];
                // Clone again: cases above originated in the public build method.
                $body = (new NodeTraverser(new CloningVisitor))->traverse($body);
                $clone->stmts = GeneratedSyntax::statements([...GeneratedSyntax::method('private function concrete() { $concrete = \\'.$concrete.'::class; }')->stmts, ...$rewrite($body)]);
                $constructors[$concrete] = $clone;
            }
            $fallback = '$viaMake ? $this->make('.var_export($abstract, true).') : $this->resolve('.var_export($abstract, true).', [], $raiseEvents)';
            $key = var_export($abstract, true);
            $expected = var_export($concrete, true);
            $inner = $abstract === $concrete ? '$this->'.$construct.'()'
                : (isset($methods[$concrete]) ? '$this->'.$methods[$concrete].'(false, false)' : '$this->resolve('.$expected.', [], false)');
            // Keep the same object arguments as native build(Closure) and its
            // wrapper invocation. Throwable traces may retain these arguments.
            $bindingBuild = $name.'_buildBinding';
            $bindingInvoke = $name.'_invokeBinding';
            $factoryMethods[] = GeneratedSyntax::method('private function '.$bindingBuild.'($concrete) { $this->buildStack[] = \\'.$marker.'($concrete); try { return $this->'.$bindingInvoke.'($this, $this->getLastParameterOverride()); } finally { \\array_pop($this->buildStack); } }');
            $invoke = str_replace('$this->', '$container->', $inner);
            $withParameters = $abstract === $concrete ? $invoke : '$container->resolve('.$expected.', $parameters, false)';
            $factoryMethods[] = GeneratedSyntax::method('private function '.$bindingInvoke.'($container, $parameters = []) { return $parameters === [] ? '.$invoke.' : '.$withParameters.'; }');
            $source = 'private function '.$name.'($raiseEvents = true, $viaMake = true) {'.
                'if (! (self::$__elideGraphPolicies[$this::class] ??= \\Elide\\Runtime\\GraphPolicy::accepts($this, GraphDefinition::POLICY))'.
                ' || ! isset($this->aliases, $this->contextual, $this->globalBeforeResolvingCallbacks, $this->beforeResolvingCallbacks)'.
                ' || ! \\is_array($this->aliases)'.
                ' || isset($this->aliases['.$key.']) || $this->contextual !== []'.
                ($policy['legacy_contextual'] ? ' || ! isset($this->abstractAliases) || ! \\is_array($this->abstractAliases) || isset($this->abstractAliases['.$key.'])' : '').
                ' || ($raiseEvents && ($this->globalBeforeResolvingCallbacks !== [] || $this->beforeResolvingCallbacks !== []))'.
                ' || ($this instanceof \\Illuminate\\Foundation\\Application && (! isset($this->deferredServices) || ! \\is_array($this->deferredServices) || isset($this->deferredServices['.$key.'])))'.
                $helperGuard.') { return '.$fallback.'; }'.
                ($policy['legacy_contextual'] ? '$this->getContextualConcrete('.$key.');' : '').
                'if (isset($this->instances['.$key.'])) { return $this->instances['.$key.']; }'.
                '$this->with[] = []; $concrete = $this->getConcrete('.$key.');'.
                'if ($concrete === '.$key.' && '.$key.' === '.$expected.') { $object = $this->'.$construct.'(); }'.
                'elseif ($concrete instanceof \\Closure && \\Elide\\Runtime\\BindingRecipe::matches($concrete, '.$key.', '.$expected.', GraphDefinition::POLICY[\'binding\'])) {'.
                '$object = $this->'.$bindingBuild.'($concrete);'.
                '} else { $object = $this->isBuildable($concrete, '.$key.') ? $this->build($concrete) : $this->make($concrete); }'.
                'foreach ($this->getExtenders('.$key.') as $extender) { $object = $extender($object, $this); }'.
                'if ($this->isShared('.$key.')) { $this->instances['.$key.'] = $object; }'.
                'if ($raiseEvents && ! (isset($this->globalResolvingCallbacks, $this->resolvingCallbacks, $this->globalAfterResolvingCallbacks, $this->afterResolvingCallbacks) && $this->globalResolvingCallbacks === [] && $this->resolvingCallbacks === [] && $this->globalAfterResolvingCallbacks === [] && $this->afterResolvingCallbacks === [])) { $this->fireResolvingCallbacks('.$key.', $object); }'.
                '$this->resolved['.$key.'] = true; \\array_pop($this->with); return $object; }';
            if ($inlineStages) {
                $source = GraphStages::lower($source, $key, $policy['legacy_concrete']);
            }
            $factoryMethods[] = GeneratedSyntax::method($source);
            $this->diagnostics[] = new Diagnostic('graphs', 'compiled', $abstract, 'Executable dependency factory with live binding, instance, extender and callback stages; dynamic pre-resolution policies retain native resolution.');
        }
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassMethod::class) as $generatedMethod) {
            if ($generatedMethod === $build || str_starts_with($generatedMethod->name->toString(), '__elideArguments_')) {
                $generatedMethod->stmts = GeneratedSyntax::statements($rewrite($generatedMethod->stmts));
            }
        }
        if ($inlinePure) {
            $pureCompiler = new PureGraphCompiler;
            foreach ($finder->findInstanceOf($build->stmts, Node\Stmt\Case_::class) as $case) {
                if (! $case->cond instanceof Node\Expr\ClassConstFetch || ! $case->cond->class instanceof Node\Name) {
                    continue;
                }
                $class = $case->cond->class->toString();
                $cached = $instances ? $pureCompiler->cached($class, $root) : null;
                $targets = [$case];
                if (isset($constructors[$class])) {
                    $targets[] = $constructors[$class];
                }
                if ($cached !== null) {
                    $branches = $pureCompiler->mixed($cached, $graph);
                    $cached['mixed_transient_dependencies'] = array_keys(array_filter($branches, static fn ($node) => $node['plan'] !== null));
                    $cachedName = ($branches === [] ? '__elideCached_' : '__elideMixed_').substr(hash('sha256', $class), 0, 20);
                    foreach ($targets as $target) {
                        self::entry($target, $cachedName, 'elideCached');
                    }
                    $factoryMethods[] = GeneratedSyntax::method($pureCompiler->cachedMethod($cachedName, $cached, $branches, $policy));
                }
                $node = $graph['nodes'][$class] ?? null;
                if ($node === null || $node['concrete'] !== $class) {
                    $reason = 'No unambiguous constructor graph targets this class.';
                    $this->plans[$class] = $cached === null ? ['status' => 'fallback', 'reason' => $reason] : ['status' => 'compiled', 'cached_dependencies' => $cached['dependencies'], 'mixed_transient_dependencies' => $cached['mixed_transient_dependencies'], 'transient_fallback' => $reason];
                    $this->diagnostics[] = new Diagnostic('graphs.pure', $cached === null ? 'fallback' : 'compiled', $class, $cached === null ? $reason : 'Cached dependency construction compiled; transient boundary: '.$reason);

                    continue;
                }
                if ($node['boundaries'] === [] && $node['parameters'] === []) {
                    $reason = 'No declared constructor dependency edges; the ordinary constructor plan is retained.';
                    $this->plans[$class] = ['status' => 'skipped', 'reason' => $reason];
                    $this->diagnostics[] = new Diagnostic('graphs.pure', 'skipped', $class, $reason);

                    continue;
                }
                if (($plan = $pureCompiler->plan($class, $graph)) === null) {
                    $status = $cached !== null ? 'compiled' : ($pureCompiler->singleAllocation ? 'skipped' : 'fallback');
                    $reason = $pureCompiler->fallback ?? 'The constructor graph is not eligible for flattening.';
                    $this->plans[$class] = $cached === null ? ['status' => $status, 'reason' => $reason] : ['status' => 'compiled', 'cached_dependencies' => $cached['dependencies'], 'mixed_transient_dependencies' => $cached['mixed_transient_dependencies'], 'transient_fallback' => $reason];
                    $this->diagnostics[] = new Diagnostic('graphs.pure', $status, $class, $cached === null ? $reason : 'Cached dependency construction compiled; transient boundary: '.$reason);

                    continue;
                }
                $name = '__elidePure_'.substr(hash('sha256', $class), 0, 20);
                $targets = [$case];
                if (isset($constructors[$class])) {
                    $targets[] = $constructors[$class];
                }
                $emitted = false;
                foreach ($targets as $target) {
                    foreach ($target->stmts as $position => $statement) {
                        if ($statement instanceof Node\Stmt\Expression && $statement->expr instanceof Node\Expr\Assign
                            && $statement->expr->var instanceof Node\Expr\ArrayDimFetch && $statement->expr->var->var instanceof Node\Expr\PropertyFetch
                            && $statement->expr->var->var->name instanceof Node\Identifier && $statement->expr->var->var->name->toString() === 'buildStack') {
                            array_splice($target->stmts, $position, 0, GeneratedSyntax::method('private function entry() { if (($elidePure = $this->'.$name.'(true)) !== null) { return $elidePure; } }')->stmts);
                            $emitted = true;
                            break;
                        }
                    }
                }
                if ($emitted) {
                    $factoryMethods[] = GeneratedSyntax::method($pureCompiler->method($name, $plan, $policy));
                    $this->plans[$class] = ['status' => 'compiled', 'allocations' => $plan['count'], 'classes' => array_keys($plan['definitions']), ...($cached === null ? [] : ['cached_dependencies' => $cached['dependencies'], 'mixed_transient_dependencies' => $cached['mixed_transient_dependencies']])];
                    $this->diagnostics[] = new Diagnostic('graphs.pure', 'compiled', $class, 'Warm pure constructor graph flattened into '.$plan['count'].' direct allocations with live fallback guards.');
                }
            }
        }
        Metadata::useClass(new ReflectionClass('Illuminate\\Container\\Container'));

        return ['builds' => (new Standard)->prettyPrintFile($nodes)."\n",
            'factories' => '<?php namespace Elide\\Generated; final class GraphDefinition { public const POLICY = '.var_export($policy, true)." + ['build_file' => __DIR__.'/BuildsServices.php']; } trait GraphFactories { private static array \$__elideGraphPolicies = [];\n".(new Standard)->prettyPrint([...$factoryMethods, ...array_values($constructors)])."\n}\n"];
    }

    /** Entries follow the cloned case's immutable root-definition proof. */
    private static function entry(Node\Stmt\Case_|Node\Stmt\ClassMethod $target, string $name, string $variable): void
    {
        foreach ($target->stmts as $position => $statement) {
            if ($statement instanceof Node\Stmt\Expression && $statement->expr instanceof Node\Expr\Assign
                && $statement->expr->var instanceof Node\Expr\ArrayDimFetch && $statement->expr->var->var instanceof Node\Expr\PropertyFetch
                && $statement->expr->var->var->name instanceof Node\Identifier && $statement->expr->var->var->name->toString() === 'buildStack') {
                array_splice($target->stmts, $position, 0, GeneratedSyntax::method('private function entry() { if (($'.$variable.' = $this->'.$name.'(true)) !== null) { return $'.$variable.'; } }')->stmts);

                return;
            }
        }
    }

    private function policy(string $root): array
    {
        $container = 'Illuminate\\Container\\Container';
        if (! StableClass::supports(new ReflectionClass($container))) {
            throw new LogicException('Graph resolver declarations must have stable ownership.');
        }
        $recipes = [
            'make' => 'public function make($abstract, array $parameters = []) { return $this->resolve($abstract, $parameters); }',
            'getClosure' => 'protected function getClosure($abstract, $concrete) { return function ($container, $parameters = []) use ($abstract, $concrete) { if ($abstract == $concrete) { return $container->build($concrete); } return $container->resolve($concrete, $parameters, raiseEvents: false); }; }',
            'getAlias' => 'public function getAlias($abstract) { $seen = []; while (isset($this->aliases[$abstract])) { if (isset($seen[$abstract])) { throw new \\LogicException("Circular alias reference for [{$abstract}]."); } $seen[$abstract] = true; $abstract = $this->aliases[$abstract]; } return $abstract; }',
            'getContextualConcrete' => 'protected function getContextualConcrete($abstract) { if ($this->contextual === []) { return null; } if (! is_null($binding = $this->findInContextualBindings($abstract))) { return $binding; } if (empty($this->abstractAliases[$abstract])) { return; } foreach ($this->abstractAliases[$abstract] as $alias) { if (! is_null($binding = $this->findInContextualBindings($alias))) { return $binding; } } }',
            'isBuildable' => 'protected function isBuildable($concrete, $abstract) { return $concrete === $abstract || $concrete instanceof \\Closure; }',
            'fireBeforeResolvingCallbacks' => 'protected function fireBeforeResolvingCallbacks($abstract, $parameters = []) { $this->fireBeforeCallbackArray($abstract, $parameters, $this->globalBeforeResolvingCallbacks); foreach ($this->beforeResolvingCallbacks as $type => $callbacks) { if ($type === $abstract || is_subclass_of($abstract, $type)) { $this->fireBeforeCallbackArray($abstract, $parameters, $callbacks); } } }',
            'fireBeforeCallbackArray' => 'protected function fireBeforeCallbackArray($abstract, $parameters, array $callbacks) { foreach ($callbacks as $callback) { $callback($abstract, $parameters, $this); } }',
            'fireResolvingCallbacks' => 'protected function fireResolvingCallbacks($abstract, $object) { $this->fireCallbackArray($object, $this->globalResolvingCallbacks); $this->fireCallbackArray($object, $this->getCallbacksForType($abstract, $object, $this->resolvingCallbacks)); $this->fireAfterResolvingCallbacks($abstract, $object); }',
            'fireAfterResolvingCallbacks' => 'protected function fireAfterResolvingCallbacks($abstract, $object) { $this->fireCallbackArray($object, $this->globalAfterResolvingCallbacks); $this->fireCallbackArray($object, $this->getCallbacksForType($abstract, $object, $this->afterResolvingCallbacks)); }',
            'fireCallbackArray' => 'protected function fireCallbackArray($object, array $callbacks) { foreach ($callbacks as $callback) { $callback($object, $this); } }',
            'getCallbacksForType' => 'protected function getCallbacksForType($abstract, $object, array $callbacksPerType) { $results = []; foreach ($callbacksPerType as $type => $callbacks) { if ($type === $abstract || $object instanceof $type) { $results = array_merge($results, $callbacks); } } return $results; }',
            'resolve' => 'protected function resolve($abstract, $parameters = [], $raiseEvents = true) { $abstract = $this->getAlias($abstract); if ($raiseEvents) { $this->fireBeforeResolvingCallbacks($abstract, $parameters); } $concrete = $this->getContextualConcrete($abstract); $needsContextualBuild = ! empty($parameters) || ! is_null($concrete); if (isset($this->instances[$abstract]) && ! $needsContextualBuild) { return $this->instances[$abstract]; } $this->with[] = $parameters; $concrete ??= $this->getConcrete($abstract); $object = $this->isBuildable($concrete, $abstract) ? $this->build($concrete) : $this->make($concrete); foreach ($this->getExtenders($abstract) as $extender) { $object = $extender($object, $this); } if ($this->isShared($abstract) && ! $needsContextualBuild) { $this->instances[$abstract] = $object; } if ($raiseEvents) { $this->fireResolvingCallbacks($abstract, $object); } if (! $needsContextualBuild) { $this->resolved[$abstract] = true; } array_pop($this->with); return $object; }',
        ];
        $legacyContextual = false;
        $legacyRecipes = [
            'getAlias' => 'public function getAlias($abstract) { return isset($this->aliases[$abstract]) ? $this->getAlias($this->aliases[$abstract]) : $abstract; }',
            'getContextualConcrete' => str_replace('if ($this->contextual === []) { return null; } ', '', $recipes['getContextualConcrete']),
            'resolve' => str_replace('$concrete ??= $this->getConcrete($abstract);', 'if (is_null($concrete)) { $concrete = $this->getConcrete($abstract); }', $recipes['resolve']),
        ];
        foreach ($recipes as $method => $source) {
            $installed = NativeMethod::read($container, $method);
            if ($method === 'getContextualConcrete') {
                $legacyContextual = ! NativeMethod::matches($installed, $source);
            }
            if (! NativeMethod::matches($installed, $source, $legacyRecipes[$method] ?? $source)) {
                throw new LogicException('Unsupported graph resolver protocol: '.$method);
            }
        }
        if ($legacyContextual && ! NativeMethod::matches(NativeMethod::read($container, 'findInContextualBindings'), 'protected function findInContextualBindings($abstract) { return $this->contextual[end($this->buildStack)][$abstract] ?? null; }')) {
            throw new LogicException('Unsupported legacy contextual lookup protocol.');
        }
        $build = NativeMethod::read($container, 'build');
        $closureBuild = GeneratedSyntax::method('public function closureBuild($concrete) {}');
        if (! ($build->stmts[0] ?? null) instanceof Node\Stmt) {
            throw new LogicException('Missing binding closure protocol.');
        }
        $closureBuild->stmts = [$build->stmts[0]];
        $marker = null;
        foreach (['spl_object_id', 'spl_object_hash'] as $candidate) {
            if (NativeMethod::matches($closureBuild, 'public function closureBuild($concrete) { if ($concrete instanceof \\Closure) { $this->buildStack[] = '.$candidate.'($concrete); try { return $concrete($this, $this->getLastParameterOverride()); } finally { array_pop($this->buildStack); } } }')) {
                $marker = $candidate;
                break;
            }
        }
        if ($marker === null) {
            throw new LogicException('Unsupported binding closure stack protocol.');
        }
        $binding = new ReflectionMethod($container, 'getClosure');
        $application = 'Illuminate\\Foundation\\Application';
        $applicationDefinition = [];
        try {
            foreach (['make' => 'public function make($abstract, array $parameters = []) { $this->loadDeferredProviderIfNeeded($abstract = $this->getAlias($abstract)); return parent::make($abstract, $parameters); }',
                'resolve' => 'protected function resolve($abstract, $parameters = [], $raiseEvents = true) { $this->loadDeferredProviderIfNeeded($abstract = $this->getAlias($abstract)); return parent::resolve($abstract, $parameters, $raiseEvents); }',
                'loadDeferredProviderIfNeeded' => 'protected function loadDeferredProviderIfNeeded($abstract) { if ($this->isDeferredService($abstract) && ! isset($this->instances[$abstract])) { $this->loadDeferredProvider($abstract); } }',
                'isDeferredService' => 'public function isDeferredService($service) { return isset($this->deferredServices[$service]); }'] as $method => $source) {
                if (! NativeMethod::matches(NativeMethod::read($application, $method), $source)) {
                    throw new LogicException('Unsupported graph application protocol: '.$method);
                }
            }
            $reflection = new ReflectionClass($application);
            if (! StableClass::supports($reflection)) {
                throw new LogicException('Graph application declarations must have stable ownership.');
            }
            $applicationDefinition = Definition::of($reflection, $root);
            Metadata::useClass($reflection);
        } catch (LogicException|\ReflectionException) {
        }

        return ['legacy_contextual' => $legacyContextual, 'binding_marker' => $marker, 'container' => Definition::of(new ReflectionClass($container), $root), 'application' => $applicationDefinition,
            'binding' => ['file' => $binding->getFileName(), 'start' => $binding->getStartLine(), 'end' => $binding->getEndLine()],
            'methods' => [...($legacyContextual ? ['findInContextualBindings'] : []), 'getAlias', 'getContextualConcrete', 'isBuildable', 'fireBeforeResolvingCallbacks', 'fireBeforeCallbackArray', 'fireResolvingCallbacks', 'fireAfterResolvingCallbacks', 'fireCallbackArray', 'getCallbacksForType'],
            'properties' => [...($legacyContextual ? ['abstractAliases'] : []), 'aliases', 'contextual', 'globalBeforeResolvingCallbacks', 'beforeResolvingCallbacks', 'instances', 'with', 'resolved', 'buildStack', 'globalResolvingCallbacks', 'resolvingCallbacks', 'globalAfterResolvingCallbacks', 'afterResolvingCallbacks']];
    }
}
