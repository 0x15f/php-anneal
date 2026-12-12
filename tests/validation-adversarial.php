<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\ValidatorCompiler;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-validation-adversarial-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $result = (new ValidatorCompiler)->compile($root, true);
    foreach ($result['files'] as $file => $source) {
        Filesystem::write($root.'/'.$file, $source);
    }
    Filesystem::write($root.'/map.php', '<?php return '.var_export($result['map'], true).';');
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[1] === 'compiled') { \Anneal\Runtime\FrameworkOverlay::install(require __DIR__.'/map.php', __DIR__); }
(new ReflectionProperty(\Illuminate\Validation\Validator::class, 'placeholderHash'))->setValue(null, 'adversarial');
$translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader, 'en');
class AdversarialValidator extends \Illuminate\Validation\Validator {
    public function validateString($attribute, $value) { return false; }
}
function state($validator) {
    $out = [];
    foreach (['currentRule', 'numericRules', 'failedRules', 'distinctValues', 'excludeAttributes'] as $name) {
        $out[$name] = (new ReflectionProperty(\Illuminate\Validation\Validator::class, $name))->getValue($validator);
    }
    return [$out, $validator->errors()->toArray(), $validator->getData()];
}
if (($argv[2] ?? '') === 'support-helper') {
    eval('namespace Illuminate\\Support; function preg_split(...$arguments) { return ["Intercepted"]; }');
    $v = new \Illuminate\Validation\Validator($translator, ['x' => 'yes'], ['x' => 'required|string|min:1|max:3']);
    try { echo serialize([$v->passes(), $v->failed()]); }
    catch (Throwable $e) { echo serialize([$e::class, $e->getMessage()]); }
    exit;
}
$values = ['', ' ', "\t\n\r\0\x0B", "\xc2\xa0", "\xe2\x80\x8b", "e\xcc\x81", "\xf0\x9f\x91\xa9\xe2\x80\x8d\xf0\x9f\x92\xbb", "\xff\xfe", "a\0b", '0', '00', '01', '1', '+1', '-1', ' 1 ', '1.0', '1e3', '999999999999999999999999999999', '9007199254740993', 0, 1, -1, PHP_INT_MAX, PHP_INT_MIN, 1.0, -0.0, 0.5, INF, NAN, true, false, null, [], [1], ['a' => null], ['a' => ['b' => 3]]];
$sets = [
    ['required'], ['required', 'string'], ['string', 'required'],
    ['required', 'integer'], ['integer', 'required'],
    ['required', 'array'], ['array', 'required'],
    ['required', 'min:0', 'max:999999999'], ['required', 'min:01', 'max:00003'],
    ['required', 'string', 'min:1', 'max:3'], ['min:1', 'required', 'max:3', 'string'],
    ['required', 'integer', 'min:0', 'max:999999999'], ['max:999999999', 'min:0', 'required', 'integer'],
    ['required', 'nullable', 'string'], ['sometimes', 'required', 'integer'],
    ['bail', 'required', 'string', 'min:1'], ['required', 'numeric', 'max:3'],
];
$cases = [];
foreach ($values as $value) { foreach ($sets as $rules) { $cases[] = [['x' => $value], ['x' => $rules]]; } }
foreach ($sets as $rules) { $cases[] = [[], ['x' => $rules]]; }
$cases[] = [['items' => [['id' => 1], ['id' => 2]]], ['items.*.id' => 'required|integer|min:0|max:2']];
$cases[] = [['items' => [['id' => 1], []]], ['items.*.id' => 'required|integer']];
$cases[] = [['a.b' => 3, 'a' => ['b' => 1]], ['a\\.b' => 'required|integer|min:2', 'a.b' => 'required|integer|max:2']];
$cases[] = [['x' => null], ['x' => 'nullable|string', 'missing' => 'nullable|integer']];
$output = [];
foreach ($cases as $index => [$data, $rules]) {
    foreach ([false, true] as $stop) {
        $validator = new \Illuminate\Validation\Validator($translator, $data, $rules);
        $validator->stopOnFirstFailure($stop);
        $afterStates = [];
        $validator->after(function ($v) use (&$afterStates) { $afterStates[] = state($v); });
        $entry = [];
        try {
            $entry[] = $validator->passes();
            $entry[] = state($validator);
            $entry[] = $validator->passes();
            $entry[] = state($validator);
            $entry[] = $afterStates;
        } catch (Throwable $error) {
            $entry[] = [$error::class, $error->getMessage()];
        }
        $output[$index.'-'.(int) $stop] = $entry;
    }
}
foreach (['mutate', 'message', 'extension', 'subclass'] as $mode) {
    $class = $mode === 'subclass' ? AdversarialValidator::class : \Illuminate\Validation\Validator::class;
    $v = new $class($translator, ['x' => 'yes'], ['x' => 'required|string|min:1|max:3']);
    $log = [];
    if ($mode === 'extension') { $v->addExtension('string', function (...$args) use (&$log) { $log[] = 'extension'; return false; }); }
    $v->after(function ($validator) use (&$log, $mode) {
        $log[] = state($validator);
        if ($mode === 'mutate') { $validator->setData(['x' => 'longer']); }
        if ($mode === 'message') { $validator->errors()->add('x', 'after-failure'); }
    });
    $output[$mode] = [$v->passes(), state($v), $v->passes(), state($v), $log];
}
if ($argv[1] === 'compiled' && ! method_exists(\Illuminate\Validation\Validator::class, '__anneal_builtinSuccess')) { throw new RuntimeException('Success path was not generated.'); }
echo base64_encode(serialize($output));
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['file', $root.'/child-stderr.log', 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $error = file_get_contents($root.'/child-stderr.log');
        if ($exit !== 0 || $error !== '') {
            throw new RuntimeException($mode.' adversarial probe failed: '.$error.$outputs[$mode]);
        }
    }
    $helperOutputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode, 'support-helper'], [1 => ['pipe', 'w'], 2 => ['file', $root.'/child-stderr.log', 'w']], $pipes);
        $helperOutputs[$mode] = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $error = file_get_contents($root.'/child-stderr.log');
        if ($exit !== 0 || $error !== '') {
            throw new RuntimeException($mode.' helper probe failed: '.$error);
        }
    }
    if ($helperOutputs['native'] !== $helperOutputs['compiled']) {
        throw new RuntimeException('Support helper mismatch: '.var_export($helperOutputs, true));
    }
    if ($outputs['native'] !== $outputs['compiled']) {
        $native = unserialize(base64_decode($outputs['native']));
        $compiled = unserialize(base64_decode($outputs['compiled']));
        $mismatches = [];
        foreach ($native as $key => $value) {
            if (serialize($value) !== serialize($compiled[$key] ?? null)) {
                $mismatches[] = [$key, $value, $compiled[$key] ?? null];
            }
            if (count($mismatches) === 3) {
                break;
            }
        }
        throw new RuntimeException('Native/compiled mismatch: '.var_export($mismatches, true));
    }
    echo "PASS: adversarial validation strings/Unicode/malformed bytes, numeric boundaries, rule ordering, missing/nullable/wildcard/literal-dot data, currentRule/numeric state, repeated calls, after mutation/errors, stop/bail/extensions/subclasses.\n";
} finally {
    Filesystem::remove($root);
}
