<?php

declare(strict_types=1);

// Generated PHP is created during this process; make it eligible for OPcache immediately.
ini_set('opcache.file_update_protection', '0');

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/tests/Fixtures/Services.php';

use Anneal\Compiler\MethodCompiler;
use Anneal\Generated\CallsServices;
use Anneal\Support\Filesystem;
use Anneal\Tests\Fixtures\Leaf;
use Illuminate\Container\Container;

class MethodWorkload
{
    public int $result = 2;

    public function &referenceHandle(Leaf $leaf, int $limit = 2): int
    {
        $this->result = $limit;

        return $this->result;
    }

    public static function staticHandle(Leaf $leaf, int $limit = 2): int
    {
        return $limit;
    }

    public function __invoke(Leaf $leaf, int $limit = 2): int
    {
        return $limit;
    }

    public function handle(Leaf $leaf, int $limit = 2): int
    {
        return $limit;
    }
}

final class InheritedMethodWorkload extends MethodWorkload {}

$directory = sys_get_temp_dir().'/anneal-method-bench-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
try {
    Filesystem::write($directory.'/CallsServices.php', (new MethodCompiler)->compile([MethodWorkload::class, InheritedMethodWorkload::class]));
    require $directory.'/CallsServices.php';
    $normal = new Container;
    $compiled = new class extends Container
    {
        use CallsServices;
    };
    $target = new MethodWorkload;
    $inherited = new InheritedMethodWorkload;
    $leaf = new Leaf;
    $cases = [];
    foreach (['Laravel' => $normal, 'Anneal' => $compiled] as $name => $container) {
        $container->instance(Leaf::class, $leaf);
        foreach (['object' => [$target, 'handle'], 'reference target' => [$target, 'referenceHandle'], 'static array' => [MethodWorkload::class, 'staticHandle'], 'static string' => MethodWorkload::class.'::staticHandle',
            'class factory' => MethodWorkload::class.'@handle', 'invokable factory' => MethodWorkload::class, 'invokable object' => $target,
            'inherited object' => [$inherited, 'handle'], 'inherited static array' => [InheritedMethodWorkload::class, 'staticHandle'],
            'inherited static string' => InheritedMethodWorkload::class.'::staticHandle'] as $shape => $callback) {
            foreach (['default' => [], 'named override' => ['limit' => 9]] as $kind => $parameters) {
                $cases[$name.' '.$shape.' '.$kind] = static function (int $iterations) use ($container, $callback, $parameters): int {
                    $result = 0;
                    for ($i = 0; $i < $iterations; $i++) {
                        $result += $container->call($callback, $parameters);
                    }

                    return $result;
                };
            }
        }
    }
    foreach ($cases as $case) {
        $case(100);
    }
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
            $start = hrtime(true);
            $result = $case(20000);
            $samples[$name][] = (hrtime(true) - $start) / 20000;
            if ($result !== (str_contains($name, 'override') ? 180000 : 40000)) {
                throw new RuntimeException('Benchmark result changed.');
            }
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    printf("PHP %s; OPcache %s; JIT %s; singleton dependency; nine rounds of 20,000 method calls.\n", PHP_VERSION,
        ($status['opcache_enabled'] ?? false) ? 'on' : 'off', ($status['jit']['on'] ?? false) ? 'on' : 'off');
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%-47s median %.1f ns/call; range %.1f–%.1f\n", $name, $times[4], min($times), max($times));
    }
} finally {
    Filesystem::remove($directory);
}
