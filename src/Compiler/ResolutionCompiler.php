<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Definition;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Specialize the live resolution pipeline instead of caching constructed services. */
final class ResolutionCompiler
{
    public array $diagnostics = [];

    public function compile(string $root, bool $stockHelpers): string
    {
        $class = 'Illuminate\\Container\\Container';
        $recipes = [
            'resolve' => <<<'SOURCE'
protected function resolve($abstract, $parameters = [], $raiseEvents = true) {
    $abstract = $this->getAlias($abstract);
    if ($raiseEvents) { $this->fireBeforeResolvingCallbacks($abstract, $parameters); }
    $concrete = $this->getContextualConcrete($abstract);
    $needsContextualBuild = ! empty($parameters) || ! is_null($concrete);
    if (isset($this->instances[$abstract]) && ! $needsContextualBuild) { return $this->instances[$abstract]; }
    $this->with[] = $parameters;
    $concrete ??= $this->getConcrete($abstract);
    $object = $this->isBuildable($concrete, $abstract) ? $this->build($concrete) : $this->make($concrete);
    foreach ($this->getExtenders($abstract) as $extender) { $object = $extender($object, $this); }
    if ($this->isShared($abstract) && ! $needsContextualBuild) { $this->instances[$abstract] = $object; }
    if ($raiseEvents) { $this->fireResolvingCallbacks($abstract, $object); }
    if (! $needsContextualBuild) { $this->resolved[$abstract] = true; }
    array_pop($this->with);
    return $object;
}
SOURCE,
            'getAlias' => <<<'SOURCE'
public function getAlias($abstract) {
    $seen = [];
    while (isset($this->aliases[$abstract])) {
        if (isset($seen[$abstract])) { throw new \LogicException("Circular alias reference for [{$abstract}]."); }
        $seen[$abstract] = true;
        $abstract = $this->aliases[$abstract];
    }
    return $abstract;
}
SOURCE,
            'isBuildable' => 'protected function isBuildable($concrete, $abstract) { return $concrete === $abstract || $concrete instanceof \\Closure; }',
            'getExtenders' => 'protected function getExtenders($abstract) { return $this->extenders[$this->getAlias($abstract)] ?? []; }',
            'fireBeforeResolvingCallbacks' => 'protected function fireBeforeResolvingCallbacks($abstract, $parameters = []) { $this->fireBeforeCallbackArray($abstract, $parameters, $this->globalBeforeResolvingCallbacks); foreach ($this->beforeResolvingCallbacks as $type => $callbacks) { if ($type === $abstract || is_subclass_of($abstract, $type)) { $this->fireBeforeCallbackArray($abstract, $parameters, $callbacks); } } }',
            'fireBeforeCallbackArray' => 'protected function fireBeforeCallbackArray($abstract, $parameters, array $callbacks) { foreach ($callbacks as $callback) { $callback($abstract, $parameters, $this); } }',
            'fireResolvingCallbacks' => 'protected function fireResolvingCallbacks($abstract, $object) { $this->fireCallbackArray($object, $this->globalResolvingCallbacks); $this->fireCallbackArray($object, $this->getCallbacksForType($abstract, $object, $this->resolvingCallbacks)); $this->fireAfterResolvingCallbacks($abstract, $object); }',
            'fireAfterResolvingCallbacks' => 'protected function fireAfterResolvingCallbacks($abstract, $object) { $this->fireCallbackArray($object, $this->globalAfterResolvingCallbacks); $this->fireCallbackArray($object, $this->getCallbacksForType($abstract, $object, $this->afterResolvingCallbacks)); }',
            'fireCallbackArray' => 'protected function fireCallbackArray($object, array $callbacks) { foreach ($callbacks as $callback) { $callback($object, $this); } }',
            'getCallbacksForType' => 'protected function getCallbacksForType($abstract, $object, array $callbacksPerType) { $results = []; foreach ($callbacksPerType as $type => $callbacks) { if ($type === $abstract || $object instanceof $type) { $results = array_merge($results, $callbacks); } } return $results; }',
        ];
        try {
            if (! StableClass::supports(new ReflectionClass($class))) {
                throw new LogicException('Resolver declarations must have stable ownership.');
            }
            $methods = [];
            foreach ($recipes as $name => $recipe) {
                $method = NativeMethod::read($class, $name);
                $variants = [$recipe];
                if ($name === 'getAlias') {
                    $variants[] = 'public function getAlias($abstract) { return isset($this->aliases[$abstract]) ? $this->getAlias($this->aliases[$abstract]) : $abstract; }';
                }
                if (! NativeMethod::matches($method, ...$variants)) {
                    throw new LogicException('Unsupported installed resolver protocol: '.$name);
                }
                $methods[$name] = $method;
            }
            // Only elide the getConcrete helper once the installed warm lookup is proven.
            $getConcrete = NativeMethod::read($class, 'getConcrete');
            if (! NativeMethod::matches($getConcrete, 'protected function getConcrete($abstract) { if (isset($this->bindings[$abstract])) { return $this->bindings[$abstract][\'concrete\']; } if (($this->checkedForAttributeBindings[$abstract] ?? false) || ! is_string($abstract)) { return $abstract; } return $this->getConcreteBindingFromAttributes($abstract); }')) {
                throw new LogicException('Unsupported installed resolver protocol: getConcrete');
            }
            $methods['getConcrete'] = $getConcrete;
            $context = NativeMethod::read($class, 'getContextualConcrete');
            $emptyContext = NativeMethod::matches($context, 'protected function getContextualConcrete($abstract) { if ($this->contextual === []) { return null; } if (! is_null($binding = $this->findInContextualBindings($abstract))) { return $binding; } if (empty($this->abstractAliases[$abstract])) { return; } foreach ($this->abstractAliases[$abstract] as $alias) { if (! is_null($binding = $this->findInContextualBindings($alias))) { return $binding; } } }');
            foreach (['is_null', 'array_pop'] as $function) {
                if (function_exists('Illuminate\\Container\\'.$function)) {
                    throw new LogicException('Resolver helpers require stock namespaces.');
                }
            }
        } catch (LogicException $error) {
            $this->diagnostics[] = new Diagnostic('resolution', 'fallback', 'resolve', $error->getMessage());

            return "<?php\nnamespace Anneal\\Generated;\ntrait ResolvesServices {}\n";
        }
        $expressions = [
            'getAlias' => 'isset($this->aliases) && \\is_array($this->aliases) && ! isset($this->aliases[$abstract]) ? $abstract : $this->getAlias($abstract)',
            'getConcrete' => 'isset($this->bindings, $this->checkedForAttributeBindings) && \\is_array($this->bindings) && \\is_array($this->checkedForAttributeBindings) ? (isset($this->bindings[$abstract]) ? $this->bindings[$abstract][\'concrete\'] : (($this->checkedForAttributeBindings[$abstract] ?? false) ? $abstract : $this->getConcrete($abstract))) : $this->getConcrete($abstract)',
            'isBuildable' => '$concrete === $abstract || $concrete instanceof \\Closure',
            'getExtenders' => 'isset($this->aliases, $this->extenders) && \\is_array($this->aliases) && \\is_array($this->extenders) && ! isset($this->aliases[$abstract]) ? ($this->extenders[$abstract] ?? []) : $this->getExtenders($abstract)',
        ];
        if ($emptyContext) {
            $expressions['getContextualConcrete'] = 'isset($this->contextual) && $this->contextual === [] ? null : $this->getContextualConcrete($abstract)';
            $methods['getContextualConcrete'] = $context;
        }
        $replacements = [];
        foreach ($expressions as $name => $expression) {
            $return = GeneratedSyntax::method('public function expression() { return '.$expression.'; }')->stmts[0] ?? null;
            if (! $return instanceof Node\Stmt\Return_ || $return->expr === null) {
                throw new LogicException('Resolver expression template did not return an expression.');
            }
            $replacements[$name] = $return->expr;
        }
        $before = GeneratedSyntax::method('public function before() { if (! (isset($this->globalBeforeResolvingCallbacks, $this->beforeResolvingCallbacks) && $this->globalBeforeResolvingCallbacks === [] && $this->beforeResolvingCallbacks === [])) { $this->fireBeforeResolvingCallbacks($abstract, $parameters); } }')->stmts;
        $after = [];
        foreach (['globalResolvingCallbacks', 'resolvingCallbacks', 'globalAfterResolvingCallbacks', 'afterResolvingCallbacks'] as $property) {
            $typed = in_array($property, ['resolvingCallbacks', 'afterResolvingCallbacks'], true);
            $after = [...$after, ...GeneratedSyntax::method('public function callbacks() { $__annealCallbacks = $this->'.$property.'; if ($__annealCallbacks !== []) { '.($typed ? '$__annealCallbacks = $this->getCallbacksForType($abstract, $object, $__annealCallbacks); if ($__annealCallbacks !== []) { $this->fireCallbackArray($object, $__annealCallbacks); }' : '$this->fireCallbackArray($object, $__annealCallbacks);').' } unset($__annealCallbacks); }')->stmts];
        }
        $resolve = $methods['resolve'];
        $resolve->stmts = GeneratedSyntax::statements((new NodeTraverser(new class($replacements, $before, $after) extends NodeVisitorAbstract
        {
            public function __construct(private array $expressions, private array $before, private array $after) {}

            public function leaveNode(Node $node): Node|array|null
            {
                if ($node instanceof Node\Stmt\Expression && $node->expr instanceof Node\Expr\MethodCall && $node->expr->var instanceof Node\Expr\Variable && $node->expr->var->name === 'this' && $node->expr->name instanceof Node\Identifier) {
                    if ($node->expr->name->toString() === 'fireBeforeResolvingCallbacks') {
                        return $this->before;
                    }
                    if ($node->expr->name->toString() === 'fireResolvingCallbacks') {
                        return $this->after;
                    }
                }
                if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable || $node->var->name !== 'this' || ! $node->name instanceof Node\Identifier) {
                    return null;
                }

                return $this->expressions[$node->name->toString()] ?? null;
            }
        }))->traverse($resolve->stmts ?? []));
        // Function lookup caches belong to the original SDK namespace; substitutions are an explicit boundary.
        $resolve->stmts = GeneratedSyntax::statements((new NodeTraverser(new class($stockHelpers) extends NodeVisitorAbstract
        {
            public function __construct(private bool $stock) {}

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\FuncCall || ! $node->name instanceof Node\Name || $node->name->isFullyQualified()) {
                    return null;
                }
                $name = $node->name->toString();
                $node->name = new Node\Name\FullyQualified($name);
                if ($this->stock) {
                    return $node;
                }

                return new Node\Expr\Ternary(new Node\Expr\FuncCall(new Node\Name\FullyQualified('function_exists'), [new Node\Arg(new Node\Scalar\String_('Illuminate\\Container\\'.$name))]), new Node\Expr\Throw_(new Node\Expr\New_(new Node\Name\FullyQualified('LogicException'), [new Node\Arg(new Node\Scalar\String_('Resolver helpers require stock namespaces.'))])), $node);
            }
        }))->traverse($resolve->stmts));
        $properties = ['aliases', 'bindings', 'checkedForAttributeBindings', 'extenders', 'globalBeforeResolvingCallbacks', 'beforeResolvingCallbacks', 'globalResolvingCallbacks', 'resolvingCallbacks', 'globalAfterResolvingCallbacks', 'afterResolvingCallbacks'];
        if ($emptyContext) {
            $properties[] = 'contextual';
        }
        $definition = Definition::of(new ReflectionClass($class), $root);
        $policy = ['definition' => $definition, 'methods' => array_values(array_diff(array_keys($methods), ['resolve'])), 'properties' => $properties];
        // Foundation adds a deferred-service layer even when resolution enters through
        // Container::get() or a normalized binding closure instead of Application::make().
        $application = 'Illuminate\\Foundation\\Application';
        $policy['application_definition'] = [];
        try {
            if (NativeMethod::matches(NativeMethod::read($application, 'resolve'), 'protected function resolve($abstract, $parameters = [], $raiseEvents = true) { $this->loadDeferredProviderIfNeeded($abstract = $this->getAlias($abstract)); return parent::resolve($abstract, $parameters, $raiseEvents); }')) {
                $reflection = new ReflectionClass($application);
                if (! StableClass::supports($reflection)) {
                    throw new LogicException('Application resolver declarations must have stable ownership.');
                }
                $policy['application_definition'] = Definition::of($reflection, $root);
                Metadata::useClass($reflection);
            }
        } catch (\ReflectionException|LogicException) {
            // A container-only installation can still use the stock container stages.
        }
        if ($policy['application_definition'] === []) {
            $this->diagnostics[] = new Diagnostic('resolution', 'fallback', $application.'::resolve', 'The installed application resolver layer is not proven; application instances retain native resolution.');
        }
        $guard = GeneratedSyntax::method('public function guard() { if (! \\is_string($abstract) || ! (self::$__annealResolutionPolicies[$this::class] ??= \\Anneal\\Runtime\\ResolutionPolicy::accepts($this, ResolutionDefinition::POLICY))) { return parent::resolve($abstract, $parameters, $raiseEvents); } }')->stmts;
        $deferred = GeneratedSyntax::method('public function deferred() { if ($this instanceof \\Illuminate\\Foundation\\Application) { $this->loadDeferredProviderIfNeeded($abstract = $this->getAlias($abstract)); } }')->stmts;
        $resolve->stmts = [...$guard, ...$deferred, ...$resolve->stmts];
        Metadata::useClass(new ReflectionClass($class));
        $this->diagnostics[] = new Diagnostic('resolution', 'compiled', 'resolve', 'Installed resolution stages specialized in one frame; current aliases, bindings, contextual values, instances, extenders and callbacks remain live.');

        return "<?php\nnamespace Anneal\\Generated;\nfinal class ResolutionDefinition { public const POLICY = ".var_export($policy, true)."; }\ntrait ResolvesServices { private static array \$__annealResolutionPolicies = [];\n".(new Standard)->prettyPrint([$resolve])."\n}\n";
    }
}
