<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Runtime\Artifact;
use Anneal\Support\BuildStore;
use Anneal\Support\Filesystem;

if (($argv[1] ?? '') === '--worker') {
    $root = $argv[2];
    $mode = $argv[3];
    if ($mode === 'hold') {
        $lock = fopen($root.'/.anneal.lock', 'c');
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Cannot acquire test lock.');
        }
        echo "ready\n";
        flush();
        fgets(STDIN);
        exit;
    }
    echo "ready\n";
    flush();
    fgets(STDIN);
    try {
        if ($mode === 'clean') {
            BuildStore::clean($root, '.anneal');
        } else {
            (new Compiler)->run(new Configuration($root, passes: []));
        }
        echo "success\n";
    } catch (RuntimeException $error) {
        echo $error->getMessage()."\n";
        exit(2);
    }
    exit;
}

function concurrentWorker(string $root, string $mode): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $root, $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    stream_set_timeout($pipes[1], 10);
    if (fgets($pipes[1]) !== "ready\n") {
        throw new RuntimeException('Worker failed to reach its synchronization barrier.');
    }

    return [$process, $pipes];
}

function concurrentResult(array $worker): array
{
    [$process, $pipes] = $worker;
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($error !== '') {
        throw new RuntimeException('Unexpected worker warning/error: '.$error);
    }

    return [$code, trim($output)];
}

$root = sys_get_temp_dir().'/anneal-concurrency-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
$workers = [];
try {
    (new Compiler)->run(new Configuration($root, passes: []));
    $before = hash_file('sha256', $root.'/.anneal/manifest.json');
    $inode = fileinode($root.'/.anneal.lock');
    $holder = concurrentWorker($root, 'hold');
    $workers[] = $holder;
    foreach (['compile', 'clean'] as $mode) {
        $worker = concurrentWorker($root, $mode);
        fwrite($worker[1][0], "go\n");
        [$code, $output] = concurrentResult($worker);
        if ($code !== 2 || $output !== 'Another compiler process owns this build.') {
            throw new RuntimeException('Competing operation bypassed a held lock.');
        }
    }
    if (hash_file('sha256', $root.'/.anneal/manifest.json') !== $before) {
        throw new RuntimeException('Rejected operations changed the published artifact.');
    }
    // Terminating the owner must release the OS lock without replacing its inode.
    proc_terminate($holder[0]);
    concurrentResult($holder);
    $workers = [];
    BuildStore::clean($root, '.anneal');
    for ($round = 0; $round < 3; $round++) {
        for ($i = 0; $i < 6; $i++) {
            $workers[] = concurrentWorker($root, 'compile');
        }
        foreach ($workers as $worker) {
            fwrite($worker[1][0], "go\n");
        }
        $wins = 0;
        foreach ($workers as $worker) {
            [$code, $output] = concurrentResult($worker);
            if ($code === 0 && $output === 'success') {
                $wins++;
            } elseif ($code !== 2 || (! str_contains($output, 'Another compiler process') && ! str_contains($output, 'Output exists'))) {
                throw new RuntimeException('Unexpected concurrent publication result: '.$output);
            }
            clearstatcache();
            if (is_dir($root.'/.anneal')) {
                Artifact::verify($root.'/.anneal', $root);
            }
        }
        $workers = [];
        Artifact::verify($root.'/.anneal', $root);
        if ($wins !== 1 || glob($root.'/.anneal-staging-*') !== [] || fileinode($root.'/.anneal.lock') !== $inode) {
            throw new RuntimeException('Publication winners, stage cleanup or stable lock inode diverged.');
        }
        for ($i = 0; $i < 6; $i++) {
            $workers[] = concurrentWorker($root, 'clean');
        }
        foreach ($workers as $worker) {
            fwrite($worker[1][0], "go\n");
        }
        $cleans = 0;
        foreach ($workers as $worker) {
            [$code, $output] = concurrentResult($worker);
            if ($code === 0 && $output === 'success') {
                $cleans++;
            } elseif ($code !== 2 || (! str_contains($output, 'Another compiler process') && ! str_contains($output, 'ownership marker'))) {
                throw new RuntimeException('Unexpected concurrent cleanup result: '.$output);
            }
        }
        $workers = [];
        clearstatcache();
        if ($cleans !== 1 || file_exists($root.'/.anneal') || fileinode($root.'/.anneal.lock') !== $inode) {
            throw new RuntimeException('Concurrent cleaners changed lock ownership or cleanup results.');
        }
    }
    echo "PASS: concurrent compiler/clean exclusion, terminated-owner lock recovery, single publication, verified artifacts and stable lock inode.\n";
} finally {
    foreach ($workers as [$process, $pipes]) {
        if (is_resource($process)) {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
    }
    Filesystem::remove($root);
}
