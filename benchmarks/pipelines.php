<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Generated\PipelinePlans;
use Elide\Project;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Pipeline\Pipeline;
use PipelineBenchmark\Dependency;
use PipelineBenchmark\Stage;

$measuring = ($argv[1] ?? '') === 'measure';
$stock = $measuring ? ($argv[4] ?? '') === 'stock' : in_array('--stock-helpers', $argv, true);
$di = $measuring ? ($argv[5] ?? '') === 'di' : in_array('--container', $argv, true);
$root = $measuring ? $argv[2] : sys_get_temp_dir().'/elide-pipeline-benchmark-'.bin2hex(random_bytes(6));
if (! $measuring) {
    mkdir($root, 0700);
}
$root = realpath($root);
try {
    if (! $measuring) {
        Filesystem::write($root.'/app/Stage.php', '<?php namespace PipelineBenchmark; class Dependency {} class Stage { public function __construct(public Dependency $dependency) {} public function handle($value, $next, $amount = 1) { return $next($value + $amount); } }');
        Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'PipelineBenchmark\\\\\')) { require_once __DIR__.\'/../app/Stage.php\'; } });');
        $config = new Configuration($root, passes: $di ? ['container', 'pipelines'] : ['pipelines'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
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
                throw new RuntimeException('Pipeline benchmark child failed: '.$error);
            }
            echo $output;
        }
    } else {
        require $root.'/vendor/autoload.php';
        $mode = $argv[3];
        if ($mode === 'compiled') {
            require $root.'/.elide/autoload.php';
        }
        $container = $di && $mode === 'compiled' ? new Elide\Generated\Container : new Container;
        $dependency = new Dependency;
        $container->instance(Dependency::class, $dependency);
        $objects = array_fill(0, 3, new Stage($dependency));
        $classes = array_fill(0, 3, Stage::class.':2');
        $cases = ['objects' => [Pipeline::class, $objects, 4],
            'bare class strings' => [Pipeline::class, array_fill(0, 3, Stage::class), 4],
            'parameterized strings' => [Pipeline::class, $classes, 7],
            'routing objects' => [Illuminate\Routing\Pipeline::class, $objects, 4]];
        $samples = [];
        foreach ($cases as $name => [$pipeline, $pipes, $expected]) {
            for ($i = 0; $i < 512; $i++) {
                (new $pipeline($container))->send(1)->through($pipes)->thenReturn();
            }
        }
        if ($mode === 'compiled' && ((new ReflectionClass(Pipeline::class))->getFileName() !== $root.'/.elide/framework/Pipeline.php'
            || (PipelinePlans::$accepted[Stage::class] ?? null) !== true)) {
            throw new RuntimeException('Pipeline fast path was not activated.');
        }
        if ($di && $stock && $mode === 'compiled') {
            $reflection = new ReflectionClass($container);
            $policy = $reflection->getStaticPropertyValue('__elideBuildCallbacks');
            if (($policy[$container::class] ?? null) !== true || $reflection->getMethod('build')->getFileName() !== $root.'/.elide/BuildsServices.php') {
                throw new RuntimeException('Compiled constructor policy was not activated.');
            }
        }
        if ($di && ! $stock && $mode === 'compiled' && (new ReflectionMethod($container, 'build'))->getDeclaringClass()->getName() !== Container::class) {
            throw new RuntimeException('Ordinary DI must retain native SDK helper call sites.');
        }
        for ($round = 0; $round < 9; $round++) {
            foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => [$pipeline, $pipes, $expected]) {
                $start = hrtime(true);
                for ($i = 0; $i < 20000; $i++) {
                    $result = (new $pipeline($container))->send(1)->through($pipes)->thenReturn();
                }
                $samples[$name][] = (hrtime(true) - $start) / 20000;
                if ($result !== $expected) {
                    throw new RuntimeException('Timed pipeline result changed.');
                }
            }
        }
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        echo 'PHP '.PHP_VERSION.'; OPcache '.(($status['opcache_enabled'] ?? false) ? 'on' : 'off').'; JIT '.(($status['jit']['on'] ?? false) ? 'on' : 'off')."\n";
        echo $mode.($di && $stock && $mode === 'compiled' ? '; compiled DI' : '; native DI').($stock ? '; explicit stock helper contract' : '; guarded helpers')."; three middleware stages; 9 rounds x 20,000 pipelines; startup and I/O excluded.\n";
        foreach ($samples as $name => $values) {
            sort($values);
            printf("%-28s %8.1f ns/pipeline\n", $name, $values[4]);
        }
    }
} finally {
    if (! $measuring) {
        Filesystem::remove($root);
    }
}
