<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Generated\Container;
use Elide\Project;
use Elide\Support\Filesystem;
use EventBenchmark\Dependency;
use EventBenchmark\Listener;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\Dispatcher;

$measuring = ($argv[1] ?? '') === 'measure';
$stock = $measuring ? ($argv[4] ?? '') === 'stock' : in_array('--stock-helpers', $argv, true);
$di = $measuring ? ($argv[5] ?? '') === 'di' : in_array('--container', $argv, true);
$root = $measuring ? $argv[2] : sys_get_temp_dir().'/elide-event-benchmark-'.bin2hex(random_bytes(6));
if (! $measuring) {
    mkdir($root, 0700);
}
$root = realpath($root);
try {
    if (! $measuring) {
        Filesystem::write($root.'/app/Listeners.php', '<?php namespace EventBenchmark; class Dependency {} class Listener { public function __construct(public Dependency $dependency) {} public function handle($value) { return $value + 1; } }');
        Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'EventBenchmark\\\\\')) { require_once __DIR__.\'/../app/Listeners.php\'; } });');
        $config = new Configuration($root, passes: $di ? ['container', 'events'] : ['events'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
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
                throw new RuntimeException('Event benchmark child failed: '.$error);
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
        $dispatcher->listen('listener', Listener::class);
        $dispatcher->listen('closure', static fn ($value) => $value + 1);
        foreach (['listener', 'closure'] as $event) {
            for ($i = 0; $i < 512; $i++) {
                $dispatcher->dispatch($event, [1]);
            }
        }
        if ($mode === 'compiled' && ((new ReflectionClass($dispatcher))->getFileName() !== $root.'/.elide/framework/Dispatcher.php'
            || ! class_exists(Listener::class, false) || ! interface_exists(ShouldQueue::class, false))) {
            throw new RuntimeException('Event metadata fast path did not activate.');
        }
        if ($di && $stock && $mode === 'compiled') {
            $policy = (new ReflectionClass($container))->getStaticPropertyValue('__elideBuildCallbacks');
            if (($policy[$container::class] ?? null) !== true) {
                throw new RuntimeException('Constructor policy did not activate.');
            }
        }
        if ($di && ! $stock && $mode === 'compiled' && (new ReflectionMethod($container, 'build'))->getDeclaringClass()->getName() !== Illuminate\Container\Container::class) {
            throw new RuntimeException('Ordinary DI must retain native SDK helper call sites.');
        }
        $samples = [];
        for ($round = 0; $round < 9; $round++) {
            foreach ($round % 2 ? ['closure', 'listener'] : ['listener', 'closure'] as $event) {
                $start = hrtime(true);
                for ($i = 0; $i < 30000; $i++) {
                    $result = $dispatcher->dispatch($event, [1]);
                }
                $samples[$event][] = (hrtime(true) - $start) / 30000;
                if ($result !== [2]) {
                    throw new RuntimeException('Timed event result changed.');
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
