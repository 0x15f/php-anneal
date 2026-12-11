<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixtures/Services.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Anneal\Tests\Fixtures\Leaf;
use Anneal\Tests\Fixtures\OtherLeaf;
use Anneal\Tests\Fixtures\Port;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;

final class Job
{
    public function handle(Port $port): string
    {
        return $port::class;
    }

    public function optional(string $value = 'default'): string
    {
        return $value;
    }
}
final class BoundRecord
{
    public function __construct(public int $id = 1) {}
}
final class Endpoint
{
    public function show(Port $port, string $slug = 'home', ?BoundRecord $record = null): array
    {
        return [$port::class, $slug, $record?->id];
    }
}

$root = sys_get_temp_dir().'/anneal-methods-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
$count = 0;
function expectMethod(bool $ok, string $message): void
{
    global $count;
    $count++;
    if (! $ok) {
        throw new RuntimeException($message);
    }
}
try {
    (new Compiler)->run(new Configuration($root, classes: [Job::class, Endpoint::class, Leaf::class, OtherLeaf::class],
        passes: ['container', 'methods', 'controllers']));
    require $root.'/.anneal/autoload.php';
    $normal = new Container;
    $compiled = new Anneal\Generated\Container;
    foreach ([$normal, $compiled] as $container) {
        $container->bind(Port::class, Leaf::class);
        $container->when(Job::class)->needs(Port::class)->give(OtherLeaf::class);
        expectMethod($container->call([new Job, 'handle']) === OtherLeaf::class, 'Method contextual injection');
        expectMethod($container->call([new Job, 'handle'], ['port' => new Leaf]) === Leaf::class, 'Method parameter fallback');
        expectMethod($container->call([new Job, 'optional']) === 'default', 'Optional method fallback');
        $container->bindMethod(Job::class.'@handle', fn () => 'bound-method');
        expectMethod($container->call([new Job, 'handle']) === 'bound-method', 'Method binding overrides generated code');
    }
    $normalDispatcher = new ControllerDispatcher($normal);
    $compiledDispatcher = new Anneal\Generated\ControllerDispatcher($compiled);
    $route = new Route(['GET'], '/{slug}', []);
    $route->bind(Request::create('/article'));
    $first = $normalDispatcher->dispatch($route, new Endpoint, 'show');
    expectMethod($first === $compiledDispatcher->dispatch($route, new Endpoint, 'show'), 'Route class dependency and primitive ordering');
    $route->setParameter('record', new BoundRecord(42));
    expectMethod($normalDispatcher->dispatch($route, new Endpoint, 'show') === $compiledDispatcher->dispatch($route, new Endpoint, 'show'), 'Route-bound object preserved');
    $route = new Route(['GET'], '/', []);
    $route->bind(Request::create('/'));
    expectMethod($normalDispatcher->dispatch($route, new Endpoint, 'show') === $compiledDispatcher->dispatch($route, new Endpoint, 'show'), 'Controller defaults preserved');
    $normal->bind(Port::class, OtherLeaf::class);
    $compiled->bind(Port::class, OtherLeaf::class);
    expectMethod($normalDispatcher->dispatch($route, new Endpoint, 'show') === $compiledDispatcher->dispatch($route, new Endpoint, 'show'), 'Controller dependency rebinding');
    echo "PASS: $count method/controller checks.\n";
} finally {
    Filesystem::remove($root);
}
