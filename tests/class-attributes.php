<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;

$root = sys_get_temp_dir().'/elide-class-attributes-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Targets.php', <<<'SOURCE'
<?php
namespace AttributePlanFixture;
#[\Attribute(\Attribute::TARGET_CLASS)]
class Passive { public function __construct() { $GLOBALS['events'][] = 'passive-constructed'; } }
#[\Attribute(\Attribute::TARGET_CLASS)]
class Active implements \Illuminate\Contracts\Container\ContextualAttribute {
    public static function resolve(self $attribute, $container) { return null; }
    public function __construct() { $GLOBALS['events'][] = 'active-constructed'; }
    public static function after(self $attribute, $object) { $GLOBALS['events'][] = 'active-after'; }
}
#[Passive] class Tagged { public function __construct() { $GLOBALS['events'][] = 'tagged'; } }
#[Active] class Contextual { public function __construct() { $GLOBALS['events'][] = 'contextual'; } }
#[Cold] class ColdTarget { public function __construct() { $GLOBALS['events'][] = 'cold-target'; } }
SOURCE);
    Filesystem::write($root.'/Cold.php', '<?php namespace AttributePlanFixture; $GLOBALS["events"][] = "cold-autoload"; #[\\Attribute(\\Attribute::TARGET_CLASS)] class Cold {}');
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === "AttributePlanFixture\\\\Cold") { require_once __DIR__."/../Cold.php"; } elseif (str_starts_with($class, "AttributePlanFixture\\\\")) { require_once __DIR__."/../app/Targets.php"; } });');
    foreach (['baseline' => [], 'noop' => ['attributes.noop'], 'noopstock' => ['attributes.noop', 'framework.stock-helpers']] as $mode => $intrinsics) {
        $config = new Configuration($root, output: '.elide-'.$mode, passes: ['container'], intrinsics: $intrinsics);
        Project::load($config, false);
        $manifest = (new Compiler)->run($config);
        if ($mode === 'noopstock' && count(array_filter($manifest['diagnostics'], static fn ($d) => $d->pass === 'attributes' && $d->status === 'compiled' && in_array($d->symbol, ['AttributePlanFixture\\Tagged', 'AttributePlanFixture\\ColdTarget', 'AttributePlanFixture\\Contextual'], true))) !== 3) {
            throw new RuntimeException('No-op class plans did not compile: '.json_encode($manifest['diagnostics']));
        }
    }
    if (isset($GLOBALS['events'])) {
        throw new RuntimeException('Compilation executed an attribute or constructor.');
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$mode = $argv[1];
$early = ($argv[3] ?? 'late') === 'early';
$stock = ($argv[3] ?? '') === 'stock';
if ($mode !== 'native') { require __DIR__.'/.elide-'.$mode.'/autoload.php'; }
$container = $mode === 'native' ? new \Illuminate\Container\Container : new \Elide\Generated\Container;
$GLOBALS['events'] = [];
if ($early) { eval('namespace Illuminate\\Container; function is_a(...$args) { $GLOBALS["events"][] = "namespace-is-a"; return \\is_a(...$args); }'); }
foreach ([\AttributePlanFixture\Tagged::class, \AttributePlanFixture\Tagged::class, \AttributePlanFixture\ColdTarget::class, \AttributePlanFixture\ColdTarget::class, \AttributePlanFixture\Contextual::class, \AttributePlanFixture\Contextual::class] as $class) { $container->build($class); }
if ($mode === 'noopstock' && $stock) {
    $inert = (new ReflectionClass(\Elide\Runtime\ClassAttributePlan::class))->getStaticPropertyValue('inert');
    if (($inert[\AttributePlanFixture\Tagged::class] ?? null) !== true || ($inert[\AttributePlanFixture\ColdTarget::class] ?? null) !== true || ($inert[\AttributePlanFixture\Contextual::class] ?? null) !== false) { throw new RuntimeException('No-op metadata paths were not active.'); }
}
$container->afterResolvingAttribute(\AttributePlanFixture\Passive::class, static function ($attribute, $object) { $GLOBALS['events'][] = 'live-callback'; });
$container->build(\AttributePlanFixture\Tagged::class);
(new ReflectionProperty(\Illuminate\Container\Container::class, 'afterResolvingAttributeCallbacks'))->setValue($container, []);
$container->build(\AttributePlanFixture\Tagged::class);
$samples = [];
if (($argv[2] ?? '') === '--benchmark' && ! $early) {
    $trace = $GLOBALS['events'];
    for ($i = 0; $i < 2048; $i++) { $container->build(\AttributePlanFixture\Tagged::class); }
    for ($round = 0; $round < 9; $round++) {
        $GLOBALS['events'] = [];
        $start = hrtime(true);
        for ($i = 0; $i < 20000; $i++) { $container->build(\AttributePlanFixture\Tagged::class); }
        $samples[] = (hrtime(true) - $start) / 20000;
    }
    $GLOBALS['events'] = $trace;
    sort($samples);
}
if (! $early && ! $stock) { eval('namespace Illuminate\\Container; function is_a(...$args) { $GLOBALS["events"][] = "namespace-is-a"; return \\is_a(...$args); }'); }
$container->build(\AttributePlanFixture\Tagged::class);
$parent = $mode === 'native' ? '\\Illuminate\\Container\\Container' : '\\Elide\\Generated\\Container';
eval('class CustomAttributeContainer extends '.$parent.' { protected function getCallbacksForType($abstract, $object, array $callbacksPerType) { $GLOBALS["events"][] = "custom-callback-query"; return parent::getCallbacksForType($abstract, $object, $callbacksPerType); } }');
$custom = new CustomAttributeContainer;
$custom->build(\AttributePlanFixture\Tagged::class);
$custom->build(\AttributePlanFixture\Tagged::class);
echo json_encode(['events' => $GLOBALS['events'], 'ns' => $samples === [] ? null : $samples[4]], JSON_THROW_ON_ERROR);
SOURCE);
    $outputs = [];
    $measurements = [];
    $modes = ['native', 'baseline', 'noop', 'noopstock'];
    $trials = in_array('--benchmark', $argv, true) ? 3 : 1;
    for ($trial = 0; $trial < $trials; $trial++) {
        foreach ([...array_slice($modes, $trial), ...array_slice($modes, 0, $trial)] as $mode) {
            foreach ($mode === 'noopstock' ? ['stock'] : ['late', 'early', 'stock'] as $phase) {
                $command = [PHP_BINARY];
                foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
                    $command = [...$command, '-d', $option.'='.ini_get($option)];
                }
                $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $root.'/run.php', $mode, in_array('--benchmark', $argv, true) ? '--benchmark' : 'check', $phase], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($process) !== 0 || $error !== '') {
                    throw new RuntimeException($mode.': '.$output.$error);
                }
                $row = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
                $outputs[$phase][$mode] = $row['events'];
                if ($row['ns'] !== null) {
                    $measurements[$mode][] = $row['ns'];
                }
            }
        }
    }
    if ($outputs['late']['native'] !== $outputs['late']['baseline'] || $outputs['late']['native'] !== $outputs['late']['noop'] || $outputs['early']['native'] !== $outputs['early']['baseline'] || $outputs['early']['native'] !== $outputs['early']['noop'] || $outputs['stock']['native'] !== $outputs['stock']['noopstock']) {
        throw new RuntimeException('Class attribute behavior differs: '.json_encode($outputs));
    }
    Filesystem::write($root.'/marker.php', '<?php require '.var_export(dirname(__DIR__).'/src/Runtime/ClassAttributePlan.php', true).'; '.<<<'SOURCE'
interface PendingAttributeContract {}
class PendingAttribute implements PendingAttributeContract {}
class PendingTarget {}
$autoloads = [];
spl_autoload_register(static function ($class) use (&$autoloads) { $autoloads[] = $class; });
\Elide\Runtime\ClassAttributePlan::warm();
if (interface_exists('Illuminate\Contracts\Container\ContextualAttribute', false) || ! \Elide\Runtime\ClassAttributePlan::inert(PendingTarget::class, [PendingAttribute::class]) || $autoloads !== []) { throw new RuntimeException('Cold marker query autoloaded or rejected inert metadata.'); }
class_alias(PendingAttributeContract::class, 'Illuminate\Contracts\Container\ContextualAttribute', false);
if (\Elide\Runtime\ClassAttributePlan::inert(PendingTarget::class, [PendingAttribute::class])) { throw new RuntimeException('A stale negative marker relationship survived alias declaration.'); }
echo 'marker';
SOURCE);
    $process = proc_open([PHP_BINARY, $root.'/marker.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $output !== 'marker' || $error !== '') {
        throw new RuntimeException('Cold marker metadata control failed: '.$output.$error);
    }
    echo "PASS guarded class attribute elision, cold autoload, live callbacks, contextual attributes and late namespace helper binding\n";
    if ($measurements !== []) {
        foreach ($measurements as &$values) {
            sort($values);
            $values = $values[1];
        } unset($values);
        echo json_encode($measurements, JSON_PRETTY_PRINT)."\n";
    }
} finally {
    Filesystem::remove($root);
}
