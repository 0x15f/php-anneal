<?php

declare(strict_types=1);

ini_set('opcache.file_update_protection', '0');
require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Config\Repository;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;

final class ControllerLeaf {}
final class ControllerRecord
{
    public function __construct(public int $id = 7) {}
}
final class ControllerWorkload
{
    public function union(int|string $value): int
    {
        return (int) $value;
    }

    public function variadic(int ...$values): int
    {
        return array_sum($values);
    }

    public function plain(ControllerLeaf $leaf, int $limit = 2): int
    {
        return $limit;
    }

    public function attributed(#[Config('demo.limit')] int $limit, ControllerLeaf $leaf): int
    {
        return $limit;
    }

    public function bound(#[Config('demo.limit')] int $limit, ControllerRecord $record, string $label = 'default'): int
    {
        return $limit + $record->id;
    }
}

$root = sys_get_temp_dir().'/anneal-controller-bench-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    (new Compiler)->run(new Configuration($root, classes: [ControllerWorkload::class], passes: ['controllers']));
    require $root.'/.anneal/autoload.php';
    $normal = new Container;
    $compiled = new Container;
    foreach ([$normal, $compiled] as $container) {
        $container->instance(ControllerLeaf::class, new ControllerLeaf);
        $container->instance('config', new Repository(['demo' => ['limit' => 2]]));
    }
    $target = new ControllerWorkload;
    $cases = [];
    foreach (['Laravel' => new ControllerDispatcher($normal), 'Anneal' => new Anneal\Generated\ControllerDispatcher($compiled)] as $name => $dispatcher) {
        foreach (['plain' => 2, 'attributed' => 2, 'bound' => 9, 'union' => 2, 'variadic' => 2] as $method => $expected) {
            $route = new Route(['GET'], '/', []);
            $route->bind(Request::create('/'));
            if ($method === 'union') {
                $route->setParameter('value', 2);
            }
            if ($method === 'variadic') {
                $route->setParameter('one', 1);
                $route->setParameter('two', 1);
            }
            if ($method === 'bound') {
                $route->setParameter('record', new ControllerRecord);
                $route->setParameter('label', 'provided');
            }
            $cases[$name.' '.$method] = [static fn () => $dispatcher->dispatch($route, $target, $method), $expected];
        }
    }
    foreach ($cases as [$case]) {
        for ($i = 0; $i < 512; $i++) {
            $case();
        }
    }
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => [$case, $expected]) {
            $start = hrtime(true);
            for ($iteration = 0; $iteration < 20000; $iteration++) {
                $result = $case();
            }
            $samples[$name][] = (hrtime(true) - $start) / 20000;
            if ($result !== $expected) {
                throw new RuntimeException('Controller benchmark result changed.');
            }
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    printf("PHP %s; OPcache %s; JIT %s; singleton dependency, live Config attribute, bound record; nine alternating rounds of 20,000 dispatches.\n", PHP_VERSION,
        ($status['opcache_enabled'] ?? false) ? 'on' : 'off', ($status['jit']['on'] ?? false) ? 'on' : 'off');
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%-25s median %.1f ns/dispatch; range %.1f–%.1f\n", $name, $times[4], min($times), max($times));
    }
} finally {
    Filesystem::remove($root);
}
