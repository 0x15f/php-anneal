<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Generated\HelperGuards;
use Anneal\Project;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;

$root = sys_get_temp_dir().'/anneal-helper-benchmark-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    $calls = <<<'SOURCE'
use function app;
use function resolve;
function instance() { return app(); }
function service() { return app('leaf'); }
function parameters() { return resolve('factory', ['value' => 11]); }
SOURCE;
    Filesystem::write($root.'/Native.php', '<?php namespace HelperBenchmarkNative; '.$calls);
    Filesystem::write($root.'/app/Calls.php', '<?php namespace HelperBenchmarkCompiled; '.$calls);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    $config = new Configuration($root, passes: ['helpers']);
    Project::load($config, false);
    (new Compiler)->run($config);
    require $root.'/.anneal/autoload.php';
    require $root.'/Native.php';
    require $root.'/.anneal/source/app/Calls.php';
    $container = new Container;
    $leaf = new stdClass;
    $container->instance('leaf', $leaf);
    $container->bind('factory', static fn ($app, $parameters) => $parameters['value']);
    Container::setInstance($container);
    $cases = [];
    foreach (['instance' => $container, 'service' => $leaf, 'parameters' => 11] as $name => $expected) {
        foreach (['native' => 'HelperBenchmarkNative', 'compiled' => 'HelperBenchmarkCompiled'] as $mode => $namespace) {
            $call = $namespace.'\\'.$name;
            for ($i = 0; $i < 512; $i++) {
                if ($call() !== $expected) {
                    throw new RuntimeException('Helper benchmark result differs.');
                }
            }
            $cases[$name.' '.$mode] = ['call' => $call, 'expected' => $expected];
        }
    }
    if (HelperGuards::$app !== true || HelperGuards::$resolve !== true) {
        throw new RuntimeException('Benchmark did not activate compiled helper paths.');
    }
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
            $call = $case['call'];
            $start = hrtime(true);
            for ($i = 0; $i < 20000; $i++) {
                $result = $call();
            }
            $samples[$name][] = (hrtime(true) - $start) / 20000;
            if ($result !== $case['expected']) {
                throw new RuntimeException('Timed helper result changed.');
            }
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    echo 'PHP '.PHP_VERSION.'; OPcache '.(($status['opcache_enabled'] ?? false) ? 'on' : 'off').'; JIT '.(($status['jit']['on'] ?? false) ? 'on' : 'off')."\n";
    echo "Helper dispatch, live container and native resolution; 9 alternating rounds x 20,000 calls. Startup excluded; no I/O.\n";
    foreach ($samples as $name => $values) {
        sort($values);
        printf("%-22s %8.1f ns/op\n", $name, $values[4]);
    }
} finally {
    Filesystem::remove($root);
}
