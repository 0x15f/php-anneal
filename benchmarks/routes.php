<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Compiler\FrameworkClass;
use Anneal\Configuration;
use Anneal\Generated\ControllerDefinitions;
use Anneal\Project;
use Anneal\Runtime\DefinitionPlan;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;
use RouteBenchmark\Classic;
use RouteBenchmark\Dependency;
use RouteBenchmark\Magic;
use RouteBenchmark\Plain;

$measuring = ($argv[1] ?? '') === 'measure';
$stock = $measuring ? ($argv[4] ?? '') === 'stock' : in_array('--stock-helpers', $argv, true);
$di = $measuring ? ($argv[5] ?? '') === 'di' : in_array('--controllers', $argv, true);
$root = $measuring ? $argv[2] : sys_get_temp_dir().'/anneal-route-benchmark-'.bin2hex(random_bytes(6));
if (! $measuring) {
    mkdir($root, 0700);
}
$root = realpath($root);
try {
    if (! $measuring) {
        Filesystem::write($root.'/app/Actions.php', '<?php namespace RouteBenchmark; class Dependency {} class Plain { public function action(Dependency $dependency, int $limit = 2) { return $limit; } } class Classic extends \\Illuminate\\Routing\\Controller { public function action(Dependency $dependency, int $limit = 2) { return $limit; } } class Magic extends \\Illuminate\\Routing\\Controller { public function __call($method, $parameters) { return 2; } }');
        Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'RouteBenchmark\\\\\')) { require_once __DIR__.\'/../app/Actions.php\'; } });');
        $config = new Configuration($root, passes: $di ? ['routes', 'controllers'] : ['routes'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
        Project::load($config, false);
        (new Compiler)->run($config);
        $control = ['files' => [], 'map' => []];
        foreach ([Controller::class => 'Controller.php', ControllerDispatcher::class => 'ControllerDispatcher.php'] as $class => $file) {
            $sdk = (new FrameworkClass($class, $root, 'framework/'.$file, $stock))->generate();
            $control['files'] += $sdk['files'];
            $control['map'] += $sdk['map'];
        }
        foreach ($control['files'] as $file => $contents) {
            Filesystem::write($root.'/.control/'.$file, $contents);
        }
        Filesystem::write($root.'/.control/autoload.php', '<?php define(\'Anneal\\\\Generated\\\\PROJECT_ROOT\', '.var_export($root, true).'); \\Anneal\\Runtime\\FrameworkOverlay::install('.var_export($control['map'], true).', __DIR__);');
        $command = [PHP_BINARY];
        foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
            $command = [...$command, '-d', $option.'='.ini_get($option)];
        }
        foreach (['native', 'overlay', 'compiled'] as $mode) {
            $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', __FILE__, 'measure', $root, $mode, $stock ? 'stock' : 'guarded', $di ? 'di' : 'native-di'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Route benchmark child failed: '.$error);
            }
            echo $output;
        }
    } else {
        require $root.'/vendor/autoload.php';
        $mode = $argv[3];
        if ($mode === 'compiled') {
            require $root.'/.anneal/autoload.php';
        }
        if ($mode === 'overlay') {
            require $root.'/.control/autoload.php';
        }
        $container = new Container;
        $dependency = new Dependency;
        $container->instance(Dependency::class, $dependency);
        $dispatcher = $mode === 'compiled' && $di ? new Anneal\Generated\ControllerDispatcher($container) : new ControllerDispatcher($container);
        $plain = new Plain;
        $classic = new Classic;
        $magic = new Magic;
        $route = new Route('GET', '/action', static fn () => null);
        $route->bind(Request::create('/action'));
        $parameters = [$dependency, 2];
        $cases = [
            'plain route' => static fn () => $dispatcher->dispatch($route, $plain, 'action'),
            'controller route' => static fn () => $dispatcher->dispatch($route, $classic, 'action'),
            'direct callAction' => static fn () => $classic->callAction('action', $parameters),
            'magic control' => static fn () => $dispatcher->dispatch($route, $magic, 'unobserved'),
        ];
        foreach ($cases as $case) {
            for ($i = 0; $i < 512; $i++) {
                if ($case() !== 2) {
                    throw new RuntimeException('Route warmup failed.');
                }
            }
        }
        if ($mode !== 'native') {
            $directory = $mode === 'compiled' ? '.anneal' : '.control';
            foreach ([Controller::class => 'Controller.php', ControllerDispatcher::class => 'ControllerDispatcher.php'] as $class => $file) {
                if ((new ReflectionClass($class))->getFileName() !== $root.'/'.$directory.'/framework/'.$file) {
                    throw new RuntimeException('Owned route frame did not activate.');
                }
            }
        }
        if ($mode === 'compiled' && $di) {
            $policy = (new ReflectionClass($dispatcher))->getStaticPropertyValue('__annealRoutePolicies');
            if (($policy[$dispatcher::class] ?? null) !== true) {
                throw new RuntimeException('Compiled route dependency policy did not activate.');
            }
            foreach ([Plain::class, Classic::class] as $class) {
                if (! isset(ControllerDefinitions::TYPES[$class]) || ! DefinitionPlan::accepts($class, ControllerDefinitions::TYPES[$class])) {
                    throw new RuntimeException('Observed action parameter plan did not activate: '.$class);
                }
            }
        }
        $samples = [];
        for ($round = 0; $round < 9; $round++) {
            foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
                $start = hrtime(true);
                for ($i = 0; $i < 30000; $i++) {
                    $result = $case();
                }
                $samples[$name][] = (hrtime(true) - $start) / 30000;
                if ($result !== 2) {
                    throw new RuntimeException('Timed route result changed.');
                }
            }
        }
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        echo 'PHP '.PHP_VERSION.'; OPcache '.(($status['opcache_enabled'] ?? false) ? 'on' : 'off').'; JIT '.(($status['jit']['on'] ?? false) ? 'on' : 'off')."\n";
        echo $mode.($di && $mode === 'compiled' ? '; compiled controller parameters' : '; native controller parameters').($stock ? '; explicit stock helper contract' : '; guarded helpers')."; 9 rounds x 30,000 calls; startup and I/O excluded.\n";
        foreach ($samples as $event => $values) {
            sort($values);
            printf("%-24s %8.1f ns/call\n", $event, $values[4]);
        }
    }
} finally {
    if (! $measuring) {
        Filesystem::remove($root);
    }
}
