<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Compiler\PureGraphCompiler;
use Elide\Configuration;
use Elide\Generated\HoistedDefinitionProbe;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;

interface HoistedPort {}
class HoistedService implements HoistedPort {}
class HoistedLeaf {}
class HoistedUnprovenRoot
{
    public function __construct(public HoistedPort $port) {}
}
class HoistedTwig
{
    public function __construct(public HoistedLeaf $leaf) {}
}
class HoistedBranch
{
    public function __construct(public HoistedTwig $twig) {}
}
class HoistedRoot
{
    public function __construct(public HoistedPort $port, public HoistedBranch $branch) {}
}

$root = sys_get_temp_dir().'/elide-di-hoisting-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
try {
    $configuration = new Configuration($root, classes: [HoistedRoot::class], passes: ['container', 'graphs'], intrinsics: ['framework.stock-helpers', 'graphs.stages', 'graphs.pure', 'graphs.instances']);
    (new Compiler)->run($configuration, application: new Container);
    require $root.'/.elide/autoload.php';
    $method = new ReflectionMethod(Elide\Generated\Container::class, '__elideMixed_'.substr(hash('sha256', HoistedRoot::class), 0, 20));
    $container = new Elide\Generated\Container;
    $port = new HoistedService;
    $container->instance(HoistedPort::class, $port);
    $container->make(HoistedRoot::class);
    if (! $method->invoke($container) instanceof HoistedRoot) {
        throw new RuntimeException('Warm recursive graph did not activate.');
    }
    // Memoized preflight must never survive one factory invocation.
    $calls = 0;
    $container->afterResolving(static function () use (&$calls) {
        $calls++;
    });
    if ($method->invoke($container) !== null) {
        throw new RuntimeException('A previous successful preflight hid a newly installed callback.');
    }
    $resolved = $container->make(HoistedRoot::class);
    if ($calls !== 4 || $resolved->port !== $port) {
        throw new RuntimeException('Native fallback lost transient callback behavior or cache identity.');
    }
    $branch = $resolved->branch;
    $container->instance(HoistedBranch::class, $branch);
    $container->alias('missing-descendant', HoistedLeaf::class);
    $cached = $method->invoke($container);
    if (! $cached instanceof HoistedRoot || $cached->branch !== $branch || $calls !== 4) {
        throw new RuntimeException('A cached parent evaluated descendant preflight or resolving callbacks.');
    }
    $selected = new Elide\Generated\Container;
    $selected->instance(HoistedPort::class, $port);
    $selected->make(HoistedRoot::class);
    $twig = $selected->make(HoistedTwig::class);
    $selected->instance(HoistedTwig::class, $twig);
    $selected->alias('missing-leaf', HoistedLeaf::class);
    $selected->beforeResolving(HoistedLeaf::class, static function () {
        throw new RuntimeException('A cached intermediate parent resolved its descendant.');
    });
    $selectedRoot = $method->invoke($selected);
    if (! $selectedRoot instanceof HoistedRoot || $selectedRoot->branch->twig !== $twig) {
        throw new RuntimeException('A cached intermediate parent failed to cut off deep preflight.');
    }
    $preflight = new Elide\Generated\Container;
    $preflight->instance(HoistedPort::class, $port);
    $preflight->make(HoistedRoot::class);
    $resolvedState = new ReflectionProperty(Container::class, 'resolved');
    $resolvedState->setValue($preflight, []);
    $preflight->alias('missing-leaf', HoistedLeaf::class);
    if ($method->invoke($preflight) !== null || $resolvedState->getValue($preflight) !== []) {
        throw new RuntimeException('A failed deep preflight wrote partial resolution state.');
    }
    $aliases = new ReflectionProperty(Container::class, 'aliases');
    $aliases->setValue($preflight, []);
    $preflight->forgetInstance(HoistedPort::class);
    if ($method->invoke($preflight) !== null) {
        throw new RuntimeException('A missing opaque dependency passed preflight.');
    }
    $preflight->instance(HoistedPort::class, $port);
    $instances = new ReflectionProperty(Container::class, 'instances');
    $live = $instances->getValue($preflight);
    $live[HoistedLeaf::class] = new stdClass;
    $instances->setValue($preflight, $live);
    if ($method->invoke($preflight) !== null || $resolvedState->getValue($preflight) !== []) {
        throw new RuntimeException('An incompatible deep cache entry allocated or wrote state.');
    }
    $preflight->instance(HoistedLeaf::class, new HoistedLeaf);
    if (! $method->invoke($preflight) instanceof HoistedRoot) {
        throw new RuntimeException('Correcting deep live state did not re-enable construction.');
    }
    $rows = [];
    foreach ([Container::class, Elide\Generated\Container::class] as $type) {
        $current = new $type;
        $current->instance(HoistedPort::class, $port);
        $current->make(HoistedRoot::class);
        $events = [];
        $current->afterResolving(static function ($object) use (&$events) {
            $events[] = $object::class;
        });
        $object = $current->make(HoistedRoot::class);
        $rows[] = [$events, $object->port === $port, $object->branch->twig->leaf::class];
    }
    if ($rows[0] !== $rows[1]) {
        throw new RuntimeException('Hoisted preflight changed native construction behavior.');
    }
    // A direct private-helper invocation must still prove root identity.
    $planner = new PureGraphCompiler;
    $unproven = $planner->cached(HoistedUnprovenRoot::class, $root);
    $unproven['definition'] = [];
    $helper = $planner->cachedMethod('unproven', $unproven);
    eval('namespace Elide\\Generated; class HoistedDefinitionProbe extends Container { private static array $__elideGraphPolicies = []; '.$helper.' public function probe() { return $this->unproven(); } }');
    $probe = new HoistedDefinitionProbe;
    $probe->instance(HoistedPort::class, $port);
    if ($probe->probe() !== null) {
        throw new RuntimeException('A default helper invocation skipped root definition identity.');
    }
    $buildSource = file_get_contents($root.'/.elide/BuildsServices.php');
    $rootCase = substr($buildSource, strpos($buildSource, 'case \\HoistedRoot::class:'));
    $identity = strpos($rootCase, 'DefinitionPlan::accepts');
    $provenEntry = strpos($rootCase, '__elideMixed_');
    if ($identity === false || $provenEntry === false || $identity >= $provenEntry || ! str_starts_with(substr($rootCase, $provenEntry + strlen('__elideMixed_') + 20), '(true)')) {
        throw new RuntimeException('A generated root fast entry preceded identity proof.');
    }
    echo "PASS invocation-local recursive preflight, callback changes, cached-parent boundaries and native parity\n";
} finally {
    Filesystem::remove($root);
}
