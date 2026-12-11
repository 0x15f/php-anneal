<?php

declare(strict_types=1);

// Generated PHP is created during this process; make it eligible for OPcache immediately.
ini_set('opcache.file_update_protection', '0');

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/tests/Fixtures/Services.php';

use Anneal\Compiler\ContainerCompiler;
use Anneal\Generated\BuildsServices;
use Anneal\Support\Filesystem;
use Anneal\Tests\Fixtures\Leaf;
use Anneal\Tests\Fixtures\Left;
use Anneal\Tests\Fixtures\Port;
use Anneal\Tests\Fixtures\Right;
use Anneal\Tests\Fixtures\Root;
use Illuminate\Container\Container;

$directory = sys_get_temp_dir().'/anneal-bench-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
try {
    $compiler = new ContainerCompiler;
    Filesystem::write($directory.'/BuildsServices.php', $compiler->compile([Leaf::class, Left::class, Right::class, Root::class]));
    require $directory.'/BuildsServices.php';
    $normal = new Container;
    $compiled = new class extends Container
    {
        use BuildsServices;
    };
    foreach ([$normal, $compiled] as $container) {
        $container->bind(Port::class, Leaf::class);
    }
    $cases = [
        'Laravel container' => static function (int $n) use ($normal) {
            for ($i = 0; $i < $n; $i++) {
                $root = $normal->make(Root::class);
            }

            return $root;
        },
        'Anneal generated builds' => static function (int $n) use ($compiled) {
            for ($i = 0; $i < $n; $i++) {
                $root = $compiled->make(Root::class);
            }

            return $root;
        },
    ];
    foreach ($cases as $case) {
        $case(100);
    }
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
            $start = hrtime(true);
            $result = $case(10000);
            $samples[$name][] = (hrtime(true) - $start) / 10000 / 1000;
            unset($result);
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    printf("PHP %s; OPcache %s; JIT %s; five fresh objects/graph; nine rounds of 10,000 graphs.\n", PHP_VERSION,
        ($status['opcache_enabled'] ?? false) ? 'on' : 'off', ($status['jit']['on'] ?? false) ? 'on' : 'off');
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%-26s median %.3f us/graph; range %.3f–%.3f\n", $name, $times[4], min($times), max($times));
    }
} finally {
    Filesystem::remove($directory);
}
