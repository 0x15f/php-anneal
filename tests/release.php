<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Runtime\Artifact;
use Elide\Support\BuildStore;
use Elide\Support\Filesystem;

function releaseCommand(string $root): array
{
    $pipes = [];
    $process = proc_open([PHP_BINARY, $root.'/run.php', dirname(__DIR__).'/vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

function releaseCheck(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function releaseRejects(callable $callback, string $reason): void
{
    try {
        $callback();
    } catch (RuntimeException $error) {
        releaseCheck(str_contains($error->getMessage(), $reason), 'Unexpected verification error: '.$error->getMessage());

        return;
    }
    releaseCheck(false, 'Verification accepted: '.$reason);
}

$checks = 0;
$root = sys_get_temp_dir().'/elide-release-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    Filesystem::write($root.'/run.php', '<?php require $argv[1]; require __DIR__.\'/.elide/autoload.php\'; echo (new ReleaseFixture\\Value)->message();');
    $source = '<?php namespace ReleaseFixture; final class Value { public function message(): string { return \'first\'; } }';
    foreach ([[], ['release.immutable']] as $intrinsics) {
        Filesystem::write($root.'/app/Value.php', $source);
        $manifest = (new Compiler)->run(new Configuration($root, passes: [], intrinsics: $intrinsics));
        Artifact::verify($root.'/.elide');
        [$code, $output, $error] = releaseCommand($root);
        releaseCheck($code === 0 && $output === 'first', 'Initial generated activation: '.$error);
        Filesystem::write($root.'/app/Value.php', str_replace('first', 'changed', $source));
        [$code, $output, $error] = releaseCommand($root);
        if ($intrinsics === []) {
            releaseCheck($code !== 0 && str_contains($error, 'source changed'), 'Default activation checks mutable inputs');
        } else {
            releaseCheck($code === 0 && $output === 'first', 'Immutable activation explicitly trusts the generated release instead of rereading source');
            releaseRejects(fn () => Artifact::activate($root.'/.elide'), 'source changed');
            $header = array_intersect_key($manifest, array_flip(['compiler', 'format', 'php', 'int_size', 'location', 'project_depth', 'intrinsics']));
            foreach (['compiler' => 'other', 'format' => 0, 'php' => '0.0.0'] as $key => $value) {
                $changed = [...$header, $key => $value];
                releaseRejects(fn () => Artifact::activateImmutable($root.'/.elide', $changed), $key === 'php' ? 'PHP version' : 'format/compiler');
            }
            releaseRejects(fn () => Artifact::activateImmutable($root.'/.elide', [...$header, 'int_size' => PHP_INT_SIZE === 8 ? 4 : 8]), 'integer width');
            releaseRejects(fn () => Artifact::activateImmutable($root.'/moved/.elide', $header), 'location changed');
            releaseRejects(fn () => Artifact::activateImmutable($root.'/.elide', [...$header, 'intrinsics' => []]), 'explicit release.immutable');
        }
        $files = [];
        foreach ($manifest['artifacts'] as $path => $_) {
            $files[$path] = file_get_contents($root.'/.elide/'.$path);
        }
        releaseRejects(fn () => BuildStore::publish($root, 'unpublished', $files, [...$manifest, 'output' => 'unpublished']), 'source changed');
        releaseCheck(! is_dir($root.'/unpublished'), 'Stale immutable/full staged output is never published');
        releaseRejects(fn () => Artifact::verify($root.'/.elide'), 'source changed');
        Filesystem::write($root.'/app/Value.php', $source);
        Filesystem::write($root.'/.elide/Facades.php', file_get_contents($root.'/.elide/Facades.php')."\n// changed\n");
        releaseRejects(fn () => Artifact::verify($root.'/.elide'), 'artifact changed');
        BuildStore::clean($root, '.elide');
    }
    echo "PASS: $checks full/immutable release checks, explicit contract boundaries and deployment verification.\n";
} finally {
    Filesystem::remove($root);
}
