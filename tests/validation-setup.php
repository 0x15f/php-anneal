<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Compiler\ValidationSetupRecipe;
use Elide\Compiler\ValidationSuccessRecipe;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;

$root = sys_get_temp_dir().'/elide-validation-setup-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    mkdir($root.'/app');
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    $config = new Configuration($root, passes: ['validators']);
    Project::load($config, false);
    (new Compiler)->run($config);
    $supported = ValidationSuccessRecipe::supported() && ValidationSetupRecipe::supported();
    if (str_contains(file_get_contents($root.'/.elide/framework/Validator.php'), '$__elide_plain') !== $supported) {
        throw new RuntimeException('Plain rule setup activation disagrees with SDK proofs.');
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'compiled') { require __DIR__.'/.elide/autoload.php'; }
$translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
$factory = new Illuminate\Validation\Factory($translator);
$GLOBALS['setupEffects'] = [];
class ArrayableRules implements Illuminate\Contracts\Support\Arrayable {
    public function toArray() { $GLOBALS['setupEffects'][] = 'arrayable'; return ['required', 'string', 'min:2']; }
}
class EncodingValidator extends Illuminate\Validation\Validator {
    protected static function encodeAttributeWithPlaceholder(string $attribute) { $GLOBALS['setupEffects'][] = ['encode', $attribute]; return parent::encodeAttributeWithPlaceholder($attribute); }
}
function reportSetup($v) {
    try { $ok = $v->passes(); $error = null; } catch (Throwable $e) { $ok = null; $error = [get_class($e), $e->getMessage()]; }
    return [$ok, $error, $v->errors()->toArray(), $v->getRules(), $v->getData()];
}
$out = [];
foreach ([
    ['name' => 'required|string|min:2|max:9'],
    ['name' => [7 => 'required', 11 => 'string', 20 => 'max:9']],
    ['name' => new ArrayableRules],
    ['name' => [new class implements Illuminate\Contracts\Validation\ValidationRule { public function validate(string $attribute, mixed $value, Closure $fail): void {} }]],
    ['literal\\.key' => ['required', 'string']],
    [],
] as $rules) {
    $v = $factory->make(['name' => 'valid', 'literal.key' => 'value'], $rules);
    $out[] = reportSetup($v);
    $v->setRules(['name' => 'required|integer|min:1']);
    $v->setData(['name' => 7]);
    $out[] = reportSetup($v);
}
$out[] = reportSetup(new EncodingValidator($translator, ['name' => 'valid'], ['name' => ['required', 'string']]));
$out[] = $GLOBALS['setupEffects'];
// The elided Collection constructor must remain observable through its trait namespace.
eval('namespace Illuminate\\Support\\Traits; function is_scalar($value) { $GLOBALS["setupEffects"][] = "trait-helper"; return \\is_scalar($value); }');
$GLOBALS['setupEffects'] = [];
$out[] = reportSetup($factory->make(['name' => 'valid'], ['name' => ['required', 'string', 'min:2']]));
$out[] = $GLOBALS['setupEffects'];
$hash = (new ReflectionProperty(Illuminate\Validation\Validator::class, 'placeholderHash'))->getValue();
$json = json_encode($out, JSON_THROW_ON_ERROR);
echo str_replace(['__dot__'.$hash, '__asterisk__'.$hash], ['__dot__HASH', '__asterisk__HASH'], $json);
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $errorPath = $root.'/'.$mode.'.stderr';
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['file', $errorPath, 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        $error = file_get_contents($errorPath);
        if ($code !== 0 || $error !== '') {
            throw new RuntimeException($mode.': '.$error);
        }
    }
    if ($outputs['native'] !== $outputs['compiled']) {
        throw new RuntimeException('Fresh-process rule setup differential mismatch.');
    }
    echo "PASS: live plain rule setup, Arrayable/custom rule fallback, virtual encoding, escaped keys, changed rules/data and Collection trait helper effects.\n";
} finally {
    Filesystem::remove($root);
}
