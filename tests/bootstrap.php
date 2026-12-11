<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Support\Filesystem;

$package = dirname(__DIR__);
$root = sys_get_temp_dir().'/anneal-bootstrap-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
mkdir($root.'/bootstrap/cache', 0700, true);
$count = 0;
function bootstrapCommand(array $arguments): array
{
    $pipes = [];
    $process = proc_open($arguments, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out, $err];
}
function bootstrapCheck(bool $ok, string $message): void
{
    global $count;
    $count++;
    if (! $ok) {
        throw new RuntimeException($message);
    }
}
try {
    Filesystem::write($root.'/composer.json', json_encode(['name' => 'demo/application', 'autoload' => ['psr-4' => ['Demo\\' => 'app/']]], JSON_THROW_ON_ERROR));
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === \'Demo\\Greeting\') { require __DIR__.\'/../app/Greeting.php\'; } });');
    Filesystem::write($root.'/app/Greeting.php', '<?php namespace Demo; final class Greeting { public function hello(): string { return \'first\'; } }');
    Filesystem::write($root.'/anneal.php', "<?php return ['sources' => ['app'], 'passes' => ['container']];\n");
    Filesystem::write($root.'/bootstrap/app.php', '<?php $application = \\Anneal\\Laravel\\Bootstrap::application(dirname(__DIR__)); return $application::configure(basePath: dirname(__DIR__))->create();');
    Filesystem::write($root.'/activate.php', '<?php require __DIR__.\'/vendor/autoload.php\'; $class = \\Anneal\\Laravel\\Bootstrap::application(__DIR__); echo $class;');
    $cli = [PHP_BINARY, '-d', 'memory_limit=512M', $package.'/bin/anneal'];
    [$code, $out, $err] = bootstrapCommand([...$cli, 'compile', '--project='.$root, '--boot']);
    bootstrapCheck($code === 0, 'Initial booted build: '.$err);
    [$code, $out, $err] = bootstrapCommand([PHP_BINARY, $root.'/activate.php']);
    bootstrapCheck($code === 0 && $out === 'Anneal\\Generated\\Application', 'Generated application selection: '.$err);
    foreach (['anneal.php', 'bootstrap/app.php'] as $metadataFile) {
        $original = file_get_contents($root.'/'.$metadataFile);
        Filesystem::write($root.'/'.$metadataFile, $original."\n// metadata changed\n");
        [$code, $out, $err] = bootstrapCommand([PHP_BINARY, $root.'/activate.php']);
        bootstrapCheck($code !== 0 && str_contains($err, 'metadata input changed'), 'Changed configuration/bootstrap invalidates activation');
        Filesystem::write($root.'/'.$metadataFile, $original);
    }
    Filesystem::write($root.'/app/Greeting.php', '<?php namespace Demo; final class Greeting { public function hello(): string { return \'second\'; } }');
    [$code, $out, $err] = bootstrapCommand([...$cli, 'analyze', '--project='.$root, '--boot']);
    bootstrapCheck($code === 0, 'Stale generated build does not prevent analysis bootstrap: '.$err);
    [$code] = bootstrapCommand([...$cli, 'clean', '--project='.$root]);
    bootstrapCheck($code === 0, 'Stale build can be cleaned');
    [$code, $out, $err] = bootstrapCommand([...$cli, 'compile', '--project='.$root, '--boot']);
    bootstrapCheck($code === 0, 'Rebuild through stable bootstrap: '.$err);
    Filesystem::write($root.'/runner.php', '<?php return static function ($app) { $app->make(\\stdClass::class); };');
    [$code, $out, $err] = bootstrapCommand([...$cli, 'profile', '--project='.$root, '--boot', '--runner=runner.php']);
    bootstrapCheck($code === 0, 'Bootstrap selects profiling application: '.$err);
    $profile = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    bootstrapCheck($profile['workload']['stdClass']['calls'] === 1, 'Profile workload recorded');
    echo "PASS: $count bootstrap/rebuild checks.\n";
} finally {
    Filesystem::remove($root);
}
