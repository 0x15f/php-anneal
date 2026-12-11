<?php

declare(strict_types=1);

// Generated PHP is created during this process; make it eligible for OPcache immediately.
ini_set('opcache.file_update_protection', '0');

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BenchmarkModel extends Model
{
    protected $table = 'items';
}

$root = sys_get_temp_dir().'/anneal-eloquent-bench-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    $source = <<<'PHP'
<?php
namespace EloquentWorkload;
use Illuminate\Database\Eloquent\Builder;
function limit(Builder $builder) { return $builder->limit(1); }
function sql(Builder $builder) { return $builder->toSql(); }
PHP;
    Filesystem::write($root.'/app/Workload.php', $source);
    Filesystem::write($root.'/original.php', str_replace('EloquentWorkload', 'OriginalWorkload', $source));
    (new Compiler)->run(new Configuration($root, passes: ['eloquent']));
    require $root.'/.anneal/autoload.php';
    require $root.'/original.php';
    require $root.'/.anneal/source/app/Workload.php';
    $builder = (new Builder((new Connection(null))->query()))->setModel(new BenchmarkModel);
    $cases = [
        'Laravel fluent forwarding' => static fn () => OriginalWorkload\limit($builder),
        'Anneal fluent forwarding' => static fn () => EloquentWorkload\limit($builder),
        'Laravel SQL passthrough' => static fn () => OriginalWorkload\sql($builder),
        'Anneal SQL passthrough' => static fn () => EloquentWorkload\sql($builder),
    ];
    foreach ($cases as $case) {
        $case();
    }
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
            $start = hrtime(true);
            for ($iteration = 0; $iteration < 20000; $iteration++) {
                $result = $case();
            }
            $samples[$name][] = (hrtime(true) - $start) / 20000;
            if (str_contains($name, 'fluent') ? $result !== $builder : ! is_string($result)) {
                throw new RuntimeException('Eloquent benchmark result changed.');
            }
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    printf("PHP %s; OPcache %s; JIT %s; stock builder, no database IO; nine alternating rounds of 20,000 calls.\n", PHP_VERSION,
        ($status['opcache_enabled'] ?? false) ? 'on' : 'off', ($status['jit']['on'] ?? false) ? 'on' : 'off');
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%-28s median %.1f ns/call; range %.1f–%.1f\n", $name, $times[4], min($times), max($times));
    }
} finally {
    Filesystem::remove($root);
}
