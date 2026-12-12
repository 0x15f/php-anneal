<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Generated\GraphDefinition;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;

interface FactoryPort {}
interface FactoryThrowPort {}
class FactoryThrowingPort implements FactoryThrowPort
{
    public function __construct()
    {
        throw new RuntimeException('binding-failure');
    }
}
class FactoryThrowEntry
{
    public function __construct(public FactoryThrowPort $port) {}
}
class FactoryTrace
{
    public static Container $container;

    public static array $events = [];

    public static ?Closure $mutate = null;

    public static array $nativeCalls = [];

    public static function record(string $name): void
    {
        $stack = (new ReflectionProperty(Container::class, 'buildStack'))->getValue(self::$container);
        $with = (new ReflectionProperty(Container::class, 'with'))->getValue(self::$container);
        self::$events[] = [$name, array_map(static fn ($entry) => is_int($entry) || (is_string($entry) && strlen($entry) === 32 && ctype_xdigit($entry)) ? 'binding' : $entry, $stack), $with, key($stack)];
        if ($name === 'leaf' && self::$nativeCalls === []) {
            self::$nativeCalls = array_values(array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn ($frame) => in_array($frame['function'], ['make', 'resolve', 'build'], true)));
        }
    }
}
class FactoryLeaf implements FactoryPort
{
    public function __construct()
    {
        FactoryTrace::record('leaf');
        if (($mutate = FactoryTrace::$mutate) !== null) {
            FactoryTrace::$mutate = null;
            $mutate(FactoryTrace::$container);
        }
    }
}
class FactoryOther implements FactoryPort
{
    public function __construct()
    {
        FactoryTrace::record('other');
    }
}
class FactoryBranch
{
    public function __construct(public FactoryPort $port)
    {
        FactoryTrace::record('branch');
    }
}
class FactoryRoot
{
    public function __construct(public FactoryPort $port, public FactoryBranch $branch)
    {
        FactoryTrace::record('root');
    }
}
class FactoryEntry
{
    public function __construct(public FactoryRoot $graph) {}
}
trait FactoryMakeAudit
{
    public array $calls = [];

    public function make($abstract, array $parameters = [])
    {
        $this->calls[] = $abstract;

        return parent::make($abstract, $parameters);
    }
}
trait FactoryContextAudit
{
    public array $contextCalls = [];

    protected function findInContextualBindings($abstract)
    {
        $this->contextCalls[] = $abstract;

        return parent::findInContextualBindings($abstract);
    }
}
class FactoryNativeContextAudit extends Container
{
    use FactoryContextAudit;
}
trait FactoryStageAudit
{
    public array $stageCalls = [];

    protected function getConcrete($abstract)
    {
        $this->stageCalls[] = ['concrete', $abstract];

        return parent::getConcrete($abstract);
    }

    protected function getExtenders($abstract)
    {
        $this->stageCalls[] = ['extenders', $abstract];

        return parent::getExtenders($abstract);
    }

    public function isShared($abstract)
    {
        $this->stageCalls[] = ['shared', $abstract];

        return parent::isShared($abstract);
    }
}
class FactoryNativeStageAudit extends Container
{
    use FactoryStageAudit;
}
class FactoryFailure
{
    public function __construct(public FactoryPort $port)
    {
        throw new RuntimeException('factory-failure');
    }
}
class FactoryEphemeral implements FactoryPort
{
    public function __destruct()
    {
        FactoryTrace::record('destruct');
    }
}
class FactoryFailureEntry
{
    public function __construct(public FactoryFailure $failure) {}
}
class FactoryNativeAudit extends Container
{
    use FactoryMakeAudit;
}

$root = sys_get_temp_dir().'/elide-graphs-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
try {
    $metadata = new Container;
    $metadata->bind(FactoryPort::class, FactoryLeaf::class);
    $metadata->bind(FactoryThrowPort::class, FactoryThrowingPort::class);
    $manifest = (new Compiler)->run(new Configuration($root, classes: [FactoryEntry::class, FactoryRoot::class, FactoryBranch::class, FactoryLeaf::class, FactoryOther::class, FactoryFailure::class, FactoryFailureEntry::class, FactoryThrowingPort::class, FactoryThrowEntry::class], passes: ['container', 'graphs'], intrinsics: [...(in_array('--stock-helpers', $argv, true) || in_array('--stages', $argv, true) ? ['framework.stock-helpers'] : []), ...(in_array('--stages', $argv, true) ? ['graphs.stages'] : [])]), application: $metadata);
    require $root.'/.elide/autoload.php';
    eval('class FactoryManualApplication extends \\Illuminate\\Foundation\\Application { use \\Elide\\Generated\\BuildsServices, \\Elide\\Generated\\GraphFactories; }');
    $compiled = array_filter($manifest['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'graphs' && $diagnostic->status === 'compiled');
    $stockHelpers = in_array('--stock-helpers', $argv, true) || in_array('--stages', $argv, true);
    if ($stockHelpers && $compiled === []) {
        throw new RuntimeException('Supported SDK graph protocol did not compile: '.json_encode($manifest['diagnostics']));
    }
    if ($stockHelpers && GraphDefinition::POLICY['inline_stages'] !== in_array('--stages', $argv, true)) {
        throw new RuntimeException('SDK graph stage lowering did not select the requested path.');
    }
    if (! $stockHelpers && ($compiled !== [] || (new ReflectionMethod(Elide\Generated\Container::class, 'build'))->getDeclaringClass()->getName() !== Container::class)) {
        throw new RuntimeException('Ordinary graph factories must retain native construction.');
    }
    $rows = [];
    $nativeCalls = [];
    foreach ([new Container, new Elide\Generated\Container, new Application($root), new Elide\Generated\Application($root), new Application($root), new FactoryManualApplication($root)] as $app) {
        FactoryTrace::$container = $app;
        FactoryTrace::$events = [];
        FactoryTrace::$nativeCalls = [];
        $app->bind(FactoryPort::class, FactoryLeaf::class);
        $binding = $app->getBindings()[FactoryPort::class]['concrete'];
        $weakBinding = WeakReference::create($binding);
        unset($binding);
        $objects = [];
        $take = static function () use ($app, &$objects): void {
            $graph = $app->make(FactoryEntry::class)->graph;
            $objects[] = [get_class($graph->port), get_class($graph->branch->port), $graph->port === $graph->branch->port];
        };
        $take();
        // Sample steady-state frames after the guarded SDK helper warmup.
        FactoryTrace::$nativeCalls = [];
        $app->make(FactoryEntry::class);
        $nativeCalls[] = count(FactoryTrace::$nativeCalls);
        $app->singleton(FactoryPort::class, FactoryLeaf::class);
        if ($weakBinding->get() !== null) {
            throw new RuntimeException('A replaced binding closure was retained by graph metadata.');
        }
        $take();
        $app->forgetInstance(FactoryPort::class);
        $app->scoped(FactoryPort::class, FactoryLeaf::class);
        $take();
        $app->forgetScopedInstances();
        $take();
        $app->bind(FactoryPort::class, FactoryLeaf::class);
        FactoryTrace::$mutate = static function ($container) {
            $container->bind(FactoryPort::class, FactoryOther::class);
            $container->afterResolving(FactoryPort::class, static function ($port) {
                FactoryTrace::record('after:'.get_class($port));
            });
        };
        $take();
        $app->when(FactoryRoot::class)->needs(FactoryPort::class)->give(FactoryLeaf::class);
        $take();
        $app->beforeResolving(static function ($abstract) {
            FactoryTrace::record('before:'.$abstract);
        });
        $take();
        $rows[] = [$objects, FactoryTrace::$events];
    }
    if ($rows[0] !== $rows[1] || $rows[2] !== $rows[3] || $rows[4] !== $rows[5]) {
        throw new RuntimeException('Graph factories changed construction, binding frames, live mutations or lifetimes: '.json_encode($rows));
    }
    if ($rows[0][0][0] !== [FactoryLeaf::class, FactoryLeaf::class, false]
        || $rows[0][0][1] !== [FactoryLeaf::class, FactoryLeaf::class, true]
        || $rows[0][0][4] !== [FactoryLeaf::class, FactoryOther::class, false]) {
        throw new RuntimeException('Graph fixture did not exercise transient/shared services and mid-graph mutation.');
    }
    if ($compiled !== []) {
        $applicationCompiled = GraphDefinition::POLICY['application'] !== [];
        if ($nativeCalls[1] >= $nativeCalls[0] || ($applicationCompiled && ($nativeCalls[3] >= $nativeCalls[2] || $nativeCalls[5] >= $nativeCalls[4]))) {
            throw new RuntimeException('Graph factories did not eliminate nested make/resolve/build frames.');
        }
        foreach ([Elide\Generated\Container::class, Elide\Generated\Application::class, FactoryManualApplication::class] as $class) {
            $policies = (new ReflectionClass($class))->getStaticPropertyValue('__elideGraphPolicies');
            $expected = $class === Elide\Generated\Container::class || $applicationCompiled;
            if (($policies[$class] ?? null) !== $expected) {
                throw new RuntimeException('Executable graph factory policy did not activate: '.$class);
            }
        }
    }
    eval('class FactoryCompiledAudit extends \\Elide\\Generated\\Container { use \\FactoryMakeAudit; }');
    $audits = [];
    foreach ([new FactoryNativeAudit, new FactoryCompiledAudit] as $app) {
        FactoryTrace::$container = $app;
        $app->bind(FactoryPort::class, static fn () => new FactoryOther);
        $app->make(FactoryEntry::class);
        $audits[] = $app->calls;
    }
    if ($audits[0] !== $audits[1]) {
        throw new RuntimeException('Graph factory bypassed a custom make override or opaque factory.');
    }
    eval('class FactoryCompiledContextAudit extends \\Elide\\Generated\\Container { use \\FactoryContextAudit; }');
    $contextCalls = [];
    foreach ([new FactoryNativeContextAudit, new FactoryCompiledContextAudit] as $app) {
        FactoryTrace::$container = $app;
        $app->bind(FactoryPort::class, FactoryLeaf::class);
        $app->make(FactoryEntry::class);
        $contextCalls[] = $app->contextCalls;
    }
    if ($contextCalls[0] !== $contextCalls[1] || ($stockHelpers && GraphDefinition::POLICY['legacy_contextual'] && $contextCalls[0] === [])) {
        throw new RuntimeException('Legacy contextual helper override was bypassed.');
    }
    $aliasRows = [];
    foreach ([new Container, new Elide\Generated\Container] as $app) {
        FactoryTrace::$container = $app;
        FactoryTrace::$events = [];
        $app->bind(FactoryPort::class, FactoryLeaf::class);
        FactoryTrace::$mutate = static fn ($container) => $container->alias(FactoryPort::class, 'port-alias');
        $app->make(FactoryEntry::class);
        $app->make('port-alias');
        $aliasRows[] = FactoryTrace::$events;
    }
    if ($aliasRows[0] !== $aliasRows[1]) {
        throw new RuntimeException('Mid-construction abstract alias mutation changed graph behavior.');
    }
    eval('class FactoryCompiledStageAudit extends \\Elide\\Generated\\Container { use \\FactoryStageAudit; }');
    $stageCalls = [];
    foreach ([new FactoryNativeStageAudit, new FactoryCompiledStageAudit] as $app) {
        FactoryTrace::$container = $app;
        $app->bind(FactoryPort::class, FactoryLeaf::class);
        $app->make(FactoryEntry::class);
        $stageCalls[] = $app->stageCalls;
    }
    if ($stageCalls[0] !== $stageCalls[1] || $stageCalls[0] === []) {
        throw new RuntimeException('Virtual SDK stage hooks were bypassed.');
    }
    $mutationRows = [];
    foreach ([new Container, new Elide\Generated\Container] as $app) {
        FactoryTrace::$container = $app;
        FactoryTrace::$events = [];
        $app->bind(FactoryPort::class, FactoryLeaf::class);
        FactoryTrace::$mutate = static function ($container) {
            $container->singleton(FactoryRoot::class);
            $container->extend(FactoryRoot::class, static function ($object) {
                FactoryTrace::record('root-extender');

                return $object;
            });
        };
        $first = $app->make(FactoryEntry::class)->graph;
        $second = $app->make(FactoryEntry::class)->graph;
        $mutationRows[] = [$first === $second, FactoryTrace::$events];
    }
    if ($mutationRows[0] !== $mutationRows[1] || ! $mutationRows[0][0]) {
        throw new RuntimeException('Extender/sharing changes during construction were frozen.');
    }
    $cacheRows = [];
    foreach ([new Container, new Elide\Generated\Container] as $app) {
        FactoryTrace::$container = $app;
        $app->bind(FactoryPort::class, FactoryLeaf::class);
        $snapshots = [];
        foreach ([null, static fn () => 'testing', null] as $environment) {
            $app->resolveEnvironmentUsing($environment);
            $app->make(FactoryEntry::class);
            $snapshot = [];
            foreach (['checkedForAttributeBindings', 'checkedForSingletonOrScopedAttributes', 'scopedInstances'] as $property) {
                $snapshot[$property] = (new ReflectionProperty(Container::class, $property))->getValue($app);
                ksort($snapshot[$property]);
            }
            $snapshots[] = $snapshot;
        }
        $cacheRows[] = $snapshots;
    }
    if ($cacheRows[0] !== $cacheRows[1]) {
        throw new RuntimeException('Live environment or SDK attribute discovery caches changed.');
    }
    $boundaries = [];
    foreach ([new Container, new Elide\Generated\Container] as $app) {
        FactoryTrace::$container = $app;
        FactoryTrace::$events = [];
        $app->bind(FactoryPort::class, static fn () => new FactoryOther);
        $first = $app->make(FactoryEntry::class)->graph;
        $provided = new FactoryOther;
        $app->instance(FactoryPort::class, $provided);
        $second = $app->make(FactoryEntry::class)->graph;
        $app->bind(FactoryPort::class, FactoryEphemeral::class);
        try {
            $app->make(FactoryFailureEntry::class);
            throw new LogicException('Expected graph construction failure.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'factory-failure') {
                throw $error;
            }
        }
        unset($error);
        $boundaries[] = [get_class($first->port), $second->port === $provided, $second->branch->port === $provided,
            FactoryTrace::$events, (new ReflectionProperty(Container::class, 'with'))->getValue($app),
            (new ReflectionProperty(Container::class, 'buildStack'))->getValue($app)];
    }
    if ($boundaries[0] !== $boundaries[1]) {
        throw new RuntimeException('Opaque factory, provided instance or graph failure cleanup changed: '.json_encode($boundaries));
    }
    if (! in_array('destruct', array_column($boundaries[0][3], 0), true)) {
        throw new RuntimeException('Graph failure test did not exercise argument destruction.');
    }
    $retention = [];
    FactoryTrace::$container = new Container;
    foreach ([Container::class, Elide\Generated\Container::class] as $class) {
        $app = new $class;
        $owner = new Container;
        $owner->bind(FactoryThrowPort::class, FactoryThrowingPort::class);
        $closure = $owner->getBindings()[FactoryThrowPort::class]['concrete'];
        $app->bind(FactoryThrowPort::class, $closure);
        $weak = [WeakReference::create($app), WeakReference::create($owner), WeakReference::create($closure)];
        try {
            $app->make(FactoryThrowEntry::class);
            throw new LogicException('Expected binding construction failure.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'binding-failure') {
                throw $error;
            }
        }
        unset($app, $owner, $closure);
        gc_collect_cycles();
        $before = array_map(static fn ($reference) => $reference->get() !== null, $weak);
        unset($error);
        gc_collect_cycles();
        $retention[] = [$before, array_map(static fn ($reference) => $reference->get() !== null, $weak)];
    }
    if ($retention[0] !== $retention[1] || $retention[1][1] !== [false, false, false]) {
        throw new RuntimeException('Binding factory exception argument retention or weak-cache release changed: '.json_encode($retention));
    }
    echo "Executable graph factories preserve native construction frames, transients, shared/scoped lifetimes, rebinding and contextual mutations.\n";
} finally {
    FactoryTrace::$mutate = null;
    Filesystem::remove($root);
}
