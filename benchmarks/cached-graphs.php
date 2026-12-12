<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;

interface CachedBenchmarkPort {}
class CachedBenchmarkService implements CachedBenchmarkPort
{
    public function __construct(public string $value) {}
}
class CachedBenchmarkRoot
{
    public function __construct(public CachedBenchmarkPort $first, public CachedBenchmarkService $second) {}
}

class CachedBenchmarkLeaf {}
class CachedBenchmarkTwig
{
    public function __construct(public CachedBenchmarkLeaf $leaf) {}
}
class CachedBenchmarkMixedRoot
{
    public function __construct(public CachedBenchmarkPort $first, public CachedBenchmarkTwig $second) {}
}

class CachedBenchmarkOptionsRoot
{
    public function __construct(public CachedBenchmarkPort $first, public CachedBenchmarkTwig $second, public bool $enabled = true, public array $options = ['mode' => 'local']) {}
}

class CachedBenchmarkInheritedRoot extends CachedBenchmarkOptionsRoot {}

trait CachedBenchmarkConstruction
{
    public function wire(CachedBenchmarkPort $first, CachedBenchmarkTwig $second, bool $enabled = true, array $options = ['mode' => 'local'])
    {
        $this->first = $first;
        $this->second = $second;
        $this->enabled = $enabled;
        $this->options = $options;
    }
}
class CachedBenchmarkTraitRoot
{
    use CachedBenchmarkConstruction { wire as __construct; }

    public CachedBenchmarkPort $first;

    public CachedBenchmarkTwig $second;

    public bool $enabled;

    public array $options;
}
class CachedBenchmarkInheritedTraitRoot extends CachedBenchmarkTraitRoot {}

$root = sys_get_temp_dir().'/anneal-cached-benchmark-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    mkdir($root.'/app');
    $traits = in_array('--traits', $argv, true);
    $inherited = in_array('--inherited', $argv, true);
    $defaults = $traits || $inherited || in_array('--defaults', $argv, true);
    $mixed = $defaults || in_array('--mixed', $argv, true);
    $target = $traits ? ($inherited ? CachedBenchmarkInheritedTraitRoot::class : CachedBenchmarkTraitRoot::class) : ($inherited ? CachedBenchmarkInheritedRoot::class : ($defaults ? CachedBenchmarkOptionsRoot::class : ($mixed ? CachedBenchmarkMixedRoot::class : CachedBenchmarkRoot::class)));
    $instances = ! in_array('--baseline', $argv, true);
    $configuration = new Configuration($root, classes: [$target], passes: ['container', 'graphs'], intrinsics: ['framework.stock-helpers', 'graphs.stages', 'graphs.pure', ...($instances ? ['graphs.instances'] : [])]);
    (new Compiler)->run($configuration, application: new Container);
    require $root.'/.anneal/autoload.php';
    $containers = ['native' => new Container, 'compiled' => new Anneal\Generated\Container];
    foreach ($containers as $container) {
        $container->instance(CachedBenchmarkPort::class, new CachedBenchmarkService('first'));
        if (! $mixed) {
            $container->instance(CachedBenchmarkService::class, new CachedBenchmarkService('second'));
        }
    }
    $iterations = in_array('--smoke', $argv, true) ? 1000 : 100000;
    foreach ($containers as $container) {
        for ($i = 0; $i < 10000; $i++) {
            $container->make($target);
        }
    }
    $method = ($mixed ? '__annealMixed_' : '__annealCached_').substr(hash('sha256', $target), 0, 20);
    if ($instances && ! (new ReflectionMethod($containers['compiled'], $method))->invoke($containers['compiled']) instanceof $target) {
        throw new RuntimeException('Cached graph benchmark path did not activate.');
    }
    $samples = ['native' => [], 'compiled' => []];
    for ($round = 0; $round < 8; $round++) {
        foreach ($round % 2 === 0 ? ['native', 'compiled'] : ['compiled', 'native'] as $mode) {
            $container = $containers[$mode];
            $start = hrtime(true);
            for ($i = 0; $i < $iterations; $i++) {
                $object = $container->make($target);
            }
            $samples[$mode][] = (hrtime(true) - $start) / $iterations;
            if ($object->first !== $container->make(CachedBenchmarkPort::class) || (! $mixed && $object->second !== $container->make(CachedBenchmarkService::class))) {
                throw new RuntimeException('Benchmark changed dependency identity.');
            }
        }
    }
    $medians = [];
    foreach ($samples as $mode => $values) {
        sort($values);
        $medians[$mode] = ($values[3] + $values[4]) / 2;
    }
    echo json_encode(['traits' => $traits, 'inherited' => $inherited, 'defaults' => $defaults, 'mixed' => $mixed, 'instances' => $instances, 'php' => PHP_VERSION, 'laravel' => Application::VERSION, 'opcache' => ini_get('opcache.enable_cli'), 'jit' => ini_get('opcache.jit'), 'iterations' => $iterations, 'ns_per_root' => $medians, 'samples' => $samples], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
} finally {
    Filesystem::remove($root);
}
