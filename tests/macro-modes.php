<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

function macroModeChild(string $script, bool $compiled): array
{
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $script, $compiled ? 'compiled' : 'native'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

$root = sys_get_temp_dir().'/anneal-macro-modes-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    foreach (['StrictCounter' => 1, 'WeakCounter' => 0] as $class => $strict) {
        Filesystem::write($root.'/app/'.$class.'.php', '<?php declare(strict_types='.$strict.'); namespace MacroModeFixture; class '.$class.' { use \\Illuminate\\Support\\Traits\\Macroable; private string $secret = \'6\'; }');
    }
    Filesystem::write($root.'/app/WeakRecipes.php', <<<'SOURCE'
<?php
namespace MacroModeFixture;
function typedInt(int $value): int { return $value; }
function weakRecipes(): void {
    StrictCounter::macro('scalarCall', function (): int { return \MacroModeFixture\typedInt($this->secret); });
    StrictCounter::macro('scalarReturn', function (): int { return '12'; });
    WeakCounter::macro('sameMode', function (): int { return '13'; });
}
function weakCall(StrictCounter $counter): int { return $counter->scalarCall(); }
function weakReturn(StrictCounter $counter): int { return $counter->scalarReturn(); }
function sameMode(WeakCounter $counter): int { return $counter->sameMode(); }
SOURCE);
    Filesystem::write($root.'/app/StrictRecipes.php', <<<'SOURCE'
<?php declare(strict_types=1);
namespace MacroModeFixture;
function strictRecipes(): void {
    WeakCounter::macro('scalarCall', function (): int { return \MacroModeFixture\typedInt($this->secret); });
    WeakCounter::macro('scalarReturn', function (): int { return '12'; });
}
function strictCall(WeakCounter $counter): int { return $counter->scalarCall(); }
function strictReturn(WeakCounter $counter): int { return $counter->scalarReturn(); }
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { $map = [\'MacroModeFixture\\\\StrictCounter\' => \'StrictCounter.php\', \'MacroModeFixture\\\\WeakCounter\' => \'WeakCounter.php\']; if (isset($map[$class])) { require_once __DIR__.\'/../app/\'.$map[$class]; } });');
    $config = new Configuration($root, passes: ['macros'], intrinsics: ['macros.static']);
    Project::load($config, false);
    (new Compiler)->run($config);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
trait_exists(\Illuminate\Support\Traits\Macroable::class);
$compiled = $argv[1] === 'compiled';
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; }
$strict = new MacroModeFixture\StrictCounter;
$weak = new MacroModeFixture\WeakCounter;
$prefix = $compiled ? '/.anneal/source' : '';
require __DIR__.$prefix.'/app/WeakRecipes.php';
require __DIR__.$prefix.'/app/StrictRecipes.php';
MacroModeFixture\weakRecipes();
MacroModeFixture\strictRecipes();
$results = [];
foreach ([fn () => MacroModeFixture\weakCall($strict), fn () => MacroModeFixture\weakReturn($strict), fn () => MacroModeFixture\sameMode($weak), fn () => MacroModeFixture\strictCall($weak), fn () => MacroModeFixture\strictReturn($weak)] as $case) {
    try { $results[] = $case(); } catch (Throwable $error) { $results[] = $error::class; }
}
if ($compiled) {
    $traits = glob(__DIR__.'/.anneal/MacroBodies/*.php');
    if (count($traits) !== 4) { throw new RuntimeException('Expected four cross-mode recipe traits.'); }
    foreach ($traits as $file) {
        $id = basename($file, '.php');
        $method = '__anneal_body_'.$id;
        $owner = method_exists($strict, $method) ? $strict : $weak;
        if ((new ReflectionMethod($owner, $method))->getFileName() !== $file) {
            throw new RuntimeException('Cross-mode recipe did not execute from its generated trait.');
        }
    }
}
for ($i = 0; $i < 512; $i++) {
    if (MacroModeFixture\weakCall($strict) !== 6) { throw new RuntimeException('Warm macro mismatch.'); }
}
if ((bool) ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0') {
    $jit = opcache_get_status(false)['jit'] ?? [];
    if (! ($jit['on'] ?? false)) { throw new RuntimeException('Requested JIT is not active.'); }
}
echo json_encode($results, JSON_THROW_ON_ERROR);
SOURCE);
    [$nativeCode, $native, $nativeError] = macroModeChild($root.'/run.php', false);
    [$compiledCode, $compiled, $compiledError] = macroModeChild($root.'/run.php', true);
    if ($nativeCode !== 0 || $compiledCode !== 0 || $native !== $compiled || $nativeError !== '' || $compiledError !== '') {
        throw new RuntimeException('Cross-file macro modes diverged: native='.$native.' compiled='.$compiled.' '.$nativeError.$compiledError);
    }
    if (json_decode($native, true, flags: JSON_THROW_ON_ERROR) !== [6, 12, 13, TypeError::class, TypeError::class]) {
        throw new RuntimeException('Cross-file strict/weak controls were not exercised.');
    }
    $traitFiles = glob($root.'/.anneal/MacroBodies/*.php');
    $name = 'Recipe_'.basename($traitFiles[0], '.php');
    Filesystem::write($root.'/collision.php', str_replace('TRAIT_NAME', $name, <<<'SOURCE'
<?php
namespace Anneal\Generated\MacroBodies { trait TRAIT_NAME {} }
namespace {
    require __DIR__.'/vendor/autoload.php';
    try { require __DIR__.'/.anneal/autoload.php'; }
    catch (\RuntimeException $error) { echo $error->getMessage(); exit(0); }
    exit(1);
}
SOURCE));
    [$collisionCode, $collision, $collisionError] = macroModeChild($root.'/collision.php', true);
    if ($collisionCode !== 0 || $collision !== 'Generated macro trait ownership mismatch.' || $collisionError !== '') {
        throw new RuntimeException('Foreign generated trait was not rejected safely: '.$collision.$collisionError);
    }
    echo "PASS: cross-file macro body scalar-call and return strictness in both directions.\n";
} finally {
    Filesystem::remove($root);
}
