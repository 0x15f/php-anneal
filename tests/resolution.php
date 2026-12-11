<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;

interface ResolutionPort {}
class ResolutionLeaf implements ResolutionPort
{
    public static ?Container $container = null;

    public function __construct()
    {
        self::$container->afterResolving(self::class, static function ($object) {
            ResolutionTrace::$events[] = 'constructor-after:'.get_class($object);
        });
    }
}
class ResolutionOther implements ResolutionPort {}
class ResolutionRoot
{
    public function __construct(public ResolutionPort $port) {}
}
class ResolutionFailure
{
    public function __construct()
    {
        throw new RuntimeException('expected');
    }
}
class ResolutionTrace
{
    public static array $events = [];
}

$root = sys_get_temp_dir().'/anneal-resolution-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
try {
    $manifest = (new Compiler)->run(new Configuration($root, classes: [ResolutionLeaf::class, ResolutionOther::class, ResolutionRoot::class, ResolutionFailure::class], passes: ['container', 'resolution'], intrinsics: in_array('--stock-helpers', $argv, true) ? ['framework.stock-helpers'] : []));
    if (! isset($manifest['dependency_graph']['nodes'][ResolutionRoot::class])) {
        throw new RuntimeException('Resolution compilation omitted its dependency graph.');
    }
    require $root.'/.anneal/autoload.php';
    $rows = [];
    foreach ([new Container, new Anneal\Generated\Container] as $container) {
        ResolutionTrace::$events = [];
        ResolutionLeaf::$container = $container;
        $container->bind(ResolutionPort::class, ResolutionLeaf::class);
        $container->beforeResolving(static function ($abstract) {
            ResolutionTrace::$events[] = 'before:'.$abstract;
        });
        $container->resolving(static function ($object, $app) {
            ResolutionTrace::$events[] = 'global:'.get_class($object);
            $app->afterResolving(static function ($resolved) {
                ResolutionTrace::$events[] = 'late-global-after:'.get_class($resolved);
            });
        });
        $container->resolving(ResolutionPort::class, static function ($object) {
            ResolutionTrace::$events[] = 'port:'.get_class($object);
        });
        $container->extend(ResolutionPort::class, static function ($object, $app) {
            ResolutionTrace::$events[] = 'extend:'.get_class($object);
            $app->resolving(ResolutionPort::class, static function ($resolved) {
                ResolutionTrace::$events[] = 'extender-resolving:'.get_class($resolved);
            });

            return $object;
        });
        $container->alias(ResolutionRoot::class, 'graph');
        $first = $container->make('graph');
        $container->bind(ResolutionPort::class, ResolutionOther::class);
        $second = $container->make(ResolutionRoot::class);
        $container->when(ResolutionRoot::class)->needs(ResolutionPort::class)->give(ResolutionLeaf::class);
        $third = $container->make(ResolutionRoot::class);
        $container->scoped('scope', static fn () => new stdClass);
        $a = $container->make('scope');
        $b = $container->make('scope');
        $container->forgetScopedInstances();
        $c = $container->make('scope');
        try {
            $container->make(ResolutionFailure::class);
            throw new LogicException('Expected constructor failure.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'expected') {
                throw $error;
            }
        }
        $with = (new ReflectionProperty(Container::class, 'with'))->getValue($container);
        $stack = (new ReflectionProperty(Container::class, 'buildStack'))->getValue($container);
        $rows[] = [[get_class($first->port), get_class($second->port), get_class($third->port)], $a === $b, $a !== $c, ResolutionTrace::$events, $with, $stack];
        ResolutionLeaf::$container = null;
    }
    if ($rows[0] !== $rows[1]) {
        throw new RuntimeException('Resolver callback mutation, lifetime, contextual, alias, rebind, or failure behavior changed.');
    }
    if ($rows[0][0] !== [ResolutionLeaf::class, ResolutionOther::class, ResolutionLeaf::class]) {
        throw new RuntimeException('Resolver fixture did not exercise live binding changes.');
    }
    $compiled = array_filter($manifest['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'resolution' && $diagnostic->status === 'compiled');
    if ($compiled !== []) {
        $policies = (new ReflectionClass(Anneal\Generated\Container::class))->getStaticPropertyValue('__annealResolutionPolicies');
        if (($policies[Anneal\Generated\Container::class] ?? null) !== true) {
            throw new RuntimeException('Resolver test did not activate its generated stages.');
        }
        eval('class ResolutionCustom extends \\Anneal\\Generated\\Container { public int $lookups = 0; public function getAlias($abstract) { $this->lookups++; return parent::getAlias($abstract); } }');
        $custom = new ResolutionCustom;
        $custom->make(ResolutionOther::class);
        $policies = (new ReflectionClass(Anneal\Generated\Container::class))->getStaticPropertyValue('__annealResolutionPolicies');
        if ($custom->lookups === 0 || ($policies[ResolutionCustom::class] ?? null) !== false) {
            throw new RuntimeException('Custom lookup override bypassed native resolution.');
        }
    }
    echo "Resolver live callbacks, bindings, scopes, aliases, failures and override fallback passed.\n";
} finally {
    ResolutionLeaf::$container = null;
    Filesystem::remove($root);
}
