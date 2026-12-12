<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\GeneratedSyntax;
use Elide\Compiler\NativeExecutionPolicy;
use Elide\Compiler\ValidationSuccessRecipe;
use Elide\Support\Filesystem;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Concerns\ValidatesAttributes;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;
use PhpParser\PrettyPrinter\Standard;

if (($argv[1] ?? '') === 'build') {
    $root = $argv[2];
    require $root.'/ValidatesAttributes.php';
    $supported = ValidationSuccessRecipe::supported();
    if ($supported) {
        $class = new ReflectionClass(Validator::class);
        $passes = $class->getMethod('passes');
        $lines = file($class->getFileName());
        $printer = new Standard;
        array_splice($lines, $class->getEndLine() - 1, 0, [$printer->prettyPrint([ValidationSuccessRecipe::method($root)])."\n"]);
        $prefix = GeneratedSyntax::method('public function guard() { if ($this->__elide_builtinSuccess()) { foreach ($this->after as $after) { $after(); } return $this->messages->isEmpty(); } }');
        array_splice($lines, $passes->getStartLine() + 1, 0, [$printer->prettyPrint($prefix->stmts)."\n"]);
        Filesystem::write($root.'/Validator.php', implode('', $lines));
    }
    echo json_encode($supported, JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[1] ?? '') === 'run') {
    $root = $argv[2];
    require $root.'/ValidatesAttributes.php';
    if ($argv[3] === 'compiled' && is_file($root.'/Validator.php')) {
        require $root.'/Validator.php';
    }
    $factory = new Factory(new Translator(new ArrayLoader, 'en'));
    $data = ['name' => 'Example', 'n' => 3];
    $rules = ['name' => 'required|string|min:2|max:30', 'n' => 'required|integer|min:1'];
    $factory->make($data, $rules)->passes();
    $ticks = [];
    register_tick_function(static function () use (&$ticks): void {
        $function = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? 'top';
        $ticks[$function] = ($ticks[$function] ?? 0) + 1;
    });
    $validator = $factory->make($data, $rules);
    $ok = $validator->passes();
    ksort($ticks);
    $active = method_exists($validator, '__elide_builtinSuccess')
        && ((new ReflectionMethod($validator, '__elide_builtinSuccess'))->getStaticVariables()['__elide_sdk'] ?? false) === true;
    echo json_encode(['ok' => $ok, 'ticks' => $ticks, 'active' => $active], JSON_THROW_ON_ERROR);
    exit;
}

$root = sys_get_temp_dir().'/elide-validation-lexical-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$child = static function (array $arguments): mixed {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $error !== '') {
        throw new RuntimeException('Lexical child failed: '.$output.$error);
    }

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
};
try {
    $trait = (new ReflectionClass(ValidatesAttributes::class))->getFileName();
    $source = file_get_contents($trait);
    foreach (['ticks' => 'ticks=1', 'strict0' => 'strict_types=0', 'strict1' => 'strict_types=1'] as $variant => $declaration) {
        $directory = $root.'/'.$variant;
        mkdir($directory);
        Filesystem::write($directory.'/ValidatesAttributes.php', preg_replace('/^<\?php/', '<?php declare('.$declaration.');', $source, 1));
        $supported = $child(['build', $directory]);
        if ($variant === 'ticks' && $supported) {
            throw new RuntimeException('A ticked validation trait retained the success optimization.');
        }
        $native = $child(['run', $directory, 'native']);
        $compiled = $child(['run', $directory, 'compiled']);
        if ($native['ok'] !== true || $native['ok'] !== $compiled['ok'] || $native['ticks'] !== $compiled['ticks']) {
            throw new RuntimeException('Validation lexical effects changed: '.json_encode([$variant, $native, $compiled]));
        }
        if ($variant === 'ticks' && array_sum($native['ticks']) === 0) {
            throw new RuntimeException('Tick control did not observe native trait execution.');
        }
        if ($variant !== 'ticks' && $supported && ! $compiled['active']) {
            throw new RuntimeException('Supported strict-types control never activated.');
        }
    }
    foreach (['plain' => '', 'strict0' => 'declare(strict_types=0);', 'strict1' => 'declare(strict_types=1);', 'ticks' => 'declare(ticks=1);'] as $variant => $declaration) {
        $class = 'LexicalPolicy'.ucfirst($variant);
        $file = $root.'/'.$class.'.php';
        Filesystem::write($file, '<?php '.$declaration.' class '.$class.' { public function value() { return 1; } }');
        require $file;
        if (NativeExecutionPolicy::method(new ReflectionMethod($class, 'value')) !== ($variant !== 'ticks')) {
            throw new RuntimeException('Native lexical declaration policy changed: '.$variant);
        }
    }
    echo "PASS: native validation trait ticks survive fallback; strict-type controls and source execution policies remain guarded.\n";
} finally {
    Filesystem::remove($root);
}
