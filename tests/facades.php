<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-facades-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Fixture.php', <<<'SOURCE'
<?php
namespace FacadeFixture;
class Sample extends \Illuminate\Support\Facades\Facade {
    protected static function getFacadeAccessor() { return 'sample'; }
    public static function getFacadeRoot() { $GLOBALS['events'][] = 'root'; return parent::getFacadeRoot(); }
}
class Target {
    public function combine(int $number, string $suffix = '!') { return $number.$suffix; }
    public function __call($method, $args) { return [$method, $args]; }
}
class ScopedTarget extends \Illuminate\Support\Facades\Facade {
    protected function hidden($value) { return $value; }
    private function privateValue() { return 'private'; }
}
function argument() { $GLOBALS['events'][] = 'argument'; return '7'; }
function invoke() { return Sample::combine(suffix: '?', number: argument()); }
function hidden() { return Sample::hidden('visible-in-facade-scope'); }
function privateValue() { return Sample::privateValue(); }
function unknown() { return Sample::unknown(value: 3); }
function raw() { return \Illuminate\Support\Facades\DB::raw('1'); }
function macro() { return \Illuminate\Support\Facades\DB::sampleMacro('value'); }
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, "FacadeFixture\\\\")) { $GLOBALS["events"][] = "autoload"; require_once __DIR__."/../app/Fixture.php"; } });');
    $config = new Configuration($root, passes: ['facades', 'managers']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    if (! is_file($root.'/.anneal/framework/Facade.php')) {
        throw new RuntimeException('Facade overlay was not emitted: '.json_encode($manifest['diagnostics']));
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$mode = $argv[1];
if ($mode === 'preloaded') { class_exists(\Illuminate\Support\Facades\Facade::class); }
if ($mode !== 'native') { require __DIR__.'/.anneal/autoload.php'; }
$owned = str_contains((new ReflectionMethod(\Illuminate\Support\Facades\Facade::class, '__callStatic'))->getFileName(), '/.anneal/');
if ($owned !== ($mode === 'compiled')) { throw new RuntimeException('Incorrect facade implementation selected.'); }
class_exists(\FacadeFixture\Target::class);
$GLOBALS['events'] = [];
$app = new \Illuminate\Container\Container;
\Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app->instance('sample', new \FacadeFixture\Target);
$result = [\FacadeFixture\invoke(), \FacadeFixture\unknown()];
\FacadeFixture\Sample::swap(new \FacadeFixture\ScopedTarget);
$result[] = \FacadeFixture\hidden();
try { \FacadeFixture\privateValue(); } catch (Throwable $e) { $result[] = [$e::class, $e->getMessage()]; }
foreach ([false, 'truthy', null] as $root) {
    \FacadeFixture\Sample::swap($root);
    try { $result[] = \FacadeFixture\invoke(); } catch (Throwable $e) { $result[] = [$e::class, $e->getMessage()]; }
}
$app->instance('config', new \Illuminate\Config\Repository(['database' => ['default' => 'one', 'connections' => ['one' => ['driver' => 'fake'], 'two' => ['driver' => 'fake']]]]));
$db = new \Illuminate\Database\DatabaseManager($app, new \Illuminate\Database\Connectors\ConnectionFactory($app));
$db->extend('fake', fn () => new \Illuminate\Database\Connection(null));
$app->instance('db', $db);
$result[] = \FacadeFixture\raw()->getValue(new \Illuminate\Database\Query\Grammars\Grammar(new \Illuminate\Database\Connection(null)));
\Illuminate\Database\DatabaseManager::macro('sampleMacro', fn ($value) => 'macro-'.$value);
$result[] = \FacadeFixture\macro();
$registry = new class implements ArrayAccess {
    public function offsetExists($key): bool { $GLOBALS['events'][] = ['macro-check', $key]; return $key === 'sampleMacro'; }
    public function offsetGet($key): mixed { $GLOBALS['events'][] = ['macro-read', $key]; return fn ($value) => 'observed-'.$value; }
    public function offsetSet($key, $value): void { throw new RuntimeException('Unexpected registry write'); }
    public function offsetUnset($key): void { throw new RuntimeException('Unexpected registry unset'); }
};
$macros = new ReflectionProperty(\Illuminate\Database\DatabaseManager::class, 'macros');
$macros->setValue(null, $registry);
$result[] = \FacadeFixture\macro();
\Illuminate\Database\DatabaseManager::flushMacros();
try { $result[] = \FacadeFixture\macro(); } catch (Throwable $e) { $result[] = [$e::class, $e->getMessage()]; }
if ($mode === 'compiled' && \Anneal\Generated\FacadePlans::$database !== true) { throw new RuntimeException('Compiled manager forwarding was not active.'); }
$events = $GLOBALS['events'];
$timings = [];
if (($argv[2] ?? '') === '--benchmark') {
    foreach (['raw' => fn () => \FacadeFixture\raw(), 'macro' => fn () => \FacadeFixture\macro()] as $name => $call) {
        if ($name === 'macro') { \Illuminate\Database\DatabaseManager::macro('sampleMacro', fn ($value) => $value); }
        for ($i = 0; $i < 4096; $i++) { $call(); }
        $samples = [];
        for ($round = 0; $round < 9; $round++) {
            $start = hrtime(true);
            for ($i = 0; $i < 100000; $i++) { $call(); }
            $samples[] = (hrtime(true) - $start) / 100000;
        }
        sort($samples);
        $timings[$name] = $samples[4];
    }
}
echo json_encode(['behavior' => [$result, $events], 'ns' => $timings], JSON_THROW_ON_ERROR);
SOURCE);
    $results = [];
    $modes = ['native', 'compiled', 'preloaded'];
    $measurements = [];
    $trials = in_array('--benchmark', $argv, true) ? 3 : 1;
    for ($trial = 0; $trial < $trials; $trial++) {
        $order = [...array_slice($modes, $trial), ...array_slice($modes, 0, $trial)];
        foreach ($order as $mode) {
            $process = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli='.ini_get('opcache.enable_cli'), '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit='.ini_get('opcache.jit'), '-d', 'opcache.jit_buffer_size='.ini_get('opcache.jit_buffer_size'), $root.'/run.php', $mode, $argv[1] ?? ''], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException($mode.': '.$error);
            }
            $results[$mode] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            foreach ($results[$mode]['ns'] as $name => $value) {
                $measurements[$mode][$name][] = $value;
            }
        }
    }
    if ($results['native']['behavior'] !== $results['compiled']['behavior'] || $results['native']['behavior'] !== $results['preloaded']['behavior']) {
        throw new RuntimeException('Facade behavior differs: '.json_encode($results));
    }
    echo "PASS native, compiled and preloaded facade behavior\n";
    if (in_array('--benchmark', $argv, true)) {
        foreach ($measurements as &$components) {
            foreach ($components as &$samples) {
                sort($samples);
                $samples = $samples[1];
            }
            unset($samples);
        }
        unset($components);
        echo json_encode($measurements, JSON_PRETTY_PRINT)."\n";
    }
} finally {
    Filesystem::remove($root);
}
