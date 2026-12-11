<?php

declare(strict_types=1);

// Generated PHP is created during this process; make it eligible for OPcache immediately.
ini_set('opcache.file_update_protection', '0');

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/support/FacadeProxy.php';

use Anneal\Benchmarks\FacadeProxy;
use Anneal\Support\Filesystem;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

$root = sys_get_temp_dir().'/anneal-dispatch-bench-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $proxy = ['DBBench' => ['class' => DB::class, 'methods' => ['raw' => true]]];
    Filesystem::write($root.'/proxy.php', FacadeProxy::generate($proxy));
    $proxy = ['ManagerBench' => ['class' => DB::class, 'methods' => ['raw' => true]]];
    Filesystem::write($root.'/manager.php', FacadeProxy::generate($proxy, true));
    require $root.'/proxy.php';
    require $root.'/manager.php';
    $app = new Container;
    $app->instance('config', new Repository(['database' => ['default' => 'test',
        'connections' => ['test' => ['driver' => 'sqlite', 'database' => ':memory:']]]]));
    $app->instance('db', new DatabaseManager($app, new ConnectionFactory($app)));
    Facade::setFacadeApplication($app);
    DB::raw(0); // Warm the manager without establishing PDO.
    $method = 'call_'.substr(hash('sha256', 'raw'), 0, 16);
    $calls = [
        'Laravel DB::raw' => '\\Illuminate\\Support\\Facades\\DB::raw($i)',
        'Concrete facade proxy' => '\\Anneal\\Generated\\Facades\\DBBench::'.$method.'($i)',
        'Facade + manager specialization' => '\\Anneal\\Generated\\Facades\\ManagerBench::'.$method.'($i)',
        'Explicit raw intrinsic' => 'new \\Illuminate\\Database\\Query\\Expression($i)',
    ];
    $source = "<?php return [\n";
    foreach ($calls as $name => $call) {
        $source .= var_export($name, true).' => static function ($n) { for ($i = 0; $i < $n; $i++) { $result = '.$call.'; } return $result; },'."\n";
    }
    Filesystem::write($root.'/runners.php', $source."];\n");
    $cases = require $root.'/runners.php';
    foreach ($cases as $case) {
        $case(1000);
    }
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
            $start = hrtime(true);
            $value = $case(100000);
            $samples[$name][] = (hrtime(true) - $start) / 100000;
            unset($value);
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    printf("PHP %s; OPcache %s; JIT %s; warm manager, no SQL/PDO; nine rounds of 100,000 calls.\n", PHP_VERSION,
        ($status['opcache_enabled'] ?? false) ? 'on' : 'off', ($status['jit']['on'] ?? false) ? 'on' : 'off');
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%-34s median %.1f ns/call; range %.1f–%.1f\n", $name, $times[4], min($times), max($times));
    }
} finally {
    Filesystem::remove($root);
}
