<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\FormRequestAttributeRecipe;
use Elide\Support\Filesystem;
use Illuminate\Foundation\Http\FormRequest;

if (! FormRequestAttributeRecipe::supported()) {
    echo "PASS: unsupported FormRequest attribute protocol retains native behavior.\n";
    exit;
}

$original = file_get_contents((new ReflectionClass(FormRequest::class))->getFileName());
$root = sys_get_temp_dir().'/elide-form-lexical-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
$autoload = dirname(__DIR__).'/vendor/autoload.php';

function formLexicalRun(array $arguments, string $error): string
{
    $process = proc_open([PHP_BINARY, ...$arguments], [1 => ['pipe', 'w'], 2 => ['file', $error, 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    $stderr = file_get_contents($error);
    if ($status !== 0 || $stderr !== '') {
        throw new RuntimeException('FormRequest lexical child failed: '.$output.$stderr);
    }

    return $output;
}

try {
    Filesystem::write($root.'/build.php', <<<'SOURCE'
<?php
require $argv[1];
spl_autoload_register(static function ($class) { if ($class === Illuminate\Foundation\Http\FormRequest::class) { require __DIR__.'/Sdk.php'; } }, true, true);
require __DIR__.'/Request.php';
if ((new ReflectionClass(Illuminate\Foundation\Http\FormRequest::class))->getFileName() !== __DIR__.'/Sdk.php') { throw new RuntimeException('Modified SDK fixture was not loaded.'); }
$supported = Elide\Compiler\FormRequestAttributeRecipe::supported();
$compiler = new Elide\Compiler\FormRequestCompiler;
$compiled = $compiler->compile([LexicalRequest::class], __DIR__);
foreach ($compiled['files'] as $file => $source) { Elide\Support\Filesystem::write(__DIR__.'/'.$file, $source); }
file_put_contents(__DIR__.'/map.php', '<?php return '.var_export($compiled['map'], true).';');
echo json_encode([$supported, $compiled['files'] !== [], array_map(static fn ($d) => $d->status, $compiler->diagnostics)], JSON_THROW_ON_ERROR);
SOURCE);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require $argv[1];
spl_autoload_register(static function ($class) { if ($class === Illuminate\Foundation\Http\FormRequest::class) { require __DIR__.'/Sdk.php'; } }, true, true);
Elide\Runtime\DefinitionPlan::sources([], __DIR__, __DIR__);
define('Elide\\Generated\\PROJECT_ROOT', __DIR__);
if ($argv[2] === 'compiled') { Elide\Runtime\FrameworkOverlay::install(require __DIR__.'/map.php', __DIR__); }
require __DIR__.'/Request.php';
$ticks = 0;
$ticker = static function () use (&$ticks) { $ticks++; };
register_tick_function($ticker);
$request = new LexicalRequest;
$result = [];
foreach ([
    [[Illuminate\Foundation\Http\Attributes\ErrorBag::class], ['errorBag']],
    [[Illuminate\Foundation\Http\Attributes\StopOnFirstFailure::class], ['stopOnFirstFailure']],
    [[Illuminate\Foundation\Http\Attributes\FailOnUnknownFields::class], []],
] as [$attributes, $properties]) { $result[] = $request->nearest($attributes, $properties); }
$result[] = Illuminate\Foundation\Http\FormRequest::lexicalProbe();
if (class_exists('Illuminate\\Foundation\\Http\\OtherLookup', false)) { $result[] = Illuminate\Foundation\Http\OtherLookup::nearestClassWithAttribute(); }
unregister_tick_function($ticker);
if ($argv[3] === 'admitted' && $argv[2] === 'compiled') {
    $cache = (new ReflectionMethod(Illuminate\Foundation\Http\FormRequest::class, 'nearestClassWithAttribute'))->getStaticVariables()['__elide_identity'] ?? [];
    if (($cache[LexicalRequest::class] ?? false) !== true) { throw new RuntimeException('Admitted attribute plan did not activate.'); }
}
echo json_encode([$result, $ticks], JSON_THROW_ON_ERROR);
SOURCE);
    $variants = ['strict-zero' => 'admitted', 'strict-one' => 'admitted', 'file-ticks' => 'declined', 'namespace-ticks' => 'declined', 'method-ticks' => 'declined', 'include' => 'declined', 'eval' => 'declined', 'anonymous-class' => 'declined', 'halt' => 'declined', 'aliased-sdk' => 'declined', 'other-method' => 'admitted'];
    foreach ($variants as $name => $eligibility) {
        $source = $original;
        if ($name === 'strict-zero' || $name === 'strict-one' || $name === 'file-ticks') {
            $declare = match ($name) {
                'strict-zero' => 'strict_types=0',
                'strict-one' => 'strict_types=1',
                default => 'ticks=1',
            };
            $source = preg_replace('/^<\?php/', '<?php declare('.$declare.');', $source, 1);
        } elseif ($name === 'namespace-ticks') {
            $source = str_replace('namespace Illuminate\\Foundation\\Http;', 'namespace Illuminate\\Foundation\\Http; declare(ticks=1);', $source, $count);
            if ($count !== 1) {
                throw new RuntimeException('SDK namespace fixture mismatch.');
            }
        }
        $probe = match ($name) {
            'include' => "public static function lexicalProbe() { return include __DIR__.'/included.php'; }",
            'eval' => "public static function lexicalProbe() { return eval('return __FILE__;'); }",
            'anonymous-class' => 'public static function lexicalProbe() { return (new class {})::class; }',
            'halt' => 'public static function lexicalProbe() { return __COMPILER_HALT_OFFSET__; }',
            default => 'public static function lexicalProbe(): int { '.($name === 'method-ticks' ? 'declare(ticks=1); ' : '')."echo ''; return 1; }",
        };
        $source = substr_replace($source, $probe."\n", strrpos($source, '}'), 0);
        if ($name === 'halt') {
            $source .= "\n__halt_compiler();fixture-data";
        }
        if ($name === 'aliased-sdk') {
            $source = str_replace('class FormRequest extends', 'class AliasedFormRequest extends', $source, $count);
            if ($count !== 1) {
                throw new RuntimeException('SDK alias fixture mismatch.');
            }
            $source .= "\nclass_alias(AliasedFormRequest::class, FormRequest::class);";
        } elseif ($name === 'other-method') {
            $source .= "\nclass OtherLookup { public static function nearestClassWithAttribute() { return 'untouched'; } }";
        }
        $directory = $root.'/'.$name;
        Filesystem::write($directory.'/Sdk.php', $source);
        Filesystem::write($directory.'/included.php', '<?php return __FILE__;');
        Filesystem::write($directory.'/Request.php', '<?php class LexicalRequest extends \\Illuminate\\Foundation\\Http\\FormRequest { public function nearest(array $a, array $p) { return $this->nearestClassWithAttribute($a, $p)?->name; } }');
        copy($root.'/build.php', $directory.'/build.php');
        copy($root.'/run.php', $directory.'/run.php');
        $build = json_decode(formLexicalRun([$directory.'/build.php', $autoload], $directory.'/build.err'), true, flags: JSON_THROW_ON_ERROR);
        $expected = $eligibility === 'admitted';
        if ($build[0] !== $expected || $build[1] !== $expected || ! in_array($expected ? 'compiled' : 'fallback', $build[2], true)) {
            throw new RuntimeException('FormRequest lexical eligibility mismatch: '.$name);
        }
        $native = formLexicalRun([$directory.'/run.php', $autoload, 'native', $eligibility], $directory.'/native.err');
        $compiled = formLexicalRun([$directory.'/run.php', $autoload, 'compiled', $eligibility], $directory.'/compiled.err');
        if ($native !== $compiled || (str_contains($name, 'ticks') && json_decode($native, true, flags: JSON_THROW_ON_ERROR)[1] < 1)) {
            throw new RuntimeException('FormRequest lexical effects changed: '.$name.' '.$native.' / '.$compiled);
        }
    }
    echo "PASS: strict FormRequest files activate while lexical hooks and file-identity-sensitive constructs retain native effects.\n";
} finally {
    Filesystem::remove($root);
}
