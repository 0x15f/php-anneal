<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use StructuralFixture\Leaf;
use StructuralFixture\Port;

$root = sys_get_temp_dir().'/elide-structural-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/app/Root.php', <<<'SOURCE'
<?php
namespace StructuralFixture;
interface Port { public function value(): int; }
class Other implements Port { public function value(): int { return 7; } }
class Branch { public function __construct(public Port $port) {} }
class Root { public function __construct(public Port $port, public Branch $branch) {} }
class Opaque { public function __construct() { $GLOBALS['opaqueConstructions'] = ($GLOBALS['opaqueConstructions'] ?? 0) + 1; } }
class CachedRoot { public function __construct(public Opaque $opaque, public Branch $branch) {} }
class DeepLeaf {}
class DeepBranch { public function __construct(public DeepLeaf $leaf) {} }
class DeepRoot { public function __construct(public DeepBranch $branch) {} }
SOURCE);
    Filesystem::write($root.'/app/Leaf.php', '<?php namespace StructuralFixture; class Leaf implements Port { public function value(): int { return 2; } }');
    require $root.'/app/Root.php';
    require $root.'/app/Leaf.php';
    $metadata = new Container;
    $metadata->bind(Port::class, Leaf::class);
    $explicit = in_array('--pure', $argv, true);
    $configuration = new Configuration($root, passes: ['container', 'graphs'], intrinsics: $explicit ? ['framework.stock-helpers', 'graphs.stages', 'graphs.pure', 'graphs.instances'] : []);
    (new Compiler)->run($configuration, application: $metadata);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require $argv[1];
$mode = $argv[2];
$scenario = $argv[3];
$explicit = $argv[4] === 'pure';
$loads = [];
spl_autoload_register(static function ($class) use (&$loads) {
    if (str_starts_with($class, 'StructuralFixture\\')) {
        $loads[] = $class;
        require_once __DIR__.'/app/'.($class === 'StructuralFixture\Leaf' ? 'Leaf' : 'Root').'.php';
    }
});
if ($mode === 'compiled') { require __DIR__.'/.elide/autoload.php'; }
$type = $mode === 'compiled' ? Elide\Generated\Container::class : Illuminate\Container\Container::class;
$c = new $type;
$pureName = ($explicit ? '__elidePure_' : '__elideStructural_').substr(hash('sha256', 'StructuralFixture\Root'), 0, 20);
$cachedName = ($explicit ? '__elideMixed_' : '__elideStructuralCached_').substr(hash('sha256', 'StructuralFixture\CachedRoot'), 0, 20);
if ($mode === 'compiled') {
    if (!$explicit && (Elide\Generated\GraphDefinition::POLICY['inline_stages'] || Elide\Generated\GraphDefinition::POLICY['pure'])) { throw new RuntimeException('Structural candidates changed explicit graph flags.'); }
    if (!$explicit && ! in_array('Illuminate\Container\is_subclass_of', Elide\Generated\StructuralGraphDefinition::POLICY['live_helpers'], true)) { throw new RuntimeException('Before-callback helper missing from live inventory.'); }
    if ((new ReflectionMethod($c, $pureName))->invoke($c) !== null || $loads !== []) { throw new RuntimeException('Cold candidate autoloaded application declarations.'); }
}
if ($scenario === 'substitution') {
    require __DIR__.'/app/Root.php';
    eval('namespace StructuralFixture; class Leaf implements Port { public function value(): int { return 9; } }');
}
$c->bind('StructuralFixture\Port', 'StructuralFixture\Leaf');
$c->make('StructuralFixture\Root');
$c->make('StructuralFixture\Root');
$events = [];
if ($scenario === 'irrelevant-before' || $scenario === 'late-helper') {
    $c->beforeResolving(stdClass::class, static function () { throw new RuntimeException('Unrelated callback ran.'); });
}
if ($scenario === 'binding') { $c->bind('StructuralFixture\Port', 'StructuralFixture\Other'); }
if ($scenario === 'alias') { $c->alias('StructuralFixture\Other', 'StructuralFixture\Port'); }
if ($scenario === 'context') { $c->when('StructuralFixture\Branch')->needs('StructuralFixture\Port')->give('StructuralFixture\Other'); }
if ($scenario === 'extender') { $c->extend('StructuralFixture\Branch', static fn ($value) => new StructuralFixture\Branch(new StructuralFixture\Other)); }
if ($scenario === 'before') { $c->beforeResolving('StructuralFixture\Port', static function () use (&$events) { $events[] = 'before'; }); }
if ($scenario === 'failure') { $c->bind('StructuralFixture\Port', static fn () => throw new RuntimeException('live binding failure')); }
if ($scenario === 'after') { $c->afterResolving('StructuralFixture\Branch', static function () use (&$events) { $events[] = 'after'; }); }
if ($scenario === 'override-stage') {
    eval('class StructuralOverride extends '.$type.' { protected function getConcrete($abstract) { $GLOBALS["stageCalls"] = ($GLOBALS["stageCalls"] ?? 0) + 1; return parent::getConcrete($abstract); } }');
    $c = new StructuralOverride;
    $c->bind('StructuralFixture\Port', 'StructuralFixture\Leaf');
    $c->make('StructuralFixture\Root');
    $GLOBALS['stageCalls'] = 0;
}
if ($scenario === 'override-scoped') {
    eval('class StructuralScopedOverride extends '.$type.' { protected function getScopedTyped(\\ReflectionClass|string $reflection): ?string { $GLOBALS["stageCalls"] = ($GLOBALS["stageCalls"] ?? 0) + 1; return parent::getScopedTyped($reflection); } }');
    $c = new StructuralScopedOverride;
    $c->bind('StructuralFixture\\Port', 'StructuralFixture\\Leaf');
    $c->make('StructuralFixture\\Root');
}
if ($scenario === 'late-callback-alias') {
    $c->afterResolving('StructuralFixture\\LateAlias', static function () use (&$events) { $events[] = 'late-alias'; });
    if ($mode === 'compiled' && !(new ReflectionMethod($c, $pureName))->invoke($c) instanceof StructuralFixture\Root) { throw new RuntimeException('Unknown callback alias incorrectly blocks unrelated construction.'); }
    class_alias('StructuralFixture\\Branch', 'StructuralFixture\\LateAlias');
}
if ($scenario === 'cached-parent') {
    $deep = $c->make('StructuralFixture\\DeepRoot');
    $c->instance('StructuralFixture\\DeepBranch', $deep->branch);
    $c->alias('StructuralFixture\\MissingLeaf', 'StructuralFixture\\DeepLeaf');
    $c->beforeResolving('StructuralFixture\\DeepLeaf', static function () { throw new RuntimeException('Cached parent resolved an unreachable leaf.'); });
    if ($mode === 'compiled') {
        $name = ($explicit ? '__elideMixed_' : '__elideStructuralCached_').substr(hash('sha256', 'StructuralFixture\\DeepRoot'), 0, 20);
        $probe = (new ReflectionMethod($c, $name))->invoke($c);
        if (!$probe instanceof StructuralFixture\DeepRoot || $probe->branch !== $deep->branch) { throw new RuntimeException('Cached parent failed to cut off descendant guards.'); }
    }
    $again = $c->make('StructuralFixture\\DeepRoot');
    $GLOBALS['cachedParentResult'] = [$again->branch === $deep->branch, get_class($again->branch->leaf)];
}
if ($scenario === 'late-helper') {
    eval('namespace Illuminate\Container; function is_subclass_of($object, $class, $allow_string = true) { $GLOBALS["helperCalls"] = ($GLOBALS["helperCalls"] ?? 0) + 1; return \is_subclass_of($object, $class, $allow_string); }');
}
if ($mode === 'compiled' && !str_starts_with($scenario, 'unset-')) {
    $active = (new ReflectionMethod($c, $pureName))->invoke($c) instanceof StructuralFixture\Root;
    if ($active !== in_array($scenario, ['warm', 'irrelevant-before', 'cached-parent'], true)) { throw new RuntimeException('Unexpected candidate eligibility: '.$scenario); }
}
if (str_starts_with($scenario, 'unset-')) {
    $property = substr($scenario, 6);
    Closure::bind(function () use ($property) { unset($this->$property); }, $c, $c)();
}
$warnings = [];
set_error_handler(static function ($severity, $message) use (&$warnings) { $warnings[] = [$severity, str_replace(['Illuminate\\Container\\Container', 'Elide\\Generated\\Container'], 'Container', $message)]; return true; });
$events = [];
$GLOBALS['stageCalls'] = 0;
$GLOBALS['helperCalls'] = 0;
$error = null;
try { $object = str_starts_with($scenario, 'unset-') ? $c->build('StructuralFixture\Root') : $c->make('StructuralFixture\Root'); } catch (Throwable $exception) { $object = null; $error = [$exception::class, $exception->getMessage()]; }
if ($scenario === 'override-scoped' && $GLOBALS['stageCalls'] <= 0) { throw new RuntimeException('Scoped hook fixture never executed.'); }
if ($scenario === 'late-callback-alias' && $events !== ['late-alias']) { throw new RuntimeException('Late callback alias did not become observable.'); }
$rows = [$warnings, $GLOBALS['cachedParentResult'] ?? null, $object?->port->value(), $object?->branch->port->value(), $object !== null && $object->port === $object->branch->port, $error, $events, $GLOBALS['stageCalls'], $GLOBALS['helperCalls'], (new ReflectionProperty(Illuminate\Container\Container::class, 'buildStack'))->getValue($c), (new ReflectionProperty(Illuminate\Container\Container::class, 'with'))->getValue($c)];
if ($scenario === 'warm' || $scenario === 'irrelevant-before') {
    $opaque = new StructuralFixture\Opaque;
    $port = new StructuralFixture\Leaf;
    $c->instance('StructuralFixture\Opaque', $opaque);
    $c->instance('StructuralFixture\Port', $port);
    if ($mode === 'compiled' && ! (new ReflectionMethod($c, $cachedName))->invoke($c) instanceof StructuralFixture\CachedRoot) { throw new RuntimeException('Mixed cached/transient candidate did not activate.'); }
    $cached = $c->make('StructuralFixture\CachedRoot');
    $rows[] = [$cached->opaque === $opaque, $cached->branch->port === $port, $GLOBALS['opaqueConstructions']];
}
echo json_encode($rows, JSON_THROW_ON_ERROR);
SOURCE);
    $loader = getenv('ELIDE_STRUCTURAL_PROTOTYPE') ?: dirname(__DIR__).'/vendor/autoload.php';
    foreach (['warm', 'irrelevant-before', 'binding', 'alias', 'context', 'extender', 'before', 'after', 'failure', 'override-stage', 'late-helper', 'substitution', 'override-scoped', 'late-callback-alias', 'cached-parent', 'unset-bindings', 'unset-globalResolvingCallbacks', 'unset-resolvingCallbacks', 'unset-contextual', 'unset-extenders', 'unset-checkedForSingletonOrScopedAttributes'] as $scenario) {
        if ($explicit && $scenario === 'late-helper') {
            continue;
        }
        $rows = [];
        foreach (['native', 'compiled'] as $mode) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, $root.'/run.php', $loader, $mode, $scenario, $explicit ? 'pure' : 'auto'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $result = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException($mode.' '.$scenario.': '.$error);
            }
            $rows[] = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        }
        if ($rows[0] !== $rows[1]) {
            throw new RuntimeException('Structural native parity failed: '.$scenario.' '.json_encode($rows, JSON_THROW_ON_ERROR));
        }
    }
    echo "PASS guarded structural graphs without intrinsic changes, live helpers/policies, cold definitions and native mutation parity\n";
} finally {
    Filesystem::remove($root);
}
