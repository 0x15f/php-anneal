<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;

function routeChild(string $script, string $mode, bool $ignore = false): array
{
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', '-d', 'zend.exception_ignore_args='.($ignore ? '1' : '0'), $script, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

$stock = in_array('--stock-helpers', $argv, true);
$root = sys_get_temp_dir().'/elide-routes-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Actions.php', <<<'SOURCE'
<?php
namespace RouteFixture;
class Dependency { public function __construct(public string $value = 'default') { $GLOBALS['log'][] = ['dependency', $value]; } }
class Plain {
    public function plain(Dependency $dependency, string $label = 'default') { $GLOBALS['log'][] = ['plain', $dependency->value, $label]; return [$dependency->value, $label]; }
    public function __invoke(Dependency $dependency) { return ['invoke', $dependency->value]; }
    public static function staticAction(string $value = 'static') { return $value; }
}
class Base extends \Illuminate\Routing\Controller {
    public function action(Dependency $dependency, string $label = 'default') { return ['base', $dependency->value, $label]; }
    public function byref(&$value) { $value++; return $value; }
    public function &referenceReturn() { static $value = ['nested' => [1]]; return $value; }
    public function variadic(string ...$values) { return $values; }
}
class Child extends Base { public function action(Dependency $dependency, string $label = 'default') { return ['child', $dependency->value, $label]; } }
class CustomAction extends Base {
    public string $nextAction = 'action';
    public function callAction($method, $parameters) { $GLOBALS['log'][] = ['custom-action', $method, array_keys($parameters)]; return parent::callAction($method === 'delegated' ? $this->nextAction : $method, $parameters); }
    public function delegated(Dependency $dependency, string $label = 'default') { return 'unused'; }
    public function alternate(Dependency $dependency, string $label = 'default') { return ['alternate', $dependency->value, $label]; }
}
class Magic extends \Illuminate\Routing\Controller { public function __call($method, $parameters) { return ['magic', $method, $parameters]; } }
class PlainMagic { public function __call($method, $parameters) { return ['plain-magic', $method, $parameters]; } }
class Failure extends Base { public function fails() { throw new \RuntimeException('route-failure'); } }
class CustomDispatcher extends \Illuminate\Routing\ControllerDispatcher { protected function resolveParameters($route, $controller, $method) { $GLOBALS['log'][] = ['custom-parameters', $method]; return [new Dependency('custom'), 'custom-label']; } }
class OverriddenDispatcher extends \Illuminate\Routing\ControllerDispatcher { public function dispatch(\Illuminate\Routing\Route $route, $controller, $method) { return 'overridden-dispatch'; } }
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'RouteFixture\\\\\')) { require_once __DIR__.\'/../app/Actions.php\'; } });');
    $config = new Configuration($root, passes: ['routes', 'container', 'methods', 'controllers'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $compiled = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === 'routes' && ! str_ends_with($entry->symbol, 'RouteSignatureParameters::fromAction') && $entry->status === 'compiled');
    if (count($compiled) !== 2 || isset($GLOBALS['log'])) {
        throw new RuntimeException('Route calls were not compiled without application callbacks.');
    }
    foreach (['ControllerDispatcher.php' => 'controller', 'Controller.php' => 'this'] as $file => $receiver) {
        $source = file_get_contents($root.'/.elide/framework/'.$file);
        if (! str_contains($source, "'plain' => \$".$receiver.'->plain(') || ! str_contains($source, 'default => $'.$receiver.'->{$method}(')) {
            throw new RuntimeException('Literal action target or native fallback missing.');
        }
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] !== 'native';
if ($compiled) { require __DIR__.'/.elide/autoload.php'; $container = new \Elide\Generated\Container; $dispatcher = new \Elide\Generated\ControllerDispatcher($container); }
else { $container = new \Illuminate\Container\Container; $dispatcher = new \Illuminate\Routing\ControllerDispatcher($container); }
$container->bind(RouteFixture\Dependency::class, fn () => new RouteFixture\Dependency('first'));
$GLOBALS['log'] = [];
function route($parameters = []) {
    $route = new \Illuminate\Routing\Route('GET', '/action', fn () => null);
    $route->bind(\Illuminate\Http\Request::create('/action'));
    foreach ($parameters as $key => $value) { $route->setParameter($key, $value); }
    return $route;
}
$results = [];
$plain = new RouteFixture\Plain;
$results[] = $dispatcher->dispatch(route(['label' => 'one']), $plain, 'plain');
$container->bind(RouteFixture\Dependency::class, fn () => new RouteFixture\Dependency('second'));
$results[] = $dispatcher->dispatch(route(['label' => 'two']), $plain, 'plain');
$results[] = $dispatcher->dispatch(route(), $plain, '__invoke');
$results[] = $dispatcher->dispatch(route(), $plain, 'staticAction');
$base = new RouteFixture\Base;
$results[] = $dispatcher->dispatch(route(), $base, 'action');
$results[] = $dispatcher->dispatch(route(), new RouteFixture\Child, 'action');
$custom = new RouteFixture\CustomAction;
$results[] = $dispatcher->dispatch(route(['label' => 'delegated']), $custom, 'delegated');
$custom->nextAction = 'alternate';
$results[] = $dispatcher->dispatch(route(['label' => 'changed']), $custom, 'delegated');
foreach ([new RouteFixture\Magic, new RouteFixture\PlainMagic] as $magic) {
    foreach (['plain', 'unobserved', 'PlAiN'] as $method) { $results[] = $dispatcher->dispatch(route(['label' => 'magic']), $magic, $method); }
}
$results[] = (new RouteFixture\CustomDispatcher($container))->dispatch(route(), $plain, 'plain');
$results[] = (new RouteFixture\OverriddenDispatcher($container))->dispatch(route(), $plain, 'plain');
$value = 1; $parameters = [&$value]; $results[] = $base->callAction('byref', $parameters); $results[] = $value;
$returned = $base->callAction('referenceReturn', []); $returned['nested'][0] = 9; $results[] = $base->callAction('referenceReturn', []);
$nested = 1; $parameters = [&$nested, 'last']; $results[] = $base->callAction('variadic', $parameters); $results[] = $nested;
$failed = new RouteFixture\Failure; $weakController = WeakReference::create($failed);
$failedDispatcher = new \Illuminate\Routing\ControllerDispatcher($container); $weakDispatcher = WeakReference::create($failedDispatcher);
try { $failedDispatcher->dispatch(route(), $failed, 'fails'); }
catch (RuntimeException $retained) { if ($retained->getMessage() !== 'route-failure') { throw $retained; } $results[] = array_column($retained->getTrace(), 'function'); }
unset($failed, $failedDispatcher); gc_collect_cycles(); $results[] = [$weakController->get() !== null, $weakDispatcher->get() !== null];
if ($compiled) {
    foreach (['Illuminate\\Routing\\ControllerDispatcher' => 'ControllerDispatcher.php', 'Illuminate\\Routing\\Controller' => 'Controller.php'] as $class => $file) { if ((new ReflectionClass($class))->getFileName() !== __DIR__.'/.elide/framework/'.$file) { throw new RuntimeException('Owned route frame did not activate.'); } }
    \Elide\Runtime\Artifact::verify(__DIR__.'/.elide');
}
if ($argv[1] === 'helper') {
    eval('namespace Illuminate\\Routing; function array_values($value) { return \\array_values($value); }');
    try { $base->callAction('byref', [&$value]); throw new RuntimeException('Late route helper substitution was accepted.'); }
    catch (LogicException $error) { if ($error->getMessage() !== 'Framework overlays require stock helper namespaces.') { throw $error; } }
    echo 'helper'; exit;
}
echo json_encode([$results, $GLOBALS['log']], JSON_THROW_ON_ERROR);
SOURCE);
    foreach ([false, true] as $ignore) {
        [$nativeCode, $native, $nativeError] = routeChild($root.'/run.php', 'native', $ignore);
        [$code, $actual, $error] = routeChild($root.'/run.php', 'compiled', $ignore);
        if ($nativeCode !== 0 || $code !== 0 || $native !== $actual || $nativeError !== '' || $error !== '') {
            throw new RuntimeException('Route action parity failed: '.$nativeError.$error.' native='.$native.' compiled='.$actual);
        }
    }
    if (! $stock) {
        [$code, $actual, $error] = routeChild($root.'/run.php', 'helper');
        if ($code !== 0 || $actual !== 'helper' || $error !== '') {
            throw new RuntimeException('Route helper contract failed: '.$actual.$error);
        }
    }
    Filesystem::write($root.'/substitute.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'compiled') { require __DIR__.'/.elide/autoload.php'; $container = new \Elide\Generated\Container; $dispatcher = new \Elide\Generated\ControllerDispatcher($container); }
else { $container = new \Illuminate\Container\Container; $dispatcher = new \Illuminate\Routing\ControllerDispatcher($container); }
eval('namespace RouteFixture; class Plain extends \\Illuminate\\Routing\\Controller { private function plain() { return "private"; } public function __call($method, $parameters) { return ["alternate-magic", $method, $parameters]; } }');
$route = new \Illuminate\Routing\Route('GET', '/', fn () => null); $route->bind(\Illuminate\Http\Request::create('/')); $route->setParameter('value', 'live');
echo json_encode($dispatcher->dispatch($route, new RouteFixture\Plain, 'plain'), JSON_THROW_ON_ERROR);
SOURCE);
    foreach (['native', 'compiled'] as $mode) {
        [$code, $actual, $error] = routeChild($root.'/substitute.php', $mode);
        if ($code !== 0 || $actual !== '["alternate-magic","plain",["live"]]' || $error !== '') {
            throw new RuntimeException('Alternative action declaration parity failed: '.$actual.$error);
        }
    }
    $sdk = [];
    foreach (['ControllerDispatcher', 'Controller'] as $short) {
        $sdk[$short] = file_get_contents((new ReflectionClass('Illuminate\\Routing\\'.$short))->getFileName());
    }
    foreach (['named', 'unknown-named', 'protocol', 'arguments'] as $variant) {
        foreach ($sdk as $short => $source) {
            $source = match ($variant) {
                'named' => str_replace('array_values($parameters)', 'array_values(array: $parameters)', $source),
                'unknown-named' => str_replace('array_values($parameters)', 'array_values(unknown: $parameters)', $source),
                'protocol' => str_replace('$method', '$action', $source),
                'arguments' => str_replace('array_values($parameters)', 'array_values((static fn ($values) => $values)($parameters))', $source),
            };
            Filesystem::write($root.'/sdk-'.$variant.'-'.$short.'.php', $source);
        }
        Filesystem::write($root.'/sdk-run.php', '<?php $variant = '.var_export($variant, true).'; $stock = '.var_export($stock, true).';'.<<<'SOURCE'
require __DIR__.'/vendor/autoload.php';
spl_autoload_register(static function ($class) use ($variant) {
    $files = ['Illuminate\\Routing\\Controller' => 'Controller', 'Illuminate\\Routing\\ControllerDispatcher' => 'ControllerDispatcher'];
    if (isset($files[$class])) { require __DIR__.'/sdk-'.$variant.'-'.$files[$class].'.php'; }
}, true, true);
$supported = in_array($variant, ['named', 'unknown-named'], true);
if ($argv[1] === 'compile') {
    $config = new \Elide\Configuration(__DIR__, output: '.sdk-'.$variant, passes: ['routes'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
    \Elide\Project::load($config, false); $manifest = (new \Elide\Compiler\Compiler)->run($config);
    $status = $supported ? 'compiled' : 'fallback';
    $diagnostics = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === 'routes' && ! str_ends_with($entry->symbol, 'RouteSignatureParameters::fromAction') && $entry->status === $status);
    if (count($diagnostics) !== 2 || is_file(__DIR__.'/.sdk-'.$variant.'/framework/Controller.php') !== $supported || is_file(__DIR__.'/.sdk-'.$variant.'/framework/ControllerDispatcher.php') !== $supported) { throw new RuntimeException('SDK call layout did not compile or fall back explicitly.'); }
    echo 'compile'; exit;
}
if ($argv[1] === 'compiled') { require __DIR__.'/.sdk-'.$variant.'/autoload.php'; }
$container = new \Illuminate\Container\Container; $dispatcher = new \Illuminate\Routing\ControllerDispatcher($container);
$route = new \Illuminate\Routing\Route('GET', '/', fn () => null); $route->bind(\Illuminate\Http\Request::create('/'));
$results = [];
foreach ([[new RouteFixture\Plain, 'plain'], [new RouteFixture\Base, 'action']] as [$controller, $method]) {
    try { $results[] = $dispatcher->dispatch($route, $controller, $method); }
    catch (\Error $error) { if ($variant !== 'unknown-named') { throw $error; } $results[] = $error->getMessage(); }
}
if ($argv[1] === 'compiled') {
    foreach (['ControllerDispatcher', 'Controller'] as $short) { if ((new ReflectionClass('Illuminate\\Routing\\'.$short))->getFileName() !== __DIR__.'/.sdk-'.$variant.'/framework/'.$short.'.php') { throw new RuntimeException('SDK call fixture did not activate.'); } }
}
echo json_encode($results, JSON_THROW_ON_ERROR);
SOURCE);
        [$code, $actual, $error] = routeChild($root.'/sdk-run.php', 'compile');
        if ($code !== 0 || $actual !== 'compile' || $error !== '') {
            throw new RuntimeException('SDK action call compilation failed: '.$actual.$error);
        }
        if (in_array($variant, ['named', 'unknown-named'], true)) {
            [$nativeCode, $native, $nativeError] = routeChild($root.'/sdk-run.php', 'native');
            [$code, $actual, $error] = routeChild($root.'/sdk-run.php', 'compiled');
            if ($nativeCode !== 0 || $code !== 0 || $native !== $actual || $nativeError !== '' || $error !== '') {
                throw new RuntimeException('SDK action argument parity failed: '.$nativeError.$error.' native='.$native.' compiled='.$actual);
            }
        }
    }
    echo "PASS: plain/inherited/static/invokable/magic action calls, live dependency/parameter policies and callAction overrides, references, variadics, native frames and retained exceptions.\n";
} finally {
    Filesystem::remove($root);
}
