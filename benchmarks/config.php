<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/support/FacadeProxy.php';

use Anneal\Benchmarks\FacadeProxy;
use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Support\Facades\DB;

$smoke = in_array('--smoke', $argv, true);
$root = sys_get_temp_dir().'/anneal-config-bench-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
try {
    foreach (['guarded' => [], 'stock' => ['framework.stock-helpers']] as $mode => $intrinsics) {
        $manifest = (new Compiler)->run(new Configuration($root, output: '.'.$mode, passes: ['config'], intrinsics: $intrinsics));
        if (! isset($manifest['framework_overlays']['Illuminate\\Config\\Repository'])) {
            throw new RuntimeException('The installed configuration protocol is unsupported by this benchmark.');
        }
    }
    Filesystem::write($root.'/proxy.php', FacadeProxy::generate(['ConfigManagerBench' => ['class' => DB::class, 'methods' => ['raw' => true]]], true));
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
$mode = $argv[1]; $smoke = $argv[2] === 'smoke';
if ($mode !== 'native') { require __DIR__.'/.'.$mode.'/autoload.php'; }
require __DIR__.'/proxy.php';
$config = new \Illuminate\Config\Repository(['database' => ['default' => 'test', 'connections' => ['test' => ['driver' => 'sqlite', 'database' => ':memory:']]]]);
$app = new \Illuminate\Container\Container;
$app->instance('config', $config);
$manager = new \Illuminate\Database\DatabaseManager($app, new \Illuminate\Database\Connectors\ConnectionFactory($app));
$app->instance('db', $manager);
\Illuminate\Support\Facades\Facade::setFacadeApplication($app);
\Illuminate\Support\Facades\DB::raw('test');
$method = 'call_'.substr(hash('sha256', 'raw'), 0, 16);
$cases = [
 'repository_get' => static fn () => $config->get('database.default'),
 'repository_offset' => static fn () => $config['database.default'],
 'container_repository' => static fn () => $app['config']['database.default'],
 'container_instance' => static fn () => $app['config'],
 'manager_default' => static fn () => $manager->getDefaultConnection(),
 'facade_raw' => static fn () => \Illuminate\Support\Facades\DB::raw('test'),
 'manager_proxy_raw' => static fn () => \Anneal\Generated\Facades\ConfigManagerBench::$method('test'),
 'array_control' => static fn () => $config->all()['database']['default'],
];
foreach ($cases as $case) { for ($i = 0; $i < ($smoke ? 3 : 2048); $i++) { $case(); } }
if ($mode !== 'native') {
 if ((new ReflectionClass($config))->getFileName() !== __DIR__.'/.'.$mode.'/framework/ConfigRepository.php' || (\Anneal\Generated\ConfigPlans::$accepted[$config::class] ?? null) !== true) { throw new RuntimeException('Owned configuration path did not activate.'); }
}
$samples = [];
for ($round = 0; $round < ($smoke ? 1 : 9); $round++) {
 foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
  $iterations = $smoke ? 3 : 50000;
  $start = hrtime(true);
  for ($i = 0; $i < $iterations; $i++) { $value = $case(); }
  $samples[$name][] = (hrtime(true) - $start) / $iterations;
  if ($value instanceof \Illuminate\Database\Query\Expression) { $value = $value->getValue($manager->connection()->getQueryGrammar()); }
  if ($value !== 'test' && $value !== $config) { throw new RuntimeException('Configuration benchmark result changed.'); }
 }
}
foreach ($samples as $name => $times) { sort($times); $samples[$name] = $times[intdiv(count($times), 2)]; }
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
echo json_encode(['mode' => $mode, 'php' => PHP_VERSION, 'opcache' => $status['opcache_enabled'] ?? false, 'jit' => $status['jit']['on'] ?? false, 'ns' => $samples], JSON_THROW_ON_ERROR);
SOURCE);
    $command = [PHP_BINARY, '-d', 'opcache.file_update_protection=0'];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $rows = [];
    $modes = ['native', 'guarded', 'stock'];
    for ($trial = 0; $trial < ($smoke ? 1 : 3); $trial++) {
        foreach ([...array_slice($modes, $trial), ...array_slice($modes, 0, $trial)] as $mode) {
            $pipes = [];
            $process = proc_open([...$command, $root.'/run.php', $mode, $smoke ? 'smoke' : 'measure'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') {
                throw new RuntimeException('Configuration benchmark child failed: '.$output.$error);
            }
            $rows[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }
    }
    if ($smoke) {
        echo "PASS: native/compiled live configuration and database-manager results, with active owned getters.\n";
    } else {
        $results = [];
        foreach ($modes as $mode) {
            $samples = array_values(array_filter($rows, static fn ($row) => $row['mode'] === $mode));
            foreach (array_keys($samples[0]['ns']) as $name) {
                $values = array_column(array_column($samples, 'ns'), $name);
                sort($values);
                $results[$mode][$name] = $values[1];
            }
        }
        if (in_array('--json', $argv, true)) {
            echo json_encode(['trials' => 3, 'results' => $results, 'samples' => $rows], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
        } else {
            printf("PHP %s; OPcache %s; JIT %s; three fresh-process trials per mode; callback cost included; ns/call.\n", $rows[0]['php'], $rows[0]['opcache'] ? 'on' : 'off', $rows[0]['jit'] ? 'on' : 'off');
            printf("%-28s %12s %12s %12s\n", 'Component', 'Native', 'Guarded', 'Stock');
            foreach ($results['native'] as $name => $_) {
                printf("%-28s %12.1f %12.1f %12.1f\n", $name, $results['native'][$name], $results['guarded'][$name], $results['stock'][$name]);
            }
        }
    }
} finally {
    Filesystem::remove($root);
}
