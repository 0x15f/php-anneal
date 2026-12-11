<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\DependencyGraph;
use Anneal\Source\ApplicationMetadata;
use Illuminate\Container\Container;

interface GraphPort {}
class GraphLeaf implements GraphPort
{
    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }
}
class GraphBranch
{
    public function __construct(public GraphPort $port) {}
}
class GraphRoot
{
    public function __construct(public GraphBranch $branch, public GraphPort $port) {}
}
class GraphCycleA
{
    public function __construct(public GraphCycleB $next) {}
}
class GraphCycleB
{
    public function __construct(public GraphCycleA $next) {}
}
class GraphDefault
{
    public function __construct(public GraphLeaf $leaf = new GraphLeaf) {}
}
class GraphOpaque {}
class GraphDynamic
{
    public function __construct(public GraphOpaque $opaque, public ?GraphPort $optional = null, public int $count = 3) {}
}

$container = new Container;
$container->singleton(GraphPort::class, GraphLeaf::class);
$factoryCalls = 0;
$secret = 'synthetic-private-capture';
$container->bind(GraphOpaque::class, static function () use (&$factoryCalls, $secret) {
    $factoryCalls++;
    throw new RuntimeException($secret);
});
$metadata = ApplicationMetadata::capture($container);
$planner = new DependencyGraph;
$graph = $planner->plan([GraphRoot::class, GraphCycleA::class, GraphDefault::class, GraphDynamic::class], $metadata['registrations'], dirname(__DIR__));
$nodes = $graph['nodes'];
$check = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$check($nodes[GraphRoot::class]['parameters'][0]['dependency'] === GraphBranch::class, 'Root graph edge missing.');
$check($nodes[GraphBranch::class]['parameters'][0]['dependency'] === GraphPort::class, 'Transitive interface edge missing.');
$check($nodes[GraphPort::class]['concrete'] === GraphLeaf::class && $nodes[GraphPort::class]['observed_shared'], 'Bound concrete and lifetime observation missing.');
$check($nodes[GraphCycleB::class]['parameters'][0]['boundaries'] === ['cycle'], 'Cycle did not terminate explicitly.');
$check($nodes[GraphOpaque::class]['boundaries'] === ['opaque-factory'], 'Opaque factory did not remain a dynamic boundary.');
$check($nodes[GraphDynamic::class]['parameters'][1]['boundaries'] === ['optional-binding'], 'Optional binding semantics missing.');
$check($nodes[GraphDynamic::class]['parameters'][2]['boundaries'] === ['default-or-context'], 'Primitive context/default semantics missing.');
$check($factoryCalls === 0 && GraphLeaf::$constructed === 0, 'Planning executed a factory or object default.');
$check(! str_contains(json_encode($graph, JSON_THROW_ON_ERROR), $secret), 'Planning retained captured factory data.');
$container->bind(GraphPort::class, static fn () => new GraphLeaf);
$changed = $planner->plan([GraphRoot::class], ApplicationMetadata::capture($container)['registrations'], dirname(__DIR__));
$check($changed['nodes'][GraphPort::class]['boundaries'] === ['opaque-factory'], 'Planner reused stale binding recipes.');
$check(! isset($changed['nodes'][GraphCycleA::class]), 'Planner retained nodes from a previous application.');
echo "Dependency graph recipes, cycles, dynamic boundaries, and non-execution passed.\n";
