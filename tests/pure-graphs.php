<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;
use PureFixture\StaticDefaultsRoot;

$root = sys_get_temp_dir().'/anneal-pure-graphs-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/app/Graph.php', <<<'SOURCE'
<?php
namespace PureFixture;
interface Port {}
class Other implements Port {}
class Branch { public function __construct(public Port $leaf) {} }
class Root { public function __construct(public Port $leaf, public Branch $branch) {} }
class AssignedBranch { public Port $leaf; public function __construct(Port $leaf) { $this->leaf = $leaf; } }
class AssignedRoot { public Port $leaf; public AssignedBranch $branch; public function __construct(Port $leaf, AssignedBranch $branch) { $this->branch = $branch; $this->leaf = $leaf; } }
class UntypedRoot { public $leaf = null; public function __construct(Port $leaf) { $this->leaf = $leaf; } }
class ReadonlyRoot { public readonly Port $leaf; public function __construct(Port $leaf) { $this->leaf = $leaf; } }
class MixedRoot { public Port $other; public function __construct(public Port $leaf, Port $other) { $this->other = $other; } }
class LiteralRoot { public ?string $name; public Port $leaf; public string $label = 'literal'; public int $offset = -2; public float $ratio = +0.25; public bool $enabled = true; public array $options = ['mode' => 'a', '2' => 'numeric', 'nested' => [false, null, 2.5, -7], -2 => 'signed']; public function __construct(Port $leaf, bool $enabled = true, ?string $name = null) { $this->leaf = $leaf; $this->enabled = $enabled; $this->name = $name; } }
class StaticDefaultsRoot { public static array $cache = ['initialized' => true]; public function __construct(public Port $leaf) {} }
class StaticAssignmentRoot { public static $leaf = null; public function __construct(Port $leaf) { $this->leaf = $leaf; } }
class DeferredArrayRoot { public array $values = [UndeclaredDefaults::VALUE]; public function __construct(public Port $leaf) {} }
class DeferredParameterRoot { public function __construct(public Port $leaf, public string $label = UndeclaredDefaults::VALUE) {} }
class DeferredDefaultRoot { public $flag = UndeclaredDefaults::VALUE; public function __construct(public Port $leaf) {} }
class ComputedRoot { public Port $leaf; public function __construct(Port $leaf) { $this->leaf = (static fn ($value) => $value)($leaf); } }
class NarrowRoot { public Leaf $leaf; public function __construct(Port $leaf) { $this->leaf = $leaf; } }
class StorageBase { private array $defaults = ['owner' => 'base']; public function __construct(public Port $leaf) {} public function defaults(): array { return $this->defaults; } }
class InheritedStorageRoot extends StorageBase {}
class DeferredAncestor { private $flag = UndeclaredDefaults::VALUE; }
class DeferredAncestorRoot extends DeferredAncestor { public function __construct(public Port $leaf) {} }
class ImpureAncestor { public function __construct(public Port $leaf) { $GLOBALS['impureAncestor'] = true; } }
class ImpureAncestorRoot extends ImpureAncestor {}
trait StorageConstructor { public function __construct(public Port $leaf, public bool $enabled = true) {} }
trait NestedStorageConstructor { use StorageConstructor; private array $traitDefaults = ['nested' => true]; public function traitDefaults(): array { return $this->traitDefaults; } }
class TraitConstructorRoot { use NestedStorageConstructor; }
class InheritedTraitRoot extends TraitConstructorRoot {}
trait AlternateStorageConstructor { public function __construct(public Port $leaf, public bool $enabled = false) {} }
class SelectedTraitRoot { use StorageConstructor, AlternateStorageConstructor { StorageConstructor::__construct insteadof AlternateStorageConstructor; } }
trait AliasStorageConstructor { public function wire(Port $leaf, bool $enabled = true) { $this->leaf = $leaf; $this->enabled = $enabled; } }
class AliasedTraitRoot { use AliasStorageConstructor { wire as __construct; } public Port $leaf; public bool $enabled; }
trait DeferredTraitFields { private $value = UndeclaredDefaults::VALUE; }
class DeferredTraitRoot { use DeferredTraitFields; public function __construct(public Port $leaf) {} }
trait ImpureTraitConstructor { public function __construct(public Port $leaf) { $GLOBALS['impureTrait'] = true; } }
class ImpureTraitRoot { use ImpureTraitConstructor; }
class LifetimeAncestor { public function __destruct() { $GLOBALS['ancestorDestructions'] = true; } }
class LifetimeAncestorRoot extends LifetimeAncestor { public function __construct(public Port $leaf) {} }
trait AncestorFields { public array $values = []; }
class TraitAncestor { use AncestorFields; }
class TraitAncestorRoot extends TraitAncestor { public function __construct(public Port $leaf) {} }
#[\AllowDynamicProperties] class AttributedAncestor {}
class AttributedAncestorRoot extends AttributedAncestor { public function __construct(public Port $leaf) {} }
class ReadonlyAncestor { public readonly Port $leaf; }
class ReadonlyAncestorRoot extends ReadonlyAncestor { public function __construct(Port $leaf) { $this->leaf = $leaf; } }
class ParentRoot { public function __construct(public Root $root) { $GLOBALS['parentState'] = (new \ReflectionProperty(\Illuminate\Container\Container::class, 'buildStack'))->getValue($GLOBALS['coldContainer']->get()); } }
class Impure { public function __construct(public Port $leaf) { $GLOBALS['impure'] = true; } }
class Lost { public function __construct(Port $leaf) {} }
class ConstantRoot { public const VALUE = 1; public function __construct(public Port $leaf) {} }
class DefaultRoot { public string $label = 'default'; public function __construct(public Port $leaf) {} }
SOURCE);
    if (PHP_VERSION_ID >= 80400) {
        Filesystem::write($root.'/app/Graph.php', file_get_contents($root.'/app/Graph.php').<<<'PRIVATE'

class PrivateSetAncestor { public private(set) Port $leaf; }
class PrivateSetRoot extends PrivateSetAncestor { public function __construct(Port $leaf) { $this->leaf = $leaf; } }
PRIVATE);
    }
    Filesystem::write($root.'/app/Leaf.php', <<<'SOURCE'
<?php
namespace PureFixture;
if (isset($GLOBALS['coldContainer']) && ($container = $GLOBALS['coldContainer']->get()) !== null) {
    $stack = (new \ReflectionProperty(\Illuminate\Container\Container::class, 'buildStack'))->getValue($container);
    $GLOBALS['coldStack'] = array_map(static fn ($entry) => is_string($entry) && str_starts_with($entry, 'PureFixture\\') ? $entry : 'binding', $stack);
}
class Leaf implements Port {}
SOURCE);
    Filesystem::write($root.'/app/Tick.php', '<?php declare(ticks=1); namespace PureFixture; class TickRoot { public function __construct(public Port $leaf) {} }');
    require $root.'/app/Graph.php';
    require $root.'/app/Leaf.php';
    require $root.'/app/Tick.php';
    $configuration = new Configuration($root, passes: ['container', 'graphs'], intrinsics: ['framework.stock-helpers', 'graphs.stages', 'graphs.pure']);
    Project::load($configuration, false);
    $metadata = new Container;
    $metadata->bind('PureFixture\\Port', 'PureFixture\\Leaf');
    $staticValue = (object) ['marker' => 'synthetic-runtime-static-marker'];
    $staticWeak = WeakReference::create($staticValue);
    StaticDefaultsRoot::$cache = ['live' => $staticValue];
    $defaultLoads = [];
    $defaultLoader = static function ($class) use (&$defaultLoads) {
        if ($class === 'PureFixture\\UndeclaredDefaults') {
            $defaultLoads[] = $class;
        }
    };
    spl_autoload_register($defaultLoader);
    try {
        $manifest = (new Compiler)->run($configuration, application: $metadata);
    } finally {
        spl_autoload_unregister($defaultLoader);
    }
    if ($defaultLoads !== []) {
        throw new RuntimeException('Constructor planning evaluated an initializer.');
    }
    StaticDefaultsRoot::$cache = [];
    unset($staticValue);
    gc_collect_cycles();
    if ($staticWeak->get() !== null || str_contains(json_encode($manifest, JSON_THROW_ON_ERROR), 'synthetic-runtime-static-marker')) {
        throw new RuntimeException('Planning retained or exposed live static state.');
    }
    $plans = $manifest['pure_graphs'];
    if (($plans['PureFixture\\Root']['status'] ?? null) !== 'compiled' || $plans['PureFixture\\Root']['allocations'] !== 4
        || ($plans['PureFixture\\Leaf']['status'] ?? null) !== 'skipped') {
        throw new RuntimeException('Missing compiled/skipped graph planning report.');
    }
    foreach (['ComputedRoot' => 'computed assignment', 'NarrowRoot' => 'parameter type', 'Lost' => 'Not every', 'ConstantRoot' => 'constants', 'DeferredDefaultRoot' => 'default expression', 'DeferredArrayRoot' => 'default expression', 'DeferredAncestorRoot' => 'default expression', 'ImpureAncestorRoot' => 'computed assignment', 'LifetimeAncestorRoot' => 'destructor', 'AttributedAncestorRoot' => 'attributes', 'DeferredTraitRoot' => 'default expression', 'ImpureTraitRoot' => 'computed assignment', 'ReadonlyAncestorRoot' => 'declaring scope', ...(PHP_VERSION_ID >= 80400 ? ['PrivateSetRoot' => 'declaring scope'] : [])] as $symbol => $reason) {
        $entry = $plans['PureFixture\\'.$symbol] ?? [];
        if (($entry['status'] ?? null) !== 'fallback' || ! str_contains($entry['reason'], $reason)) {
            throw new RuntimeException('Missing specific graph fallback reason for '.$symbol);
        }
    }
    $pipes = [];
    $process = proc_open([PHP_BINARY, dirname(__DIR__).'/bin/anneal', 'explain', '--project='.$root, '--json', '--no-autoload'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $report = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || json_decode($report, true, flags: JSON_THROW_ON_ERROR)['pure_graphs'] !== $plans) {
        throw new RuntimeException('CLI explain lost the graph plan report: '.$error);
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require $argv[1];
$autoload = [];
spl_autoload_register(static function ($class) use (&$autoload) { $autoload[] = $class; if ($class === 'PureFixture\\Leaf') { require_once __DIR__.'/app/Leaf.php'; } elseif (str_starts_with($class, 'PureFixture\\')) { require_once __DIR__.'/app/Graph.php'; } });
$compiled = $argv[2] === 'compiled';
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; }
$type = $compiled ? Anneal\Generated\Container::class : Illuminate\Container\Container::class;
$c = new $type;
$GLOBALS['coldContainer'] = WeakReference::create($c);
$c->bind(PureFixture\Port::class, PureFixture\Leaf::class);
$rows = [];
$take = static function () use (&$c, &$rows) {
    $object = $c->make(PureFixture\Root::class);
    $state = [];
    foreach (['resolved', 'checkedForAttributeBindings', 'checkedForSingletonOrScopedAttributes', 'with', 'buildStack'] as $name) {
        $state[$name] = (new ReflectionProperty(Illuminate\Container\Container::class, $name))->getValue($c);
    }
    $rows[] = [$object->leaf::class, $object->branch->leaf::class, $object->leaf === $object->branch->leaf, $state];
    return $object;
};
$take(); $take();
if (($GLOBALS['coldStack'] ?? []) !== [PureFixture\Root::class, 'binding']) { throw new RuntimeException('Cold dependency autoload moved outside native construction context.'); }
$rows[] = $GLOBALS['coldStack'];
$name = '__annealPure_'.substr(hash('sha256', PureFixture\Root::class), 0, 20);
if ($compiled) {
    if (! method_exists($c, $name) || ! (new ReflectionMethod($c, $name))->invoke($c) instanceof PureFixture\Root) {
        throw new RuntimeException('Warm pure graph did not activate.');
    }
    foreach ([PureFixture\Impure::class, PureFixture\Lost::class, PureFixture\ConstantRoot::class, PureFixture\TickRoot::class, PureFixture\StaticAssignmentRoot::class, PureFixture\ComputedRoot::class, PureFixture\NarrowRoot::class, PureFixture\DeferredDefaultRoot::class, PureFixture\DeferredParameterRoot::class, PureFixture\DeferredAncestorRoot::class, PureFixture\ImpureAncestorRoot::class, PureFixture\LifetimeAncestorRoot::class, PureFixture\AttributedAncestorRoot::class, PureFixture\DeferredTraitRoot::class, PureFixture\ImpureTraitRoot::class, PureFixture\ReadonlyAncestorRoot::class] as $unsupported) {
        if (method_exists($c, '__annealPure_'.substr(hash('sha256', $unsupported), 0, 20))) {
            throw new RuntimeException('Application behavior or default initialization was flattened.');
        }
    }
}
$parent = $c->make(PureFixture\ParentRoot::class);
$rows[] = [$parent->root->leaf::class, $GLOBALS['parentState']];
$first = $take(); $second = $take();
if ($first === $second || $first->leaf === $second->leaf) { throw new RuntimeException('Transient identity was cached.'); }
$c->singleton(PureFixture\Port::class, PureFixture\Leaf::class);
$take();
$c->forgetInstance(PureFixture\Port::class);
$c->bind(PureFixture\Port::class, PureFixture\Leaf::class);
$c->afterResolving(PureFixture\Leaf::class, static function ($leaf) { $GLOBALS['callbackCount'] = ($GLOBALS['callbackCount'] ?? 0) + 1; });
$take();
$rows[] = $GLOBALS['callbackCount'] ?? 0;
$reset = static function () use (&$c, $type, $take) {
    $c = new $type;
    $c->bind(PureFixture\Port::class, PureFixture\Leaf::class);
    $take(); $take();
};
$fallback = static function () use (&$c, $name, $compiled) {
    if ($compiled && (new ReflectionMethod($c, $name))->invoke($c) !== null) {
        throw new RuntimeException('Changed live policy did not reject the pure plan.');
    }
};
$reset();
$c->when(PureFixture\Root::class)->needs(PureFixture\Port::class)->give(PureFixture\Other::class);
$fallback(); $take();
$reset();
$c->extend(PureFixture\Port::class, static fn ($leaf) => new PureFixture\Other);
$fallback(); $take();
$reset();
$c->bind(PureFixture\Port::class, static function () { $GLOBALS['opaque'] = true; return new PureFixture\Other; });
$fallback(); $take(); $rows[] = $GLOBALS['opaque'] ?? false;
$reset();
$c->scoped(PureFixture\Port::class, PureFixture\Leaf::class);
$fallback(); $previous = $take(); $c->forgetScopedInstances(); $next = $take();
$rows[] = $previous->leaf !== $next->leaf;
$reset();
$c->alias(PureFixture\Other::class, PureFixture\Port::class);
$fallback(); $take();
$reset();
$c->afterResolving('FuturePureAlias', static function () { $GLOBALS['futureCallbacks'] = ($GLOBALS['futureCallbacks'] ?? 0) + 1; });
if ($compiled && ! (new ReflectionMethod($c, $name))->invoke($c) instanceof PureFixture\Root) {
    throw new RuntimeException('Unrelated callback prevented a pure graph.');
}
$take();
class_alias(PureFixture\Leaf::class, 'FuturePureAlias');
$fallback(); $take();
$rows[] = $GLOBALS['futureCallbacks'] ?? 0;
$rows[] = in_array('FuturePureAlias', $autoload, true);
$reset();
eval('class PureScopePolicy extends '.$type.' { protected function getScopedTyped(ReflectionClass|string $reflection): ?string { return "singleton"; } }');
$c = new PureScopePolicy;
$c->bind(PureFixture\Port::class, PureFixture\Leaf::class);
$take(); $take(); $fallback();
eval('class PureStoragePolicy extends '.$type.' { protected $with = []; }');
$c = new PureStoragePolicy;
$c->bind(PureFixture\Port::class, PureFixture\Leaf::class);
$take(); $take(); $fallback();
$reset();
foreach (['buildStack' => ['ambient-a', 'ambient-b'], 'with' => [[], []]] as $property => $value) {
    (new ReflectionProperty(Illuminate\Container\Container::class, $property))->setValue($c, $value);
}
$c->build(PureFixture\Root::class);
$pointers = [];
foreach (['buildStack', 'with'] as $property) {
    $value = (new ReflectionProperty(Illuminate\Container\Container::class, $property))->getValue($c);
    $pointers[$property] = [key($value), $value];
}
$rows[] = $pointers;
$reset();
foreach ([PureFixture\AssignedRoot::class, PureFixture\UntypedRoot::class, PureFixture\ReadonlyRoot::class, PureFixture\MixedRoot::class, PureFixture\DefaultRoot::class, PureFixture\LiteralRoot::class, PureFixture\StaticDefaultsRoot::class, PureFixture\InheritedStorageRoot::class, PureFixture\TraitAncestorRoot::class, PureFixture\TraitConstructorRoot::class, PureFixture\InheritedTraitRoot::class, PureFixture\AliasedTraitRoot::class, PureFixture\SelectedTraitRoot::class] as $assignedType) {
    $c->make($assignedType); $assigned = $c->make($assignedType);
    $assignedName = '__annealPure_'.substr(hash('sha256', $assignedType), 0, 20);
    if ($compiled && ! (new ReflectionMethod($c, $assignedName))->invoke($c) instanceof $assignedType) {
        throw new RuntimeException('Assignment-only constructor graph did not activate.');
    }
    $state = (new ReflectionProperty(Illuminate\Container\Container::class, 'resolved'))->getValue($c);
    $rows[] = [$assigned->leaf::class, isset($assigned->branch) ? $assigned->branch->leaf::class : null, $state];
}
// The outer resolver owns the root's lifetime, extenders and callbacks.
foreach (['singleton', 'scoped'] as $rootLifetime) {
$c = new $type;
$c->bind(PureFixture\Port::class, PureFixture\Leaf::class);
$c->make(PureFixture\Branch::class); $c->make(PureFixture\Branch::class);
$c->$rootLifetime(PureFixture\Root::class);
$rootEvents = [];
$c->beforeResolving(PureFixture\Root::class, static function () use (&$rootEvents) { $rootEvents[] = 'before'; });
$c->extend(PureFixture\Root::class, static function ($object, $container) use (&$rootEvents) {
    $resolved = (new ReflectionProperty(Illuminate\Container\Container::class, 'resolved'))->getValue($container);
    $rootEvents[] = ['extend', isset($resolved[PureFixture\Root::class])];
    return $object;
});
$c->afterResolving(PureFixture\Root::class, static function ($object, $container) use (&$rootEvents) {
    $resolved = (new ReflectionProperty(Illuminate\Container\Container::class, 'resolved'))->getValue($container);
    $rootEvents[] = ['after', isset($resolved[PureFixture\Root::class]), $container->getBindings()[PureFixture\Root::class]['shared']];
});
if ($compiled && ! (new ReflectionMethod($c, $name))->invoke($c) instanceof PureFixture\Root) {
    throw new RuntimeException('Root lifetime or callback policy prevented dependency flattening.');
}
$rootFirst = $c->make(PureFixture\Root::class);
$rootSecond = $c->make(PureFixture\Root::class);
$rows[] = [$rootFirst === $rootSecond, $rootEvents, (new ReflectionProperty(Illuminate\Container\Container::class, 'resolved'))->getValue($c)];
if ($rootLifetime === 'scoped') { $c->forgetScopedInstances(); } else { $c->forgetInstance(PureFixture\Root::class); }
$rootThird = $c->make(PureFixture\Root::class);
$rows[] = [$rootThird !== $rootFirst, $rootEvents];
}
$reset();
$cached = $c->make(PureFixture\Root::class);
$c->instance(PureFixture\Root::class, $cached);
$direct = $c->build(PureFixture\Root::class);
$rows[] = [$direct !== $cached, $c->make(PureFixture\Root::class) === $cached];
$c->alias(PureFixture\AssignedRoot::class, PureFixture\Root::class);
$direct = $c->build(PureFixture\Root::class);
$rows[] = [$direct::class, $c->make(PureFixture\Root::class)::class];
$applicationType = $compiled ? Anneal\Generated\Application::class : Illuminate\Foundation\Application::class;
$c = new $applicationType(__DIR__);
$c->bind(PureFixture\Port::class, PureFixture\Leaf::class);
$c->make(PureFixture\Branch::class); $c->make(PureFixture\Branch::class);
eval('class PureDeferredProvider extends Illuminate\\Support\\ServiceProvider { public function register() { $GLOBALS["rootProviderLoads"] = ($GLOBALS["rootProviderLoads"] ?? 0) + 1; $this->app->singleton(PureFixture\\Root::class); } }');
$c->addDeferredServices([PureFixture\Root::class => PureDeferredProvider::class]);
if ($compiled && ! (new ReflectionMethod($c, $name))->invoke($c) instanceof PureFixture\Root) {
    throw new RuntimeException('A root deferred provider prevented direct construction.');
}
$direct = $c->build(PureFixture\Root::class);
$rows[] = [$direct::class, $GLOBALS['rootProviderLoads'] ?? 0];
$provided = $c->make(PureFixture\Root::class);
$rows[] = [$provided::class, $GLOBALS['rootProviderLoads'] ?? 0, $provided === $c->make(PureFixture\Root::class)];
Illuminate\Container\Container::setInstance(null);
foreach ([PureFixture\ReadonlyAncestorRoot::class, ...(PHP_VERSION_ID >= 80400 ? [PureFixture\PrivateSetRoot::class] : [])] as $scopeType) {
$scopeContainer = new $type;
$scopeContainer->bind(PureFixture\Port::class, PureFixture\Leaf::class);
$scopeContainer->make(PureFixture\Port::class);
(new ReflectionProperty(Illuminate\Container\Container::class, 'resolved'))->setValue($scopeContainer, []);
try { $scopeContainer->make($scopeType); $scopeResult = 'allowed'; }
catch (Error $error) { $scopeResult = [$error::class, $error->getMessage()]; }
$rows[] = [$scopeResult, (new ReflectionProperty(Illuminate\Container\Container::class, 'resolved'))->getValue($scopeContainer)];
unset($scopeContainer);
}
$selected = $c->make(PureFixture\SelectedTraitRoot::class);
$rows[] = [$selected->leaf::class, $selected->enabled];
$aliased = $c->make(PureFixture\AliasedTraitRoot::class);
$rows[] = [$aliased->leaf::class, $aliased->enabled];
$trait = $c->make(PureFixture\InheritedTraitRoot::class);
$rows[] = [$trait->leaf::class, $trait->enabled, $trait->traitDefaults()];
$inherited = $c->make(PureFixture\InheritedStorageRoot::class);
$rows[] = [$inherited->leaf::class, $inherited->defaults()];
$left = $c->make(PureFixture\LiteralRoot::class); $right = $c->make(PureFixture\LiteralRoot::class);
$left->options['nested'][0] = 'changed';
$rows[] = [$right->label, $right->offset, $right->ratio, $right->enabled, $right->options];
PureFixture\StaticDefaultsRoot::$cache = ['live' => 'synthetic-live-static-value'];
$c->make(PureFixture\StaticDefaultsRoot::class);
$rows[] = PureFixture\StaticDefaultsRoot::$cache;
$reset();
$constantLoads = [];
$loader = static function ($class) use (&$constantLoads) {
    if ($class === 'PureFixture\\UndeclaredDefaults') {
        $constantLoads[] = $class;
        eval('namespace PureFixture; class UndeclaredDefaults { public const VALUE = "runtime-default"; }');
    }
};
spl_autoload_register($loader, true, true);
try {
    $overridden = $c->make(PureFixture\DeferredParameterRoot::class, ['label' => 'override']);
    if ($constantLoads !== []) { throw new RuntimeException('An overridden constant default was evaluated.'); }
    $defaulted = $c->make(PureFixture\DeferredParameterRoot::class);
    $rows[] = [$overridden->label, $defaulted->label, count($constantLoads)];
} finally {
    spl_autoload_unregister($loader);
}
$weak = WeakReference::create($c);
$c = null; gc_collect_cycles();
$rows[] = $weak->get() === null;
echo json_encode($rows, JSON_THROW_ON_ERROR);
SOURCE);
    $results = [];
    foreach (['native', 'compiled'] as $mode) {
        $pipes = [];
        $flags = [];
        foreach (['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size', 'zend.exception_ignore_args'] as $setting) {
            $flags[] = '-d';
            $flags[] = $setting.'='.ini_get($setting);
        }
        $process = proc_open([PHP_BINARY, ...$flags, $root.'/run.php', dirname(__DIR__).'/vendor/autoload.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException($mode.': '.$output.$error);
        }
        $results[$mode] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
    if ($results['native'] !== $results['compiled']) {
        foreach ($results['native'] as $position => $native) {
            if ($native !== ($results['compiled'][$position] ?? null)) {
                throw new RuntimeException('Pure graph state differs at '.$position.': '.json_encode([$native, $results['compiled'][$position] ?? null]));
            }
        }
        throw new RuntimeException('Pure graph row counts differ.');
    }
    echo "PASS warm pure graphs, discovery/resolution state, transient/scoped identity, live binding/context/alias/extender/callback fallback and weak lifetime\n";
} finally {
    Filesystem::remove($root);
}
