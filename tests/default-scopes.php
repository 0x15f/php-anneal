<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;

$root = sys_get_temp_dir().'/elide-default-scopes-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Scoped.php', <<<'SOURCE'
<?php
namespace DefaultScopeFixture;
class Left { public function __construct(public int $value = 1) {} public function action(int $value = 2) { return $value; } } class Right { public function __construct(public int $value = 8) {} public function action(int $value = 9) { return $value; } }
trait Original { public function original(int $value = 3) { return $value; } } class Distractor { public function alias(int $value = 9) { return $value; } } class UsesAlias { use Original { original as alias; } }
trait Nested { use Original { original as nestedAlias; } } class UsesNested { use Nested; }
trait First { public function action(int $value = 4) { return $value; } } trait Second { public function action(int $value = 7) { return $value; } } class Choice { use First, Second { Second::action insteadof First; } }
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'DefaultScopeFixture\\\\\')) { require_once __DIR__.\'/../app/Scoped.php\'; } });');
    $config = new Configuration($root, passes: ['container', 'methods', 'controllers'], intrinsics: ['framework.stock-helpers']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'compiled') { require __DIR__.'/.elide/autoload.php'; $container = new \Elide\Generated\Container; $dispatcher = new \Elide\Generated\ControllerDispatcher($container); }
else { $container = new \Illuminate\Container\Container; $dispatcher = new \Illuminate\Routing\ControllerDispatcher($container); }
$route = new \Illuminate\Routing\Route('GET', '/', fn () => null); $route->bind(\Illuminate\Http\Request::create('/'));
$results = [];
foreach ([DefaultScopeFixture\Left::class, DefaultScopeFixture\Right::class] as $class) {
    $target = $container->make($class); $results[] = $target->value; $results[] = $container->call([$target, 'action']); $results[] = $dispatcher->dispatch($route, $target, 'action');
}
foreach ([[new DefaultScopeFixture\UsesAlias, 'alias'], [new DefaultScopeFixture\UsesNested, 'nestedAlias']] as [$target, $method]) { $results[] = $container->call([$target, $method]); $results[] = $dispatcher->dispatch($route, $target, $method); }
$choice = new DefaultScopeFixture\Choice; $results[] = $container->call([$choice, 'action']); $results[] = $dispatcher->dispatch($route, $choice, 'action');
echo json_encode($results, JSON_THROW_ON_ERROR);
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $command = [PHP_BINARY];
        foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
            $command = [...$command, '-d', $option.'='.ini_get($option)];
        }
        $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '') {
            throw new RuntimeException('Default scope child failed: '.$outputs[$mode].$error);
        }
    }
    if ($outputs['native'] !== '[1,2,2,8,9,9,3,3,3,3,7,7]' || $outputs['compiled'] !== $outputs['native']) {
        throw new RuntimeException('Default lexical scope parity failed: native='.$outputs['native'].' compiled='.$outputs['compiled']);
    }
    foreach (['container' => ['Left', 'Right'], 'methods' => ['Left::action', 'Right::action', 'UsesAlias::alias', 'UsesNested::nestedAlias'], 'controllers' => ['Left::action', 'Right::action', 'UsesAlias::alias', 'UsesNested::nestedAlias']] as $pass => $symbols) {
        foreach ($symbols as $symbol) {
            if (count(array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === $pass && $entry->status === 'compiled' && $entry->symbol === 'DefaultScopeFixture\\'.$symbol)) !== 1) {
                throw new RuntimeException('Lexically scoped default plan missing: '.$pass.' '.$symbol);
            }
        }
    }
    foreach (['methods', 'controllers'] as $pass) {
        if (count(array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === $pass && $entry->status === 'fallback' && $entry->symbol === 'DefaultScopeFixture\\Choice::action')) !== 1) {
            throw new RuntimeException('Ambiguous same-line trait origins did not retain native default lookup.');
        }
    }
    echo "PASS: same-line sibling constructor/action defaults and trait/nested trait aliases retain their lexical source and compile across DI, methods and controllers.\n";
} finally {
    Filesystem::remove($root);
}
