<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixtures/Services.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Support\Filesystem;
use Elide\Tests\Fixtures\Leaf;
use Elide\Tests\Fixtures\OtherLeaf;
use Elide\Tests\Fixtures\Port;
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

    public function combine(Port $port, string $label = 'default', int $limit = 2): array
    {
        return [$port::class, $label, $limit, array_slice(func_get_args(), 3)];
    }

    public function nullable(?Port $port = null): ?string
    {
        return $port === null ? null : $port::class;
    }

    public function union(Port|string|null $value = null): mixed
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

$root = sys_get_temp_dir().'/elide-methods-'.bin2hex(random_bytes(6));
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
    $manifest = (new Compiler)->run(new Configuration($root, classes: [Job::class, Endpoint::class, Leaf::class, OtherLeaf::class],
        passes: ['container', 'methods', 'controllers'], intrinsics: ['framework.stock-helpers']));
    foreach (['optional', 'combine', 'nullable', 'union'] as $method) {
        expectMethod(count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'methods' && $d->status === 'compiled' && $d->symbol === Job::class.'::'.$method)) === 1, 'Common defaults and overrides compile: '.$method);
    }
    require $root.'/.elide/autoload.php';
    $normal = new Container;
    $compiled = new Elide\Generated\Container;
    foreach ([$normal, $compiled] as $container) {
        $container->bind(Port::class, Leaf::class);
        $container->when(Job::class)->needs(Port::class)->give(OtherLeaf::class);
        expectMethod($container->call([new Job, 'handle']) === OtherLeaf::class, 'Method contextual injection');
        expectMethod($container->call([new Job, 'handle'], ['port' => new Leaf]) === Leaf::class, 'Method parameter fallback');
        expectMethod($container->call([new Job, 'optional']) === 'default', 'Optional method default');
        expectMethod($container->call([new Job, 'optional'], ['value' => 12]) === '12', 'Method override scalar coercion');
        expectMethod($container->call([new Job, 'combine'], ['label' => 'named', 'limit' => '9']) === [OtherLeaf::class, 'named', 9, []], 'Named overrides and contextual injection');
        $byType = new Leaf;
        expectMethod($container->call([new Job, 'combine'], [Port::class => $byType, 'port' => new OtherLeaf]) === [OtherLeaf::class, 'default', 2, [$byType]], 'Name overrides take precedence and preserve unused type arguments');
        expectMethod($container->call([new Job, 'combine'], [Port::class => new Leaf, 'tail']) === [Leaf::class, 'default', 2, ['tail']], 'Class-name override and remaining positional arguments');
        expectMethod($container->call([new Job, 'nullable'], ['port' => null]) === null, 'Explicit null name override');
        expectMethod($container->call([new Job, 'nullable']) === OtherLeaf::class, 'Bound optional class uses contextual resolution');
        $container->offsetUnset(Port::class);
        $contextualOnly = $container->call([new Job, 'nullable']);
        if ($container === $normal) {
            $baselineContextualOnly = $contextualOnly;
        }
        expectMethod($contextualOnly === $baselineContextualOnly, 'Optional class follows installed BoundMethod default policy');
        $container->bind(Port::class, Leaf::class);
        expectMethod($container->call([new Job, 'union']) === null && $container->call([new Job, 'union'], ['value' => 'provided']) === 'provided', 'Union default and explicit value');
        $container->bindMethod(Job::class.'@handle', fn () => 'bound-method');
        expectMethod($container->call([new Job, 'handle']) === 'bound-method', 'Method binding overrides generated code');
    }
    $normalDispatcher = new ControllerDispatcher($normal);
    $compiledDispatcher = new Elide\Generated\ControllerDispatcher($compiled);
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
