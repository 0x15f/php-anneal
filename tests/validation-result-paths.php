<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Compiler\ValidationResultRecipe;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;
use PhpParser\PrettyPrinter\Standard;

if (! ValidationResultRecipe::supported()) {
    $translator = new Translator(new ArrayLoader, 'en');
    $validator = (new Factory($translator))->make(['a' => ['b' => 3, 'extra' => 4]], ['a' => 'array', 'a.b' => 'integer']);
    if ($validator->validated() !== ['a' => ['b' => 3]]) {
        throw new RuntimeException('Unsupported SDK native fallback changed.');
    }
    echo "PASS: unsupported SDK declined; native validated result retained.\n";
    exit;
}
$root = sys_get_temp_dir().'/elide-validation-result-paths-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $reflection = new ReflectionMethod(Validator::class, 'validated');
    $lines = file($reflection->getFileName());
    array_splice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1, [(new Standard)->prettyPrint([ValidationResultRecipe::method($root)])."\n"]);
    Filesystem::write($root.'/Validator.php', implode('', $lines));
    Filesystem::write($root.'/run.php', '<?php if (($argv[2] ?? null) === "value") { function value($v, ...$args) { $GLOBALS["valueEffects"][] = "value"; if ($v instanceof stdClass) { $GLOBALS["valueEffects"][] = ["caller", debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]["function"]]; } if ($v instanceof stdClass && !function_exists("Illuminate\\\\Support\\\\is_float")) { eval(\'namespace Illuminate\\\\Support; function is_float($v) { $GLOBALS["valueEffects"][] = "float"; return \\\\is_float($v); }\'); } return $v instanceof Closure ? $v(...$args) : $v; } } require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[1] === 'compiled') { require __DIR__.'/Validator.php'; }
$t = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
$f = new Illuminate\Validation\Factory($t);
function result($v) {
    try { return ['ok', $v->validated(), $v->getData()]; }
    catch (Throwable $e) { return ['error', get_class($e), $v->errors()->toArray()]; }
}
$out = [];
// The public HTTP fixture calls FormRequest::validated twice with this schema.
$request = new class extends Illuminate\Foundation\Http\FormRequest {
    public function rules(): array { return ['name' => 'required|string|min:2|max:30', 'items' => 'required|array', 'items.*.count' => 'required|integer|min:1']; }
};
$request->setValidator($f->make(['name' => 'Example', 'items' => [['count' => 1], ['count' => 2], ['count' => 3]]], $request->rules()));
$out[] = [$request->validated('name'), $request->validated('items')];
foreach ([
    [['name' => 'value', 'extra' => 9], ['name' => 'string']],
    [['name' => null], ['name' => 'nullable']],
    [[], ['missing' => 'sometimes']],
    [['name' => 7], ['name' => 'string']],
    [['a' => ['b' => 2, 'extra' => 3]], ['a' => 'array', 'a.b' => 'integer']],
    [['literal.key' => ['*' => 3]], ['literal\\.key' => 'array', 'literal\\.key.\\*' => '']],
    [['a' => [3, 4]], ['a.*' => 'integer']],
    [['a' => ['{first}' => 5, 'other' => 8]], ['a.\\{first}' => '']],
    [['a' => ['first' => 5, 'other' => 8]], ['a.{first}' => '']],
    [[0 => null, '' => 'empty'], [0 => 'nullable', '' => 'string']],
] as [$data, $rules]) {
    foreach ([true, false] as $exclude) {
        $v = $f->make($data, $rules); $v->excludeUnvalidatedArrayKeys = $exclude;
        $out[] = result($v);
        $v->setData(['changed' => ['nested' => 8]])->setRules(['changed' => 'array', 'changed.nested' => 'integer']);
        $out[] = result($v);
    }
}
// Metadata cache remains bounded while current rules/data keep changing.
for ($index = 0; $index < 160; $index++) {
    $key = 'dynamic_'.$index.'.leaf';
    $v = $f->make(['dynamic_'.$index => ['leaf' => $index]], [$key => 'integer']);
    $out[] = $v->validated();
    $v->setData(['dynamic_'.$index => ['leaf' => $index + 1]]);
    $out[] = $v->validated();
}
// Rule order and parent/child collisions must match native assignment/reference behavior.
foreach ([['a' => 'array', 'a.b' => 'integer'], ['a.b' => 'integer', 'a' => 'array']] as $rules) {
    $shared = ['b' => 7, 'extra' => 8]; $data = ['a' => &$shared];
    $v = $f->make([], []); $v->setRules($rules);
    (new ReflectionProperty($v, 'data'))->setValue($v, $data);
    $v->excludeUnvalidatedArrayKeys = false;
    $out[] = [$v->validated(), $shared];
}
if ($argv[1] === 'compiled' && count((new ReflectionMethod(Illuminate\Validation\Validator::class, 'validated'))->getStaticVariables()['__elide_paths'] ?? []) > 128) { throw new RuntimeException('Immutable path cache exceeded bound.'); }
class ResultOverride extends Illuminate\Validation\Validator {
    public function getData() { $GLOBALS['effects'][] = 'getter'; return parent::getData(); }
}
$GLOBALS['effects'] = [];
$out[] = result(new ResultOverride($t, ['a' => 1], ['a' => 'integer']));
$out[] = $GLOBALS['effects'];
$v = $f->make(['a' => 1], ['a' => 'integer']);
$v->after(function ($v) { $v->setData(['a' => 2]); });
$out[] = result($v);
// Inject object state after validation, when native extraction may observe accessors.
$v = $f->make(['a' => ['b' => 1]], ['a.b' => 'integer']); $v->passes();
$GLOBALS['effects'] = [];
$o = new class { public function __isset($k) { $GLOBALS['effects'][] = ['isset', $k]; return true; } public function __get($k) { $GLOBALS['effects'][] = ['get', $k]; return 11; } };
(new ReflectionProperty($v, 'data'))->setValue($v, ['a' => $o]);
$out[] = ['object', $v->validated(), $GLOBALS['effects']];
// Native writes through reference-shared parent arrays must remain observable.
$v = $f->make(['a' => ['b' => 1]], ['a' => 'array', 'a.b' => 'integer']); $v->passes();
$shared = ['b' => 2]; $data = ['a' => &$shared];
(new ReflectionProperty($v, 'data'))->setValue($v, $data);
$v->excludeUnvalidatedArrayKeys = false;
$out[] = [$v->validated(), $shared];
eval('namespace Illuminate\\Validation; function data_get($data, $key, $default) { $GLOBALS["effects"][] = "lookup"; return \\data_get($data, $key, $default); }');
$GLOBALS['effects'] = [];
$out[] = result($f->make(['a' => 1], ['a' => 'integer']));
$out[] = $GLOBALS['effects'];
// Late namespace helpers must disable optimized reads/writes on every call.
eval('namespace Illuminate\\Support; function array_key_exists($key, $data) { $GLOBALS["effects"][] = "exists"; return \\array_key_exists($key, $data); }');
$GLOBALS['effects'] = [];
$out[] = result($f->make(['a' => 1], ['a' => 'integer']));
$out[] = $GLOBALS['effects'];
if ($argv[1] === 'compiled' && ((new ReflectionMethod(Illuminate\Validation\Validator::class, 'validated'))->getStaticVariables()['__elide_sdk'] ?? false) !== true) { throw new RuntimeException('Result SDK guard never activated.'); }
$out[] = $GLOBALS['valueEffects'] ?? [];
$hash = (new ReflectionProperty(Illuminate\Validation\Validator::class, 'placeholderHash'))->getValue();
echo str_replace(['__dot__'.$hash, '__asterisk__'.$hash], ['__dot__HASH', '__asterisk__HASH'], json_encode($out, JSON_THROW_ON_ERROR));
SOURCE);
    foreach (['ordinary', 'value'] as $variant) {
        $outputs = [];
        foreach (['native', 'compiled'] as $mode) {
            $process = proc_open([PHP_BINARY, $root.'/run.php', $mode, $variant], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[$mode] = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') {
                throw new RuntimeException($mode.': '.$error);
            }
        }
        if ($outputs['native'] !== $outputs['compiled']) {
            throw new RuntimeException('Native/compiled result differential mismatch: '.$variant);
        }
    }
    mkdir($root.'/app');
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    $configuration = new Configuration($root, passes: ['validators']);
    Project::load($configuration, false);
    (new Compiler)->run($configuration);
    Filesystem::write($root.'/integrated.php', <<<'INTEGRATED'
<?php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/.elide/autoload.php';
$request = new class extends Illuminate\Foundation\Http\FormRequest {
    public function rules(): array { return ['name' => 'required|string|min:2|max:30', 'items' => 'required|array', 'items.*.count' => 'required|integer|min:1']; }
};
$factory = new Illuminate\Validation\Factory(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en'));
$validator = $factory->make(['name' => 'Example', 'items' => [['count' => 1], ['count' => 2], ['count' => 3]]], $request->rules());
$request->setValidator($validator);
for ($warm = 0; $warm < 2; $warm++) { $name = $request->validated('name'); $items = $request->validated('items'); }
$method = new ReflectionMethod($validator, 'validated'); $state = $method->getStaticVariables();
if ($name !== 'Example' || $items !== [['count' => 1], ['count' => 2], ['count' => 3]] || ($state['__elide_sdk'] ?? null) !== true || count($state['__elide_paths'] ?? []) !== 5 || !str_contains($method->getFileName(), '/.elide/framework/Validator.php')) { throw new RuntimeException('Production SDK overlay paths did not activate correctly.'); }
echo 'PASS';
INTEGRATED);
    $process = proc_open([PHP_BINARY, $root.'/integrated.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $output !== 'PASS' || $error !== '') {
        throw new RuntimeException('Production path overlay regression: '.$output.$error);
    }
    echo "PASS: bounded immutable paths preserve live results, collisions/order/references, fallback effects and cache overflow.\n";
} finally {
    Filesystem::remove($root);
}
