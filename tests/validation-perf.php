<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Compiler\ValidationSuccessRecipe;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-validation-perf-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    mkdir($root.'/app');
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    $config = new Configuration($root, passes: ['validators']);
    Project::load($config, false);
    (new Compiler)->run($config);
    $supported = ValidationSuccessRecipe::supported();
    if (str_contains(file_get_contents($root.'/.anneal/framework/Validator.php'), '__anneal_builtinSuccess') !== $supported) {
        throw new RuntimeException('Builtin protocol activation disagrees with the exact SDK proof.');
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
$translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
$factory = new Illuminate\Validation\Factory($translator);
mt_srand(820116);
$values = [null, '', ' ', 'a', 'ab', 'éé', 'abcdef', '02', '1', '0', 0, 1, -1, 2.5, false, true, [], [1]];
$schemas = [
    ['name' => ['required', 'string', 'min:2', 'max:30'], 'items' => ['required', 'array'], 'items.*.count' => ['required', 'integer', 'min:1']],
    ['name' => ['required', 'integer', 'min:0', 'max:7']],
    ['name' => ['min:2', 'required', 'string']],
    ['name' => ['required', 'string', 'nullable', 'max:3']],
    ['name' => ['sometimes', 'required', 'string']],
    ['name' => ['required', 'array', 'min:1', 'max:2']],
];
function snapshot($v) {
    try { $ok = $v->passes(); $error = null; } catch (Throwable $e) { $ok = null; $error = [get_class($e), $e->getMessage()]; }
    $state = [];
    foreach (['currentRule', 'numericRules', 'failedRules', 'distinctValues', 'distinctValueGroups'] as $property) {
        $state[$property] = (new ReflectionProperty(Illuminate\Validation\Validator::class, $property))->getValue($v);
    }
    return [$ok, $error, $v->errors()->toArray(), $v->getData(), $v->getRules(), $state];
}
$out = [];
for ($i = 0; $i < 180; $i++) {
    $data = ['name' => $values[mt_rand(0, count($values)-1)], 'items' => [['count' => $values[mt_rand(0, 15)]]]];
    if ($i % 9 === 0) { unset($data['name']); }
    $v = $factory->make($data, $schemas[$i % count($schemas)]);
    if ($i % 7 === 0) { $v->after(function ($v) { if ($v->getData()['name'] ?? false) { $v->errors()->add('hook', 'ran'); } }); }
    if ($i % 11 === 0) { $v->addExtension('extra', fn () => false); }
    if ($i % 13 === 0) { $v->stopOnFirstFailure(); }
    $out[] = snapshot($v);
    $v->setData(['name' => 'valid', 'items' => [['count' => 3], ['count' => '4']]]);
    $out[] = snapshot($v);
    $v->setRules(['name' => ['required', 'integer', 'min:1']]);
    $v->setData(['name' => 4]);
    $out[] = snapshot($v);
}
class AccessData implements ArrayAccess {
    public function offsetExists(mixed $offset): bool { $GLOBALS['access'][] = ['exists', $offset]; return $offset === 'name'; }
    public function offsetGet(mixed $offset): mixed { $GLOBALS['access'][] = ['get', $offset]; return 'valid'; }
    public function offsetSet(mixed $offset, mixed $value): void { throw new LogicException('unexpected write'); }
    public function offsetUnset(mixed $offset): void { throw new LogicException('unexpected unset'); }
}
$object = new AccessData;
foreach ([
    [['node' => $object], ['node.name' => ['required', 'string', 'min:2', 'max:9']]],
    [['node' => [$object], 'unused' => $object], ['node' => ['required', 'array', 'min:1', 'max:2']]],
    [['node' => $object], ['node' => ['required', 'string']]],
    [['node' => ['name' => 'valid'], 'unused' => array_fill(0, 300, [$object])], ['node.name' => ['required', 'string', 'min:2', 'max:9']]],
    [['node' => ['name' => 'nested'], 'node.name' => 'literal'], ['node.name' => ['required', 'string', 'min:2', 'max:9']]],
] as [$data, $rules]) {
    $GLOBALS['access'] = [];
    $validator = $factory->make($data, $rules);
    if (array_key_exists('node.name', $data)) {
        // Exercise Arr::get exact dotted-key precedence without constructor placeholders.
        (new ReflectionProperty(Illuminate\Validation\Validator::class, 'data'))->setValue($validator, $data);
    }
    $out[] = snapshot($validator);
    $out[] = $GLOBALS['access'];
}
// New compiler guards must never resolve through application namespace helpers.
eval('namespace Illuminate\\Validation; function get_class($object) { $GLOBALS["helperCalls"][] = "get_class"; return Validator::class; } function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = 0) { $GLOBALS["helperCalls"][] = "preg_match"; return 0; }');
$GLOBALS['helperCalls'] = [];
class OverrideValidator extends Illuminate\Validation\Validator {
    public function validateString($attribute, $value) { return false; }
}
$out[] = snapshot(new OverrideValidator($translator, ['name' => 'valid'], ['name' => ['required', 'string', 'min:2']]));
$out[] = snapshot($factory->make(['name' => 'valid'], ['name' => ['required', 'string', 'min:2']]));
$out[] = $GLOBALS['helperCalls'];
class CacheControl extends Illuminate\Support\Str {
    public static function poison() { self::$studlyCache['string'] = 'Integer'; }
}
CacheControl::poison();
$out[] = snapshot($factory->make(['name' => 'valid'], ['name' => ['required', 'string', 'min:2']]));
Illuminate\Support\Str::flushCache();
$out[] = snapshot($factory->make(['name' => 'valid'], ['name' => ['required', 'string', 'min:2']]));
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['file', $root.'/child-stderr.log', 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $error = file_get_contents($root.'/child-stderr.log');
        if ($exit !== 0 || $error !== '') {
            throw new RuntimeException($mode.': '.$error);
        }
    }
    if ($outputs['native'] !== $outputs['compiled']) {
        file_put_contents('/private/tmp/anneal-validation-native.json', $outputs['native']);
        file_put_contents('/private/tmp/anneal-validation-compiled.json', $outputs['compiled']);
        throw new RuntimeException('Fresh-process builtin validation differential mismatch.');
    }
    echo 'PASS: '.($supported ? 'proved builtin fast path' : 'unsupported SDK native fallback').", 540 fresh-process validation states, callbacks, live rules/data, subclass and namespace helper guards.\n";
} finally {
    Filesystem::remove($root);
}
