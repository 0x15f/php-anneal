<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\ValidationResultRecipe;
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
$root = sys_get_temp_dir().'/elide-validation-result-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $reflection = new ReflectionMethod(Validator::class, 'validated');
    $lines = file($reflection->getFileName());
    array_splice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1, [(new Standard)->prettyPrint([ValidationResultRecipe::method($root)])."\n"]);
    Filesystem::write($root.'/Validator.php', implode('', $lines));
    Filesystem::write($root.'/run.php', '<?php if (($argv[2] ?? null) === "value") { function value($v, ...$args) { $GLOBALS["valueEffects"][] = "value"; if ($v instanceof stdClass && !function_exists("Illuminate\\\\Support\\\\is_float")) { eval(\'namespace Illuminate\\\\Support; function is_float($v) { $GLOBALS["valueEffects"][] = "float"; return \\\\is_float($v); }\'); } return $v instanceof Closure ? $v(...$args) : $v; } } require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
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
    echo "PASS: live result extraction, exclusions, null/missing/errors, placeholders/special segments, subclass/accessor/helper effects, callbacks and references.\n";
} finally {
    Filesystem::remove($root);
}
