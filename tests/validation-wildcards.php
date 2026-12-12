<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\ValidationWildcardRecipe;
use Elide\Support\Filesystem;
use Illuminate\Support\Traits\Macroable;
use Illuminate\Validation\Validator;
use PhpParser\PrettyPrinter\Standard;

if (! ValidationWildcardRecipe::supported()) {
    echo "SKIP: wildcard source protocol unsupported.\n";
    exit;
}
$root = sys_get_temp_dir().'/elide-wildcards-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $class = new ReflectionClass(Validator::class);
    $method = $class->getMethod('addRules');
    $lines = file($class->getFileName());
    $printer = new Standard;
    array_splice($lines, $class->getEndLine() - 1, 0, [$printer->prettyPrint(ValidationWildcardRecipe::helpers())."\n"]);
    array_splice($lines, $method->getStartLine() + 1, 0, [$printer->prettyPrint(ValidationWildcardRecipe::prefix($root)->stmts)."\n"]);
    Filesystem::write($root.'/Validator.php', implode('', $lines));
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if (($argv[2] ?? null) === 'marker') { eval('namespace Illuminate\\Support; class UndefinedValue { public function __construct() { $GLOBALS["markerEffects"][] = "marker"; } }'); }
if ($argv[1] === 'compiled') { require __DIR__.'/Validator.php'; }
$t = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
$f = new Illuminate\Validation\Factory($t);
// Warm dependencies with native fallback before checking the optimized live path.
$f->make(['rows' => [['value' => 1]]], ['rows.*.value' => 'integer'])->passes();
function state($v) {
    $out = [$v->getRules(), (new ReflectionProperty($v, 'implicitAttributes'))->getValue($v), $v->getData()];
    try { $out[] = $v->passes(); $out[] = $v->errors()->toArray(); } catch (Throwable $e) { $out[] = [get_class($e), $e->getMessage()]; }
    return $out;
}
$out = [];
$cases = [
    [[7 => 1, 2 => 2], ['*' => 'integer']],
    [['name' => 'Example', 'items' => [['count' => 1], ['count' => 2], ['count' => 3]]], ['name' => 'required|string|min:2|max:30', 'items' => 'required|array', 'items.*.count' => 'required|integer|min:1']],
    [['rows' => [7 => ['n' => 4], 2 => ['n' => null], 'named' => ['n' => 8]]], ['rows.*.n' => 'nullable|integer']],
    [['a' => [['b' => [1, 2]], ['b' => [3]]]], ['a.*.b.*' => 'integer']],
    [['a' => [['n' => 1], ['n' => 2]]], ['a.0.n' => 'integer|max:9', 'a.*.n' => 'required', 'a.1.n' => 'min:1']],
    [['a' => [['n' => 1], ['n' => 2]]], ['a.*.n' => 'integer', 'a.0.*' => 'required']],
    [['a' => []], ['a.*.n' => 'required']],
    [['a' => [['n' => 1], []]], ['a.*.n' => 'required']],
    [['a' => [['n' => []]]], ['a.*.n' => 'array']],
    [['a' => [['n' => [2]]]], ['a.*.n' => 'array']],
    [['a' => [['n' => 1]]], ['a.*.n' => ['required', 'integer']]],
    [['literal.key' => [2]], ['literal\\.key.*' => 'integer']],
    [['a' => ['' => ['n' => 1]]], ['a.*.n' => 'integer']],
];
foreach ($cases as [$data, $rules]) {
    $v = $f->make($data, $rules); $out[] = state($v);
    $v->addRules(['changed.*.n' => 'integer']); $out[] = state($v);
    $v->setData(['changed' => [['n' => 9]]])->setRules(['changed.*.n' => 'required|integer']); $out[] = state($v);
}
// Vary payload shapes and rule insertion order independently of the HTTP fixture.
for ($case = 0; $case < 40; $case++) {
    $rows = [];
    for ($index = 0; $index < $case % 6; $index++) { $rows[$index % 2 ? 'key_'.$index : $index * 3] = ['value' => ($case + $index) % 4 ? $index : null, 'sibling' => $case]; }
    if ($case % 7 === 0 && $rows !== []) { unset($rows[array_key_first($rows)]['value']); }
    $rules = ['records.*.value' => 'nullable|integer', 'records' => 'array'];
    if ($case % 2) { $rules = array_reverse($rules, true); }
    $out[] = state($f->make(['records' => $rows, 'unrelated' => 9], $rules));
}
// Native object initialization can mutate the live object: never pre-read it.
$object = (object) ['n' => 7];
$out[] = state($f->make(['a' => [$object]], ['a.*.n' => 'nullable|integer']));
$out[] = $object;
// Invalid native rule values must retain warning/exception behavior before mutation.
$warnings = [];
set_error_handler(static function ($severity, $message) use (&$warnings) { $warnings[] = [$severity, $message]; return true; });
try { $out[] = state($f->make(['a' => [['n' => 1]]], ['a.*.n' => 'integer', 'a.0.n' => 7])); }
catch (Throwable $e) { $out[] = [get_class($e), $e->getMessage()]; }
restore_error_handler(); $out[] = $warnings;
// Skipped regex must not retain an error that native wildcard matching clears.
foreach ([['a.*.n' => 'integer'], ['plain' => 'integer']] as $rules) {
    @preg_match('/[/', '');
    $v = $f->make(['a' => [['n' => 1]], 'plain' => 7], $rules);
    $out[] = [$v->getRules(), preg_last_error(), preg_last_error_msg()];
}
preg_match('/ok/', 'ok');
// The native wildcard initializer never visits unrelated deeply nested data.
$deep = [];
for ($depth = 0; $depth < 100; $depth++) { $deep = ['nested' => $deep]; }
$v = $f->make([], []);
(new ReflectionProperty($v, 'data'))->setValue($v, ['a' => [['n' => 1]], 'unrelated' => $deep]);
$v->addRules(['a.*.n' => 'integer']); $out[] = state($v);
// Tiny live PCRE limits must retain native matching/failure behavior.
$limit = ini_get('pcre.backtrack_limit'); ini_set('pcre.backtrack_limit', '0');
$out[] = state($f->make(['a' => [['n' => 1]]], ['a.*.n' => 'integer']));
ini_set('pcre.backtrack_limit', $limit);
$shared = ['n' => 5]; $data = ['a' => [&$shared]];
$v = $f->make([], []); (new ReflectionProperty($v, 'data'))->setValue($v, $data);
$v->addRules(['a.*.n' => 'integer']); $out[] = [state($v), $shared];
$rule = 'integer'; $rules = ['a.*.n' => &$rule];
$v = $f->make(['a' => [['n' => 1]]], $rules); $out[] = [state($v), $rule];
class WildcardOverride extends Illuminate\Validation\Validator { public function addRules($rules) { $GLOBALS['effects'][] = 'override'; return parent::addRules($rules); } }
$GLOBALS['effects'] = [];
$out[] = state(new WildcardOverride($t, ['a' => [['n' => 1]]], ['a.*.n' => 'integer']));
$out[] = $GLOBALS['effects'];
if ($argv[1] === 'compiled' && ($argv[2] ?? null) !== 'marker' && ((new ReflectionMethod(Illuminate\Validation\Validator::class, 'addRules'))->getStaticVariables()['__elide_sdk'] ?? null) !== true) { throw new RuntimeException('Wildcard guards never activated.'); }
// Late helpers and their effects must force native expansion.
eval('namespace Illuminate\\Validation; function preg_match($pattern, $subject, &$matches = null) { $GLOBALS["effects"][] = "match"; return \\preg_match($pattern, $subject, $matches); }');
$GLOBALS['effects'] = [];
$out[] = state($f->make(['a' => [['n' => 1]]], ['a.*.n' => 'integer']));
$out[] = $GLOBALS['effects'];
$out[] = $GLOBALS['markerEffects'] ?? [];
$hash = (new ReflectionProperty(Illuminate\Validation\Validator::class, 'placeholderHash'))->getValue();
echo str_replace(['__dot__'.$hash, '__asterisk__'.$hash], ['__dot__HASH', '__asterisk__HASH'], json_encode($out, JSON_THROW_ON_ERROR));
SOURCE);
    // A source-identical addRules body is insufficient when extra magic observes guards.
    $magic = file($class->getFileName());
    array_splice($magic, $class->getEndLine() - 1, 0, ['public function __isset($key) { $GLOBALS["magic"][] = "isset:".$key; return false; } public function __get($key) { $GLOBALS["magic"][] = "get:".$key; return []; }'."\n"]);
    Filesystem::write($root.'/MagicValidator.php', implode('', $magic));
    Filesystem::write($root.'/magic.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'MAGIC'
require __DIR__.'/MagicValidator.php';
if (Elide\Compiler\ValidationWildcardRecipe::supported()) { throw new RuntimeException('Magic SDK must decline before guard reads.'); }
$v = new Illuminate\Validation\Validator(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en'), [], []);
Closure::bind(function () { unset($this->data, $this->rules, $this->implicitAttributes); }, $v, $v)();
$GLOBALS['magic'] = []; $v->addRules([]);
if ($GLOBALS['magic'] !== ['get:data', 'get:data', 'get:implicitAttributes']) { throw new RuntimeException('Native magic effects changed.'); }
echo 'PASS';
MAGIC);
    $process = proc_open([PHP_BINARY, $root.'/magic.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $output !== 'PASS' || $error !== '') {
        throw new RuntimeException('Magic SDK decline regression: '.$output.$error);
    }
    // A destructor supplied by an auxiliary Collection trait is observable allocation state.
    $trait = new ReflectionClass(Macroable::class);
    $traitLines = file($trait->getFileName());
    array_splice($traitLines, $trait->getEndLine() - 1, 0, ['public function __destruct() { $GLOBALS["destructEffects"][] = "collection"; }'."\n"]);
    Filesystem::write($root.'/Macroable.php', implode('', $traitLines));
    Filesystem::write($root.'/lifecycle.php', '<?php require '.var_export($root.'/Macroable.php', true).'; require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'LIFECYCLE'
if (Elide\Compiler\ValidationWildcardRecipe::supported()) { throw new RuntimeException('Collection destructor must decline allocation elision.'); }
$factory = new Illuminate\Validation\Factory(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en'));
$factory->make(['a' => [['n' => 1]]], ['a.*.n' => 'integer']);
if (($GLOBALS['destructEffects'] ?? []) === []) { throw new RuntimeException('Lifecycle substitution did not activate.'); }
echo 'PASS';
LIFECYCLE);
    $process = proc_open([PHP_BINARY, $root.'/lifecycle.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $output !== 'PASS' || $error !== '') {
        throw new RuntimeException('Collection lifecycle regression: '.$output.$error);
    }
    foreach (['ordinary', 'marker'] as $variant) {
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
            throw new RuntimeException('Wildcard differential mismatch: '.$variant);
        }
    }
    echo "PASS: live wildcard rules/data, order/overlap, implicit attributes, multi-wildcards, missing/array/ref/object fallbacks and helper effects.\n";
} finally {
    Filesystem::remove($root);
}
