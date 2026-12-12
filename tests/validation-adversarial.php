<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\ValidatorCompiler;
use Elide\Support\Filesystem;

/** Bound child execution and preserve the last synthetic case if PHP stalls. */
function adversarialChild(array $command, string $root, string $label, float $timeout = 30.0): string
{
    file_put_contents($root.'/progress.log', 'child starting');
    echo 'RUN: adversarial child '.$label."\n";
    $process = proc_open($command, [1 => ['file', $root.'/child-stdout.log', 'w'], 2 => ['file', $root.'/child-stderr.log', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Could not start adversarial child '.$label);
    }
    $deadline = hrtime(true) + $timeout * 1e9;
    while (true) {
        $status = proc_get_status($process);
        if (! $status['running']) {
            $exit = $status['exitcode'];
            proc_close($process);
            break;
        }
        if (hrtime(true) >= $deadline) {
            proc_terminate($process);
            usleep(100000);
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
            throw new RuntimeException($label.' adversarial child timed out after '.$timeout.'s; last progress: '.file_get_contents($root.'/progress.log').'; stderr: '.substr(file_get_contents($root.'/child-stderr.log'), -4096));
        }
        usleep(20000);
    }
    $error = file_get_contents($root.'/child-stderr.log');
    $output = file_get_contents($root.'/child-stdout.log');
    if ($exit !== 0 || $error !== '') {
        throw new RuntimeException($label.' adversarial child failed: '.$error.'; last progress: '.file_get_contents($root.'/progress.log'));
    }

    return $output;
}

$root = sys_get_temp_dir().'/elide-validation-adversarial-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    if (in_array('--timeout-probe', $argv, true)) {
        try {
            adversarialChild([PHP_BINARY, '-r', 'file_put_contents($argv[1], "injected sleeping case"); usleep(5000000);', $root.'/progress.log'], $root, 'timeout-probe', 0.2);
            throw new RuntimeException('Injected child did not time out.');
        } catch (RuntimeException $error) {
            if (! str_contains($error->getMessage(), 'timed out') || ! str_contains($error->getMessage(), 'injected sleeping case')) {
                throw $error;
            }
            echo "PASS: bounded child timeout reports mode and last progress.\n";
        }

        return;
    }
    $result = (new ValidatorCompiler)->compile($root, true);
    foreach ($result['files'] as $file => $source) {
        Filesystem::write($root.'/'.$file, $source);
    }
    Filesystem::write($root.'/map.php', '<?php return '.var_export($result['map'], true).';');
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[1] === 'compiled') { \Elide\Runtime\FrameworkOverlay::install(require __DIR__.'/map.php', __DIR__); }
$runtimeWarnings = [];
set_error_handler(static function ($severity, $message) use (&$runtimeWarnings) {
    // PHP 8.5 warns when native Laravel stringifies the intentional NAN fixture.
    // Compare this native diagnostic rather than suppressing or dropping the case.
    if (PHP_VERSION_ID >= 80500 && $severity === E_WARNING && $message === 'unexpected NAN value was coerced to string') {
        $runtimeWarnings[] = [$severity, $message];
        return true;
    }
    return false;
});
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
file_put_contents(__DIR__.'/progress.log', 'bootstrap complete');
if (($argv[2] ?? '') === 'support-helper') {
    file_put_contents(__DIR__.'/progress.log', 'support-helper');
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
        $progress = var_export(['index' => $index, 'stop' => $stop, 'data' => $data, 'rules' => $rules], true);
        file_put_contents(__DIR__.'/progress.log', 'construct '.$progress);
        $validator = new \Illuminate\Validation\Validator($translator, $data, $rules);
        $validator->stopOnFirstFailure($stop);
        $afterStates = [];
        $validator->after(function ($v) use (&$afterStates) { $afterStates[] = state($v); });
        $entry = [];
        try {
            file_put_contents(__DIR__.'/progress.log', 'first passes '.$progress);
            $entry[] = $validator->passes();
            $entry[] = state($validator);
            file_put_contents(__DIR__.'/progress.log', 'second passes '.$progress);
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
    file_put_contents(__DIR__.'/progress.log', 'callback '.$mode);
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
if ($argv[1] === 'compiled' && ! method_exists(\Illuminate\Validation\Validator::class, '__elide_builtinSuccess')) { throw new RuntimeException('Success path was not generated.'); }
$output['runtime_warnings'] = $runtimeWarnings;
echo base64_encode(serialize($output));
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $outputs[$mode] = adversarialChild([PHP_BINARY, $root.'/run.php', $mode], $root, $mode);
    }
    $helperOutputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $helperOutputs[$mode] = adversarialChild([PHP_BINARY, $root.'/run.php', $mode, 'support-helper'], $root, $mode.' support-helper');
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
