<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Compiler\MacroPass;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-source-dependencies-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/ParentCounter.php', <<<'SOURCE'
<?php
namespace DependencyFixture;
$GLOBALS['events'][] = ['parent'];
class ParentCounter { use \Illuminate\Support\Traits\Macroable; }
SOURCE);
    Filesystem::write($root.'/app/Counter.php', <<<'SOURCE'
<?php
namespace DependencyFixture;
$GLOBALS['events'][] = ['child', class_exists(ParentCounter::class, false)];
class Counter extends ParentCounter implements Tag { use Fields; public int $number = 7; }
function register(): void { Counter::macro('add', function (int $amount): int { return $this->number + $amount; }); }
SOURCE);
    Filesystem::write($root.'/app/Fields.php', '<?php namespace DependencyFixture; trait Fields {}');
    Filesystem::write($root.'/app/Tag.php', '<?php namespace DependencyFixture; interface Tag {}');
    $key = MacroPass::key('DependencyFixture\\Counter', 'add');
    Filesystem::write($root.'/alternative.php', '<?php namespace DependencyFixture; $GLOBALS[\'events\'][] = [\'alternative\']; class ParentCounter { use \\Illuminate\\Support\\Traits\\Macroable; final public static function __anneal_macro_'.$key.'() { return null; } }');
    Filesystem::write($root.'/alternative-trait.php', '<?php namespace DependencyFixture; trait Fields { final public static function __anneal_macro_'.$key.'() { return null; } }');
    Filesystem::write($root.'/alternative-interface.php', '<?php namespace DependencyFixture; interface Tag {}');
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'DependencyFixture\\\\\')) { require_once __DIR__.\'/../app/\'.substr($class, strlen(\'DependencyFixture\\\\\')).\'.php\'; } });');
    $config = new Configuration($root, passes: ['macros'], intrinsics: ['macros.static']);
    Project::load($config, false);
    (new Compiler)->run($config);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if (ini_get('opcache.enable_cli')) {
    $status = opcache_get_status(false);
    if (!($status['opcache_enabled'] ?? false) || (ini_get('opcache.jit') === 'tracing' && !($status['jit']['on'] ?? false))) { throw new RuntimeException('Requested opcode cache/JIT was not active.'); }
}
if ($argv[2] === 'preloaded') { class_exists(DependencyFixture\ParentCounter::class); trait_exists(DependencyFixture\Fields::class); interface_exists(DependencyFixture\Tag::class); }
if ($argv[1] === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
$GLOBALS['events'] = [];
if (in_array($argv[2], ['hot', 'trait', 'interface'], true)) { class_exists(DependencyFixture\ParentCounter::class); }
if ($argv[2] === 'trait') { require __DIR__.'/alternative-trait.php'; }
if ($argv[2] === 'interface') { require __DIR__.'/alternative-interface.php'; }
if (in_array($argv[2], ['hot', 'trait', 'interface'], true)) { trait_exists(DependencyFixture\Fields::class); interface_exists(DependencyFixture\Tag::class); }
if ($argv[2] === 'alternative') { require __DIR__.'/alternative.php'; }
$counter = new DependencyFixture\Counter;
DependencyFixture\register();
echo json_encode([$GLOBALS['events'], $counter->add(3), str_contains((new ReflectionClass($counter))->getFileName(), '/.anneal/source/')], JSON_THROW_ON_ERROR);
SOURCE);
    foreach (['cold', 'hot', 'alternative', 'trait', 'interface', 'preloaded'] as $mode) {
        $results = [];
        foreach (['original', 'compiled'] as $type) {
            $pipes = [];
            $command = [PHP_BINARY, $root.'/run.php', $type, $mode];
            if (ini_get('opcache.enable_cli')) {
                $command = [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0',
                    '-d', 'opcache.jit='.ini_get('opcache.jit'), '-d', 'opcache.jit_buffer_size='.ini_get('opcache.jit_buffer_size'),
                    $root.'/run.php', $type, $mode];
            }
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Source dependency fixture failed: '.$err);
            }
            $results[$type] = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        }
        if (array_slice($results['original'], 0, 2) !== array_slice($results['compiled'], 0, 2)
            || $results['compiled'][2] !== in_array($mode, ['hot', 'preloaded'], true)) {
            throw new RuntimeException('Source dependency fallback or autoload ordering changed: '.$mode.' '.json_encode($results));
        }
    }
    echo "PASS: structural injection checks, final-method conflict avoidance, cold autoload ordering and warm compiled source.\n";
} finally {
    Filesystem::remove($root);
}
