<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use LogicException;
use PhpParser\Node\Stmt\Class_;
use PhpParser\ParserFactory;
use ReflectionClass;

/** Avoid collection transformations for a flat, unaliased live middleware list. */
final class RouterMiddlewareCompiler
{
    public array $diagnostics = [];

    public function compile(string $root, bool $stockHelpers = false): array
    {
        $empty = ['files' => [], 'map' => []];
        if (! $stockHelpers) {
            $this->diagnostics[] = new Diagnostic('pipelines', 'fallback', 'router-middleware', 'Flat middleware specialization requires the stock-helper namespace contract.');

            return $empty;
        }
        try {
            RouterMiddlewareProtocol::verify();
            $router = 'Illuminate\\Routing\\Router';
            $reflection = new ReflectionClass($router);
            if ($reflection->hasMethod('__get') || $reflection->hasMethod('__isset')) {
                throw new LogicException('Router middleware requires storage without magic accessors.');
            }
            foreach (['middleware', 'middlewareGroups', 'middlewarePriority'] as $property) {
                if (! $reflection->hasProperty($property)) {
                    throw new LogicException('Router middleware requires ordinary mapping and priority properties.');
                }
                $storage = $reflection->getProperty($property);
                if ($storage->isStatic() || (method_exists($storage, 'getHooks') && $storage->getHooks() !== [])) {
                    throw new LogicException('Router middleware requires ordinary mapping and priority properties.');
                }
            }
            $framework = new FrameworkClass($router, $root, 'framework/Router.php', true);
            $method = $framework->declaration->getMethod('resolveMiddleware');
            if ($method === null || ! NativeMethod::matches($method, self::PROTOCOL)) {
                throw new LogicException('Installed router middleware resolution protocol is unsupported.');
            }
            $definitions = [];
            foreach (['Illuminate\\Support\\Collection', 'Illuminate\\Support\\Arr', 'Illuminate\\Routing\\MiddlewareNameResolver'] as $name) {
                $class = new ReflectionClass($name);
                $definitions += Definition::of($class, $root);
                Metadata::useClass($class);
            }
            foreach (['__elideMiddlewareDependencies', '__ELIDE_MIDDLEWARE_DEFINITIONS'] as $name) {
                if ((new ReflectionClass($router))->hasProperty($name) || (new ReflectionClass($router))->hasConstant($name)) {
                    throw new LogicException('Router middleware metadata name conflicts with the SDK.');
                }
            }
            // Cold dependencies follow the native path and its original autoload ordering.
            // No route, middleware object, alias, group or priority array is cached.
            $prefix = GeneratedSyntax::method(<<<'PHP'
public function prefix() {
    if ($this::class === self::class && $excluded === []
        && isset($this->middleware, $this->middlewareGroups)
        && \is_array($this->middleware) && \is_array($this->middlewareGroups) && (
        self::$__elideMiddlewareDependencies ??= (
            \class_exists(\Illuminate\Support\Collection::class, false)
            && \class_exists(\Illuminate\Support\Arr::class, false)
            && \class_exists(\Illuminate\Routing\MiddlewareNameResolver::class, false)
            ? \Elide\Runtime\DefinitionPlan::accepts(\Illuminate\Support\Collection::class, self::__ELIDE_MIDDLEWARE_DEFINITIONS)
                && \Elide\Runtime\DefinitionPlan::accepts(\Illuminate\Support\Arr::class, self::__ELIDE_MIDDLEWARE_DEFINITIONS)
                && \Elide\Runtime\DefinitionPlan::accepts(\Illuminate\Routing\MiddlewareNameResolver::class, self::__ELIDE_MIDDLEWARE_DEFINITIONS)
            : null
        )
    ) === true) {
        $elideFlat = true;
        $elideNames = [];
        foreach ($middleware as $elideName) {
            if (! \is_string($elideName)) { $elideFlat = false; break; }
            $elideBase = \explode(':', $elideName, 2)[0];
            if (isset($this->middleware[$elideBase]) || isset($this->middleware[$elideName]) || isset($this->middlewareGroups[$elideName])) {
                $elideFlat = false; break;
            }
            $elideNames[] = $elideName;
        }
        if ($elideFlat) {
            return $this->sortMiddleware(new \Illuminate\Support\Collection($elideNames));
        }
    }
}
PHP);
            $method->stmts = [...$prefix->stmts, ...$method->stmts];
            // Parse the declarations with the same owned syntax parser as method recipes.
            $declarations = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php class Metadata { private static ?bool $__elideMiddlewareDependencies = null; private const __ELIDE_MIDDLEWARE_DEFINITIONS = '.var_export($definitions, true).'; }');
            $metadata = $declarations[0] ?? null;
            if (! $metadata instanceof Class_) {
                throw new LogicException('Router middleware metadata declarations are invalid.');
            }
            $framework->declaration->stmts = [...$framework->declaration->stmts, ...$metadata->stmts];
            Metadata::useClass(new ReflectionClass($router));
            $this->diagnostics[] = new Diagnostic('pipelines', 'compiled', 'router-middleware', 'Flat unaliased middleware skips collection transformations; live exclusions, mappings, subclasses and cold dependencies retain native resolution. Sorting and middleware construction remain live.');

            return $framework->generate();
        } catch (LogicException $error) {
            $this->diagnostics[] = new Diagnostic('pipelines', 'fallback', 'router-middleware', $error->getMessage());

            return $empty;
        }
    }

    private const PROTOCOL = <<<'PHP'
public function resolveMiddleware(array $middleware, array $excluded = []) {
    $excluded = $excluded === [] ? $excluded : (new \Illuminate\Support\Collection($excluded))
        ->map(fn ($name) => (array) \Illuminate\Routing\MiddlewareNameResolver::resolve($name, $this->middleware, $this->middlewareGroups))
        ->flatten()->values()->all();
    $middleware = (new \Illuminate\Support\Collection($middleware))
        ->map(fn ($name) => (array) \Illuminate\Routing\MiddlewareNameResolver::resolve($name, $this->middleware, $this->middlewareGroups))
        ->flatten()
        ->when(! empty($excluded), fn ($collection) => $collection->reject(function ($name) use ($excluded) {
            if ($name instanceof \Closure) { return false; }
            if (in_array($name, $excluded, true)) { return true; }
            if (! class_exists($name)) { return false; }
            $reflection = new \ReflectionClass($name);
            return (new \Illuminate\Support\Collection($excluded))->contains(fn ($exclude) => class_exists($exclude) && $reflection->isSubclassOf($exclude));
        }))->values();
    return $this->sortMiddleware($middleware);
}
PHP;
}
