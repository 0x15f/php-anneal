<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Config\Repository;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;

final class GraphAttributeLog
{
    public static array $events = [];

    public static array $parameters = [];

    public static int $constructed = 0;

    public static array $nativeFrames = [];

    public static bool $throw = false;

    public static function live(): int
    {
        return count(array_filter(self::$parameters, static fn ($weak) => $weak->get() !== null));
    }
}
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PARAMETER)]
final class GraphAttribute implements ContextualAttribute
{
    public function __construct(public string $label)
    {
        GraphAttributeLog::$constructed++;
    }

    public static function resolve(self $attribute, $container, ?ReflectionParameter $parameter = null): string
    {
        GraphAttributeLog::$events[] = ['resolve', $attribute->label, $parameter?->getName(), GraphAttributeLog::live()];
        if ($parameter !== null) {
            GraphAttributeLog::$parameters[] = WeakReference::create($parameter);
        }

        return $container->make('config')->get('example.label').':'.$attribute->label;
    }

    public static function after(self $attribute, $value): void
    {
        GraphAttributeLog::$events[] = ['after', $attribute->label, is_object($value) ? $value::class : $value, GraphAttributeLog::live()];
        if (GraphAttributeLog::$throw && is_object($value)) {
            throw new RuntimeException('attribute-failure');
        }
    }
}
class GraphAttributeLeaf {}
#[GraphAttribute('class')]
class GraphAttributedService
{
    public function __construct(#[GraphAttribute('parameter')] public string $label, public GraphAttributeLeaf $leaf)
    {
        GraphAttributeLog::$events[] = ['constructor', $label, GraphAttributeLog::live()];
        GraphAttributeLog::$nativeFrames[] = count(array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn ($frame) => in_array($frame['function'], ['make', 'resolve', 'build'], true)));
    }
}
class GraphAttributeEntry
{
    public function __construct(public GraphAttributedService $service, public GraphAttributeLeaf $tail) {}
}
#[Scoped]
class GraphAttributeScope
{
    public function __construct(public GraphAttributeLeaf $leaf) {}
}
class GraphAttributeScopeEntry
{
    public function __construct(public GraphAttributeScope $scope) {}
}

$root = sys_get_temp_dir().'/anneal-graph-attributes-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
try {
    $intrinsics = [...(in_array('--stages', $argv, true) ? ['framework.stock-helpers', 'graphs.stages'] : []), ...(in_array('--noop', $argv, true) ? ['attributes.noop'] : [])];
    $manifest = (new Compiler)->run(new Configuration($root, classes: [GraphAttributeEntry::class, GraphAttributeScopeEntry::class], passes: ['container', 'graphs'], intrinsics: $intrinsics));
    foreach ([GraphAttributedService::class, GraphAttributeScope::class] as $class) {
        $compiled = array_filter($manifest['diagnostics'], static fn ($d) => $d->pass === 'graphs' && $d->status === 'compiled' && $d->symbol === $class);
        if (count($compiled) !== 1 || ! $manifest['dependency_graph']['nodes'][$class]['class_attributes']) {
            throw new RuntimeException('Attributed graph node was not compiled: '.$class);
        }
    }
    if (GraphAttributeLog::$constructed !== 0) {
        throw new RuntimeException('Planning instantiated an attribute.');
    }
    require $root.'/.anneal/autoload.php';
    $rows = [];
    $containers = [];
    $frames = [];
    foreach ([new Container, new Anneal\Generated\Container] as $container) {
        $containers[] = WeakReference::create($container);
        GraphAttributeLog::$events = GraphAttributeLog::$parameters = [];
        GraphAttributeLog::$constructed = 0;
        GraphAttributeLog::$nativeFrames = [];
        $config = new Repository(['example' => ['label' => 'first']]);
        $container->instance('config', $config);
        $container->afterResolvingAttribute(GraphAttribute::class, static function ($attribute, $value, $container) {
            GraphAttributeLog::$events[] = ['callback', $attribute->label, is_object($value) ? $value::class : $value, GraphAttributeLog::live()];
            if (is_object($value) && ! $container->bound(GraphAttributeLeaf::class)) {
                $container->singleton(GraphAttributeLeaf::class);
            }
        });
        $firstEntry = $container->make(GraphAttributeEntry::class);
        $first = $firstEntry->service;
        $values = [$first->label, GraphAttributeLog::live()];
        $config->set('example.label', 'second');
        $container->whenHasAttribute(GraphAttribute::class, static fn ($attribute) => 'replacement:'.$attribute->label);
        $secondEntry = $container->make(GraphAttributeEntry::class);
        $second = $secondEntry->service;
        $values[] = [$second->label, $first !== $second, $first->leaf !== $second->leaf, GraphAttributeLog::live()];
        $scope = $container->make(GraphAttributeScopeEntry::class)->scope;
        $values[] = $scope === $container->make(GraphAttributeScopeEntry::class)->scope;
        $container->forgetScopedInstances();
        $values[] = $scope !== $container->make(GraphAttributeScopeEntry::class)->scope;
        $values[] = [$first->leaf !== $firstEntry->tail, $second->leaf === $secondEntry->tail];
        GraphAttributeLog::$throw = true;
        try {
            $container->make(GraphAttributeEntry::class);
            throw new LogicException('Expected attribute failure.');
        } catch (RuntimeException $error) {
            $values[] = [$error::class, $error->getMessage()];
        }
        unset($error);
        GraphAttributeLog::$throw = false;
        $values[] = GraphAttributeLog::live();
        $values[] = (new ReflectionProperty(Container::class, 'with'))->getValue($container);
        $rows[] = [$values, GraphAttributeLog::$events, GraphAttributeLog::$constructed];
        $frames[] = GraphAttributeLog::$nativeFrames;
        unset($container, $config, $first, $second, $firstEntry, $secondEntry, $scope);
    }
    gc_collect_cycles();
    foreach ($containers as $weak) {
        if ($weak->get() !== null) {
            throw new RuntimeException('Attribute graph retained a container.');
        }
    }
    if ($rows[0] !== $rows[1] || $rows[0][0][0] !== 'first:parameter' || $rows[0][0][1] !== 0 || $rows[0][0][2] !== ['replacement:parameter', true, true, 0] || ! $rows[0][0][3] || ! $rows[0][0][4]) {
        throw new RuntimeException('Attributed graph behavior differs: '.json_encode($rows));
    }
    if ($frames[1][1] >= $frames[0][1] || $rows[0][0][5] !== [true, true]) {
        throw new RuntimeException('Attributed graphs did not remove native frames or preserve callback binding mutations.');
    }
    $policies = (new ReflectionClass(Anneal\Generated\Container::class))->getStaticPropertyValue('__annealGraphPolicies');
    if (($policies[Anneal\Generated\Container::class] ?? null) !== true) {
        throw new RuntimeException('Attributed factory policy was not active.');
    }
    echo "PASS attributed graph wiring, fresh parameter reflection, live handlers/configuration, scopes, exceptions and container lifetime\n";
} finally {
    Filesystem::remove($root);
}
