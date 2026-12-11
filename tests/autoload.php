<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-autoload-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    Filesystem::write($root.'/app/Types.php', <<<'PHP'
<?php
namespace ColdFixture;
use Illuminate\Container\Container;
Container::getInstance()->instance('autoload-observed', Container::getInstance()->bound(Port::class));
Container::getInstance()->bind(Port::class, Leaf::class);
Container::getInstance()->instance('autoload-context', Container::getInstance()->bound('autoload-probe') ? Container::getInstance()->make('autoload-probe') : 'compile');
interface Port {}
final class Leaf implements Port {}
class Service { public function __construct(public Port $leaf) {} public static function handle(Port $leaf): string { return $leaf::class; } }
final class Child extends Service {}
final class Invokable extends Service { public function __invoke(Port $leaf): string { return $leaf::class; } }
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('ColdFixture\\', true).')) { require_once __DIR__.\'/../app/Types.php\'; } });');
    $config = new Configuration($root, passes: ['container', 'methods']);
    Project::load($config, false);
    (new Compiler)->run($config);
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
if (($argv[1] ?? '') === 'compiled') {
    require __DIR__.'/.anneal/autoload.php';
    $container = new \Anneal\Generated\Container;
} else { $container = new \Illuminate\Container\Container; }
\Illuminate\Container\Container::setInstance($container);
$container->bind('autoload-probe', fn () => 'global');
$container->when(\ColdFixture\Service::class)->needs('autoload-probe')->give(fn () => 'consumer');
if ($argv[2] === 'invokable-hot') { class_exists(\ColdFixture\Invokable::class); }
$resolved = match ($argv[2]) {
    'array' => $container->call([\ColdFixture\Service::class, 'handle']),
    'string' => $container->call(\ColdFixture\Service::class.'::handle'),
    'inherited-array' => $container->call([\ColdFixture\Child::class, 'handle']),
    'inherited-string' => $container->call(\ColdFixture\Child::class.'::handle'),
    'factory' => $container->call(\ColdFixture\Service::class.'@handle'),
    'default-method' => $container->call(\ColdFixture\Service::class, [], 'handle'),
    'invokable-cold', 'invokable-hot' => $container->call(\ColdFixture\Invokable::class),
    'invokable-object' => $container->call(new \ColdFixture\Invokable(new \ColdFixture\Leaf)),
    default => $container->make(\ColdFixture\Service::class)->leaf::class,
};
echo json_encode([$resolved, $container->make('autoload-observed'), $container->make('autoload-context')], JSON_THROW_ON_ERROR);
PHP);
    $results = [];
    foreach (['constructor', 'array', 'string', 'inherited-array', 'inherited-string', 'factory', 'default-method', 'invokable-cold', 'invokable-hot', 'invokable-object'] as $shape) {
        foreach (['original', 'compiled'] as $mode) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, $root.'/run.php', $mode, $shape], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Cold class loading failed: '.$error);
            }
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }
    }
    if (count(array_unique(array_map('json_encode', $results))) !== 1 || $results[0] !== ['ColdFixture\Leaf', false, 'global']) {
        throw new RuntimeException('Generated construction changed class autoload/dependency/context order.');
    }
    echo "PASS: cold class autoload, top-level binding side effects and consumer-stack ordering.\n";
} finally {
    Filesystem::remove($root);
}
