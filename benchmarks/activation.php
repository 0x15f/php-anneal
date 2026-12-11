<?php

declare(strict_types=1);

// Generated PHP is created during this process; make it eligible for OPcache immediately.
ini_set('opcache.file_update_protection', '0');

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Runtime\Artifact;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-activation-bench-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    for ($index = 0; $index < 512; $index++) {
        Filesystem::write($root.'/app/Service'.$index.'.php', '<?php namespace ActivationFixture; final class Service'.$index.' { public const PAYLOAD = '.var_export(str_repeat('x', 1024), true).'; }');
    }
    $manifest = (new Compiler)->run(new Configuration($root, passes: [], intrinsics: ['release.immutable']));
    $header = array_intersect_key($manifest, array_flip(['compiler', 'format', 'php', 'int_size', 'location', 'project_depth', 'intrinsics']));
    $directory = $root.'/.anneal';
    $cases = [
        'Full artifact verification' => static fn () => Artifact::verify($directory),
        'Immutable header activation' => static fn () => Artifact::activateImmutable($directory, $header),
        'Manifest JSON read/decode' => static fn () => json_decode(file_get_contents($directory.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR),
    ];
    foreach ($cases as $case) {
        $case();
    }
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
            $iterations = $name === 'Immutable header activation' ? 10000 : 10;
            $start = hrtime(true);
            for ($iteration = 0; $iteration < $iterations; $iteration++) {
                $case();
            }
            $samples[$name][] = (hrtime(true) - $start) / $iterations / 1000000;
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    printf("PHP %s; OPcache %s; JIT %s; 512 source files (~512 KiB), generated copies, warm filesystem; nine alternating rounds (10 full/JSON checks, 10,000 header activations).\n", PHP_VERSION,
        ($status['opcache_enabled'] ?? false) ? 'on' : 'off', ($status['jit']['on'] ?? false) ? 'on' : 'off');
    foreach ($samples as $name => $times) {
        sort($times);
        $scale = $times[4] < 1 ? 1000 : 1;
        printf("%-28s median %.3f %s/check; range %.3f–%.3f\n", $name, $times[4] * $scale, $scale === 1000 ? 'us' : 'ms', min($times) * $scale, max($times) * $scale);
    }
} finally {
    Filesystem::remove($root);
}
