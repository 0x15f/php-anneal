<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

$root = sys_get_temp_dir().'/elide-validation-sdk-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    mkdir($root.'/app');
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    $config = new Configuration($root, passes: ['validators']);
    Project::load($config, false);
    (new Compiler)->run($config);
    $str = file_get_contents((new ReflectionClass(Str::class))->getFileName());
    $str = preg_replace('/(public static function studly\([^\n]+\)\s*\{)/', '$1'."\n        if (\$value === 'string') { return 'Integer'; }", $str, 1, $changed);
    if ($changed !== 1) {
        throw new RuntimeException('Str substitution fixture could not be created.');
    }
    Filesystem::write($root.'/Str.php', $str);
    $collection = file_get_contents((new ReflectionClass(Collection::class))->getFileName());
    $collection = preg_replace('/(public function mapWithKeys\([^\n]+\)\s*\{)/', '$1'."\n        \$GLOBALS['sdkEffects'][] = 'mapWithKeys';", $collection, 1, $changed);
    if ($changed !== 1) {
        throw new RuntimeException('Collection substitution fixture could not be created.');
    }
    Filesystem::write($root.'/Collection.php', $collection);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'compiled') { require __DIR__.'/.elide/autoload.php'; }
if ($argv[2] === 'cold') {
    $v = (new ReflectionClass(Illuminate\Validation\Validator::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(Illuminate\Validation\Validator::class, 'data'))->setValue($v, ['name' => 'valid']);
    (new ReflectionProperty(Illuminate\Validation\Validator::class, 'rules'))->setValue($v, ['name' => ['required', 'string']]);
    $autoload = [];
    spl_autoload_register(static function ($class) use (&$autoload) {
        if (in_array($class, [Illuminate\Support\Str::class, Illuminate\Support\Arr::class, Illuminate\Validation\ValidationRuleParser::class, Illuminate\Support\MessageBag::class], true)) { $autoload[] = $class; }
    }, true, true);
    $passed = $v->passes();
    echo json_encode([$passed, $autoload], JSON_THROW_ON_ERROR);
} elseif ($argv[2] === 'dependent') {
    $diagnostics = [];
    set_error_handler(static function ($severity, $message) use (&$diagnostics) { $diagnostics[] = [$severity, $message]; return true; });
    $translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
    $out = [];
    foreach ([3, NAN] as $value) {
        $v = new Illuminate\Validation\Validator($translator, ['items' => [['count' => $value]]], ['items' => ['required', 'array'], 'items.*.count' => ['required', 'integer', 'min:1']]);
        $v->addDependentExtensions(['integer' => static fn () => true, 'required' => static fn () => true]);
        $v->extensions = [];
        try { $passed = $v->passes(); $exception = null; }
        catch (Throwable $error) { $passed = null; $exception = [get_class($error), $error->getMessage()]; }
        $keys = (new ReflectionProperty(Illuminate\Validation\Validator::class, 'implicitAttributeKeys'))->getValue($v);
        $out[] = [$passed, $exception, $v->errors()->toArray(), $v->failed(), $keys];
    }
    restore_error_handler();
    echo json_encode([$out, $diagnostics], JSON_THROW_ON_ERROR);
} elseif ($argv[2] === 'collection') {
    if (class_exists(Illuminate\Support\Collection::class, false)) { throw new RuntimeException('Collection warmed before substitution test.'); }
    spl_autoload_register(static function ($class) { if ($class === Illuminate\Support\Collection::class) { require __DIR__.'/Collection.php'; } }, true, true);
    $GLOBALS['sdkEffects'] = [];
    $translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
    $v = new Illuminate\Validation\Validator($translator, ['name' => 'valid'], ['name' => ['required', 'string', 'min:2']]);
    $first = [$v->passes(), $v->errors()->toArray()];
    $v->setRules(['name' => ['required', 'string', 'max:9']]);
    $second = [$v->passes(), $v->errors()->toArray()];
    echo json_encode([$first, $second, $GLOBALS['sdkEffects']], JSON_THROW_ON_ERROR);
} else {
    if (class_exists(Illuminate\Support\Str::class, false)) { throw new RuntimeException('Str warmed before substitution test.'); }
    spl_autoload_register(static function ($class) { if ($class === Illuminate\Support\Str::class) { require __DIR__.'/Str.php'; } }, true, true);
    $translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
    $v = new Illuminate\Validation\Validator($translator, ['name' => 'valid'], ['name' => ['required', 'string', 'min:2']]);
    $first = [$v->passes(), $v->errors()->toArray()];
    $second = [$v->passes(), $v->errors()->toArray()];
    echo json_encode([$first, $second], JSON_THROW_ON_ERROR);
}
SOURCE);
    foreach (['cold', 'substituted', 'collection', 'dependent'] as $scenario) {
        $outputs = [];
        foreach (['native', 'compiled'] as $mode) {
            $errorPath = $root.'/'.$scenario.'-'.$mode.'.stderr';
            $process = proc_open([PHP_BINARY, $root.'/run.php', $mode, $scenario], [1 => ['pipe', 'w'], 2 => ['file', $errorPath, 'w']], $pipes);
            $outputs[$mode] = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $code = proc_close($process);
            $error = file_get_contents($errorPath);
            if ($code !== 0 || $error !== '') {
                throw new RuntimeException($scenario.' '.$mode.': '.$error);
            }
        }
        if ($outputs['native'] !== $outputs['compiled']) {
            throw new RuntimeException($scenario.' SDK definition differential mismatch: '.$outputs['native'].' / '.$outputs['compiled']);
        }
    }
    echo "PASS: validation cold dependency autoload order and substituted Str/Collection SDK behavior remain native across repeated calls.\n";
} finally {
    Filesystem::remove($root);
}
