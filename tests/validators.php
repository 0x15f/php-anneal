<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;
use Illuminate\Validation\Validator;

function validationChild(string $script, string $mode, bool $ignore = false): array
{
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', '-d', 'zend.exception_ignore_args='.($ignore ? '1' : '0'), $script, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

$stock = in_array('--stock-helpers', $argv, true);
$root = sys_get_temp_dir().'/anneal-validators-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Rules.php', <<<'SOURCE'
<?php
namespace ValidationFixture;
class CustomValidator extends \Illuminate\Validation\Validator {
    public bool $stringsPass = false;
    public function validateString($attribute, $value) { $GLOBALS['log'][] = ['string', $attribute, $value, func_num_args(), func_get_arg(3) === $this]; return $this->stringsPass || parent::validateString($attribute, $value); }
    public function __call($method, $parameters) { $GLOBALS['log'][] = ['extension', $method, $parameters[0]]; return parent::__call($method, $parameters); }
}
class FailureValidator extends \Illuminate\Validation\Validator { public function validateString($attribute, $value) { throw new \RuntimeException('rule-failure'); } }
class Aware implements \Illuminate\Contracts\Validation\ValidationRule, \Illuminate\Contracts\Validation\DataAwareRule, \Illuminate\Contracts\Validation\ValidatorAwareRule {
    private array $data = []; private $validator;
    public function __construct() { $GLOBALS['log'][] = 'aware-ctor'; }
    public function setData(array $data) { $this->data = $data; $GLOBALS['log'][] = ['data', $data['expected']]; return $this; }
    public function setValidator(\Illuminate\Validation\Validator $validator) { $this->validator = $validator; $GLOBALS['log'][] = ['validator', $validator->getData()['expected']]; return $this; }
    public function validate(string $attribute, mixed $value, \Closure $fail): void { $GLOBALS['log'][] = ['aware', $attribute, $value]; if ($value !== $this->data['expected']) { $fail('aware mismatch'); } }
}
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'ValidationFixture\\\\\')) { require_once __DIR__.\'/../app/Rules.php\'; } });');
    $config = new Configuration($root, passes: ['validators'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $compiled = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === 'validators' && $entry->status === 'compiled');
    $source = file_get_contents($root.'/.anneal/framework/Validator.php');
    if (count($compiled) !== 1 || isset($GLOBALS['log']) || ! str_contains($source, "'validateRequired' => \$this->validateRequired(") || ! str_contains($source, 'default => $this->{$method}(')) {
        throw new RuntimeException('Literal validation targets were not compiled without constructors.');
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] !== 'native';
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; }
$loader = new \Illuminate\Translation\ArrayLoader;
$loader->addMessages('en', 'validation', ['required' => ':attribute required', 'string' => ':attribute string', 'integer' => ':attribute integer', 'min' => ['string' => ':attribute minimum :min', 'numeric' => ':attribute minimum :min']]);
$translator = new \Illuminate\Translation\Translator($loader, 'en');
$factory = new \Illuminate\Validation\Factory($translator, new \Illuminate\Container\Container);
$GLOBALS['log'] = [];
function report($validator) {
    $valid = $validator->passes();
    $data = null;
    try { $data = $validator->validated(); }
    catch (\Illuminate\Validation\ValidationException $exception) { $data = ['exception', $exception->status, $exception->errorBag, $exception->errors()]; }
    return [$valid, $validator->errors()->toArray(), $validator->failed(), $data];
}
$rules = [
    'name' => 'bail|required|string|min:2|max:12', 'age' => 'nullable|integer|between:18,90', 'active' => 'boolean',
    'password' => 'required|confirmed', 'password_confirmation' => 'required', 'tags' => 'array', 'tags.*' => 'string|distinct',
    'items' => 'array', 'items.*.sku' => 'required|string', 'items.*.quantity' => 'required|integer|min:1', 'items.*.confirm' => 'same:items.*.sku',
    'start' => 'date_format:Y-m-d', 'end' => 'date_format:Y-m-d|after_or_equal:start', 'secret' => 'exclude_if:active,false|required|string',
    'choice' => ['in:"one,two",three'], 'pattern' => ['regex:/^a:b$/'], 'meta\.key' => 'present|string',
];
$good = ['name' => 'Example', 'age' => 25, 'active' => false, 'password' => 'pass', 'password_confirmation' => 'pass', 'tags' => ['one','two'], 'items' => [['sku' => 'a', 'quantity' => 1, 'confirm' => 'a']], 'start' => '2025-01-01', 'end' => '2025-01-02', 'choice' => 'one,two', 'pattern' => 'a:b', 'meta.key' => 'value'];
$bad = ['name' => 5, 'age' => 12, 'active' => true, 'password' => 'pass', 'password_confirmation' => 'other', 'tags' => ['same','same'], 'items' => [['quantity' => 0, 'confirm' => 'x']], 'start' => 'invalid', 'end' => '2024-01-01', 'choice' => 'invalid', 'pattern' => 'bad', 'meta.key' => null];
$results = [];
foreach ([$good, $bad, []] as $data) { $results[] = report($factory->make($data, $rules)); }
if ($results[0][0] !== true || $results[1][0] !== false || $results[2][0] !== false) { throw new RuntimeException('Validation control inputs did not exercise success and failure.'); }
$validator = $factory->make($bad, $rules)->stopOnFirstFailure();
$results[] = report($validator);
$validator->setData($good); $validator->setRules($rules); $results[] = report($validator);
$validator = $factory->make(['kind' => 'full', 'count' => 2], ['kind' => 'string']);
$validator->sometimes('count', 'integer|min:3', fn ($data) => $data->kind === 'full');
$validator->after(function ($validator) { $GLOBALS['log'][] = 'after'; $validator->errors()->add('after', 'after failure'); });
$results[] = report($validator);
$factory->extend('live', function ($attribute, $value, $parameters, $validator) { $GLOBALS['log'][] = ['first-live', $value]; $validator->addExtension('live', function ($attribute, $value) { $GLOBALS['log'][] = ['second-live', $value]; return false; }); return true; }, 'live mismatch');
$factory->extendImplicit('present_live', function ($attribute, $value) { $GLOBALS['log'][] = ['implicit', $attribute, $value]; return false; }, 'implicit mismatch');
$factory->extendDependent('equals_live', function ($attribute, $value, $parameters, $validator) { $GLOBALS['log'][] = ['dependent', $parameters]; return $value === $validator->getValue($parameters[0]); }, 'dependent mismatch');
$factory->resolver(fn ($translator, $data, $rules, $messages, $attributes) => new ValidationFixture\CustomValidator($translator, $data, $rules, $messages, $attributes));
$validator = $factory->make(['first' => 'a', 'second' => 'b', 'items' => [['a' => 'x', 'b' => 'y']], 'str' => 1], ['first' => 'live', 'second' => 'live', 'absent' => 'present_live', 'items.*.b' => 'equals_live:items.*.a', 'str' => 'string']);
$results[] = report($validator);
$validator->stringsPass = true; $results[] = report($validator);
$aware = new ValidationFixture\Aware;
foreach (['first', 'second'] as $expected) {
    $validator = $factory->make(['value' => 'first', 'expected' => $expected], ['value' => [$aware, function ($attribute, $value, $fail) { $GLOBALS['log'][] = ['closure', $attribute, $value]; $fail('closure mismatch'); }]]);
    $results[] = report($validator);
}
$validator = $factory->make(['value' => 1], ['value' => 'unknown_rule']);
try { $validator->passes(); throw new RuntimeException('Missing extension did not fail.'); }
catch (\BadMethodCallException $error) { $results[] = $error->getMessage(); }
$failed = new ValidationFixture\FailureValidator($translator, ['value' => 'a'], ['value' => 'string']);
$weak = WeakReference::create($failed);
try { $failed->passes(); }
catch (RuntimeException $retained) { if ($retained->getMessage() !== 'rule-failure') { throw $retained; } }
unset($failed); gc_collect_cycles(); $results[] = $weak->get() !== null;
if ($compiled) {
    if ((new ReflectionClass(\Illuminate\Validation\Validator::class))->getFileName() !== __DIR__.'/.anneal/framework/Validator.php') { throw new RuntimeException('Validator SDK overlay did not activate.'); }
    \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal');
}
if ($argv[1] === 'helper') {
    eval('namespace Illuminate\\Validation; function is_array($value) { return \\is_array($value); }');
    try { $factory->make(['value' => 1], ['value' => 'integer']); throw new RuntimeException('Late validator helper substitution was accepted.'); }
    catch (LogicException $error) { if ($error->getMessage() !== 'Framework overlays require stock helper namespaces.') { throw $error; } }
    echo 'helper'; exit;
}
echo json_encode([$results, $GLOBALS['log']], JSON_THROW_ON_ERROR);
SOURCE);
    foreach ([false, true] as $ignore) {
        [$nativeCode, $native, $nativeError] = validationChild($root.'/run.php', 'native', $ignore);
        [$code, $actual, $error] = validationChild($root.'/run.php', 'compiled', $ignore);
        if ($nativeCode !== 0 || $code !== 0 || $native !== $actual || $nativeError !== '' || $error !== '') {
            throw new RuntimeException('Validator parity failed: '.$nativeError.$error.' native='.$native.' compiled='.$actual);
        }
    }
    if (! $stock) {
        [$code, $actual, $error] = validationChild($root.'/run.php', 'helper');
        if ($code !== 0 || $actual !== 'helper' || $error !== '') {
            throw new RuntimeException('Validator helper contract failed: '.$actual.$error);
        }
    }
    $sdkSource = file_get_contents((new ReflectionClass(Validator::class))->getFileName());
    $unpacked = str_replace('$this->$method($attribute, $value, $parameters, $this)', '$this->$method(...[$attribute, $value, $parameters, $this])', $sdkSource, $sites);
    if ($sites !== 1) {
        throw new RuntimeException('SDK dispatch fixture requires one native call.');
    }
    foreach (['unpack' => $unpacked, 'unsupported' => str_replace('$method', '$dispatchMethod', $sdkSource), 'arguments' => str_replace('$this->$method($attribute, $value, $parameters, $this)', '$this->$method($attribute, $value, $parameters, $this->getData())', $sdkSource)] as $variant => $contents) {
        Filesystem::write($root.'/sdk-'.$variant.'.php', $contents);
        Filesystem::write($root.'/sdk-run.php', '<?php $variant = '.var_export($variant, true).'; $stock = '.var_export($stock, true).';'.<<<'SOURCE'
require __DIR__.'/vendor/autoload.php';
spl_autoload_register(static function ($class) use ($variant) { if ($class === 'Illuminate\\Validation\\Validator') { require __DIR__.'/sdk-'.$variant.'.php'; } }, true, true);
if ($argv[1] === 'compile') {
    $config = new \Anneal\Configuration(__DIR__, output: '.sdk-'.$variant, passes: ['validators'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
    \Anneal\Project::load($config, false);
    $manifest = (new \Anneal\Compiler\Compiler)->run($config);
    $status = $variant === 'unpack' ? 'compiled' : 'fallback';
    $diagnostics = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === 'validators' && $entry->status === $status);
    if (count($diagnostics) !== 1 || is_file(__DIR__.'/.sdk-'.$variant.'/framework/Validator.php') !== ($variant === 'unpack')) { throw new RuntimeException('Unsupported SDK layout was not handled explicitly.'); }
    echo 'compile'; exit;
}
if ($argv[1] === 'compiled') { require __DIR__.'/.sdk-'.$variant.'/autoload.php'; }
$translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader, 'en');
$validator = new \Illuminate\Validation\Validator($translator, ['name' => 'Example', 'age' => 20], ['name' => 'required|string|min:2', 'age' => 'integer']);
echo json_encode([$validator->passes(), $validator->validated()], JSON_THROW_ON_ERROR);
SOURCE);
        [$code, $actual, $error] = validationChild($root.'/sdk-run.php', 'compile');
        if ($code !== 0 || $actual !== 'compile' || $error !== '') {
            throw new RuntimeException('SDK rule dispatch compile failed: '.$actual.$error);
        }
        if ($variant === 'unpack') {
            [$nativeCode, $native, $nativeError] = validationChild($root.'/sdk-run.php', 'native');
            [$code, $actual, $error] = validationChild($root.'/sdk-run.php', 'compiled');
            if ($nativeCode !== 0 || $code !== 0 || $native !== $actual || $nativeError !== '' || $error !== '') {
                throw new RuntimeException('SDK unpacked argument parity failed: '.$nativeError.$error.' native='.$native.' compiled='.$actual);
            }
        }
    }
    echo "PASS: validation success/failures/messages/output, wildcards/dependent rules, live data/extensions, implicit/custom/closure rules, subclass overrides, callbacks and retained exceptions.\n";
} finally {
    Filesystem::remove($root);
}
