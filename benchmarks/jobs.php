<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Generated\BusPlans;
use Elide\Generated\Container;
use Elide\Project;
use Elide\Support\Filesystem;
use Illuminate\Bus\Dispatcher;
use JobBenchmark\Dependency;
use JobBenchmark\Nested;
use JobBenchmark\Plain;

$measuring = ($argv[1] ?? '') === 'measure';
$stock = $measuring ? ($argv[4] ?? '') === 'stock' : in_array('--stock-helpers', $argv, true);
$di = $measuring ? ($argv[5] ?? '') === 'di' : in_array('--container', $argv, true);
$root = $measuring ? $argv[2] : sys_get_temp_dir().'/elide-job-benchmark-'.bin2hex(random_bytes(6));
if (! $measuring) {
    mkdir($root, 0700);
}
$root = realpath($root);
try {
    if (! $measuring) {
        Filesystem::write($root.'/app/Jobs.php', '<?php namespace JobBenchmark; trait Inner {} trait Outer { use Inner; } class Base { use Outer; } class Dependency {} class Nested extends Base { public function handle(Dependency $dependency) { return 2; } } class Plain { public function handle(Dependency $dependency) { return 2; } }');
        Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'JobBenchmark\\\\\')) { require_once __DIR__.\'/../app/Jobs.php\'; } });');
        $config = new Configuration($root, passes: $di ? ['container', 'methods', 'jobs'] : ['jobs'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
        Project::load($config, false);
        (new Compiler)->run($config);
        $command = [PHP_BINARY];
        foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
            $command = [...$command, '-d', $option.'='.ini_get($option)];
        }
        foreach (['native', 'compiled'] as $mode) {
            $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', __FILE__, 'measure', $root, $mode, $stock ? 'stock' : 'guarded', $di ? 'di' : 'native-di'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Job benchmark child failed: '.$error);
            }
            echo $output;
        }
    } else {
        require $root.'/vendor/autoload.php';
        $mode = $argv[3];
        if ($mode === 'compiled') {
            require $root.'/.elide/autoload.php';
        }
        $container = $di && $mode === 'compiled' ? new Container : new Illuminate\Container\Container;
        $container->instance(Dependency::class, new Dependency);
        $dispatcher = new Dispatcher($container);
        $jobs = ['nested' => new Nested, 'plain' => new Plain];
        foreach ($jobs as $job) {
            for ($i = 0; $i < 512; $i++) {
                $dispatcher->dispatchNow($job);
            }
        }
        if ($mode === 'compiled' && ((new ReflectionClass($dispatcher))->getFileName() !== $root.'/.elide/framework/BusDispatcher.php'
            || BusPlans::$helpers !== true
            || (BusPlans::$accepted[Nested::class] ?? null) !== true
            || (BusPlans::$accepted[Plain::class] ?? null) !== true)) {
            throw new RuntimeException('Job trait metadata fast path did not activate.');
        }
        if ($di && $stock && $mode === 'compiled') {
            $policy = (new ReflectionClass($container))->getStaticPropertyValue('__elideCallCallbacks');
            if (($policy[$container::class] ?? null) !== true) {
                throw new RuntimeException('Method injection policy did not activate.');
            }
        }
        if ($di && ! $stock && $mode === 'compiled' && (new ReflectionMethod($container, 'call'))->getDeclaringClass()->getName() !== Illuminate\Container\Container::class) {
            throw new RuntimeException('Ordinary DI must retain native SDK helper call sites.');
        }
        $samples = [];
        for ($round = 0; $round < 9; $round++) {
            foreach ($round % 2 ? ['plain', 'nested'] : ['nested', 'plain'] as $event) {
                $start = hrtime(true);
                for ($i = 0; $i < 30000; $i++) {
                    $result = $dispatcher->dispatchNow($jobs[$event]);
                }
                $samples[$event][] = (hrtime(true) - $start) / 30000;
                if ($result !== 2) {
                    throw new RuntimeException('Timed job result changed.');
                }
            }
        }
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        echo 'PHP '.PHP_VERSION.'; OPcache '.(($status['opcache_enabled'] ?? false) ? 'on' : 'off').'; JIT '.(($status['jit']['on'] ?? false) ? 'on' : 'off')."\n";
        echo $mode.($di && $stock && $mode === 'compiled' ? '; compiled DI' : '; native DI').($stock ? '; explicit stock helper contract' : '; guarded helpers')."; 9 rounds x 30,000 dispatches; startup and I/O excluded.\n";
        foreach ($samples as $event => $values) {
            sort($values);
            printf("%-24s %8.1f ns/dispatch\n", $event, $values[4]);
        }
    }
} finally {
    if (! $measuring) {
        Filesystem::remove($root);
    }
}
