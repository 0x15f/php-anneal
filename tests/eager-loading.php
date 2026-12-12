<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

function eagerRun(array $command, string $directory, array $environment): string
{
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, $environment);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Eager-loading fixture failed: '.$output.$error);
    }

    return $output;
}

$root = sys_get_temp_dir().'/anneal-eager-loading-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
$environment = getenv();
foreach (['COMPOSER_VENDOR_DIR', 'COMPOSER_BIN_DIR', 'COMPOSER_ROOT_VERSION'] as $variable) {
    unset($environment[$variable]);
}
$environment = [...$environment, 'COMPOSER' => 'composer.json', 'COMPOSER_AUTH' => '{}', 'COMPOSER_HOME' => $root.'/composer-home', 'COMPOSER_NO_INTERACTION' => '1'];
try {
    Filesystem::write($root.'/composer.json', json_encode(['name' => 'demo/eager-loading', 'autoload' => ['psr-4' => ['EagerFixture\\' => 'app/'], 'files' => ['support/boot.php']], 'config' => ['allow-plugins' => false]], JSON_THROW_ON_ERROR));
    Filesystem::write($root.'/support/boot.php', '<?php $GLOBALS["eagerEvents"][] = "boot"; require_once dirname(__DIR__)."/app/Eager.php";');
    Filesystem::write($root.'/app/Eager.php', <<<'SOURCE'
<?php
namespace EagerFixture;
$GLOBALS['eagerEvents'][] = 'source';
interface Tag {}
trait Fields { public array $options = ['base' => true]; }
class Leaf {}
class Service implements Tag { public array $options = ['base' => true]; public function __construct(public Leaf $leaf) {} }
function origin(): string { return __FILE__; }
SOURCE);
    Filesystem::write($root.'/app/Cold.php', <<<'SOURCE'
<?php
namespace EagerFixture;
$GLOBALS['eagerEvents'][] = ['cold', class_exists(Service::class, false)];
class Cold extends Service {}
SOURCE);
    eagerRun(['composer', 'dump-autoload', '--no-scripts', '--no-plugins', '--no-interaction'], $root, $environment);
    $configuration = new Configuration($root, passes: ['container', 'graphs'], intrinsics: ['framework.stock-helpers', 'graphs.stages', 'graphs.pure']);
    Project::load($configuration, false);
    (new Compiler)->run($configuration);
    Filesystem::write($root.'/alternative.php', '<?php namespace EagerFixture; class Cold extends Service {}');
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require $argv[1];
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[2] !== 'native';
if ($argv[2] === 'substitute') { require __DIR__.'/alternative.php'; }
if ($compiled) {
    $map = $native = $origins = $class = $file = $plans = 'caller-state';
    try { $activationResult = require __DIR__.'/.anneal/autoload.php'; }
    catch (RuntimeException $error) {
        if ($argv[2] !== 'substitute' || !str_contains($error->getMessage(), 'source ownership')) { throw $error; }
        echo 'substitution rejected'; exit;
    }
    if ($argv[2] === 'substitute') { throw new RuntimeException('Substituted source was accepted.'); }
    if ([$map, $native, $origins, $class, $file, $plans] !== array_fill(0, 6, 'caller-state') || $activationResult !== 1) { throw new RuntimeException('Activation leaked loader locals or changed its include result.'); }
}
$type = $compiled ? Anneal\Generated\Container::class : Illuminate\Container\Container::class;
$c = new $type;
$service = $c->make(EagerFixture\Service::class);
$first = $c->make(EagerFixture\Cold::class);
$second = $c->make(EagerFixture\Cold::class);
if ($argv[2] === 'repeat') {
    try { require __DIR__.'/.anneal/autoload.php'; }
    catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'source ownership')) { throw $error; }
        echo 'repeat rejected'; exit;
    }
    throw new RuntimeException('An already-active application was activated twice.');
}
if ($compiled) {
    foreach ([EagerFixture\Service::class, EagerFixture\Cold::class] as $class) {
        $method = '__annealPure_'.substr(hash('sha256', $class), 0, 20);
        if (!(new ReflectionMethod($c, $method))->invoke($c) instanceof $class) { throw new RuntimeException('Eager/cold constructor graph did not activate.'); }
    }
}
$native = (new ReflectionClass(EagerFixture\Service::class))->getFileName() === __DIR__.'/app/Eager.php';
$coldOverlay = str_contains((new ReflectionClass(EagerFixture\Cold::class))->getFileName(), '/.anneal/source/');
if (!$native || $coldOverlay !== $compiled) { throw new RuntimeException('Whole-file native fallback or cold overlay selection failed.'); }
echo json_encode([$GLOBALS['eagerEvents'], $first !== $second, $first->leaf !== $second->leaf, $service->options, EagerFixture\origin() === __DIR__.'/app/Eager.php'], JSON_THROW_ON_ERROR);
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $flags = [];
        foreach (['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size'] as $setting) {
            $flags = [...$flags, '-d', $setting.'='.ini_get($setting)];
        }
        $outputs[] = eagerRun([PHP_BINARY, ...$flags, $root.'/run.php', dirname(__DIR__).'/vendor/autoload.php', $mode], $root, $environment);
    }
    if ($outputs[0] !== $outputs[1]) {
        throw new RuntimeException('Composer eager-loading changed behavior: '.json_encode($outputs));
    }
    foreach (['substitute' => 'substitution rejected', 'repeat' => 'repeat rejected'] as $mode => $expected) {
        $output = eagerRun([PHP_BINARY, ...$flags, $root.'/run.php', dirname(__DIR__).'/vendor/autoload.php', $mode], $root, $environment);
        if ($output !== $expected) {
            throw new RuntimeException('Eager activation ownership boundary failed: '.$mode);
        }
    }
    echo "PASS actual Composer eager files, transitive shared-file declarations, cold overlays and active native-source DI graphs\n";
} finally {
    Filesystem::remove($root);
}
