<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\ValidationPlaceholderRecipe;
use Elide\Support\Filesystem;
use Illuminate\Validation\Validator;
use PhpParser\PrettyPrinter\Standard;

if (! ValidationPlaceholderRecipe::supported()) {
    echo "SKIP: placeholder source protocol unsupported.\n";
    exit;
}
$root = sys_get_temp_dir().'/elide-placeholders-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $class = new ReflectionClass(Validator::class);
    $method = $class->getMethod('replacePlaceholders');
    $lines = file($class->getFileName());
    $printer = new Standard;
    array_splice($lines, $class->getEndLine() - 1, 0, [$printer->prettyPrint([ValidationPlaceholderRecipe::helper()])."\n"]);
    array_splice($lines, $method->getStartLine() + 1, 0, [$printer->prettyPrint(ValidationPlaceholderRecipe::prefix()->stmts)."\n"]);
    Filesystem::write($root.'/Validator.php', implode('', $lines));
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[1] === 'compiled') { require __DIR__.'/Validator.php'; }
$t = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
$v = new Illuminate\Validation\Validator($t, [], []);
$hash = new ReflectionProperty($v, 'placeholderHash');
$hash->setValue(null, 'HASH');
$run = Closure::bind(function ($data) { return $this->replacePlaceholders($data); }, $v, Illuminate\Validation\Validator::class);
$GLOBALS['effects'] = [];
$out = [];
$request = new class extends Illuminate\Foundation\Http\FormRequest {
    public function rules(): array { return ['name' => 'required|string|min:2|max:30', 'items' => 'required|array', 'items.*.count' => 'required|integer|min:1']; }
};
$request->setValidator((new Illuminate\Validation\Factory($t))->make(['name' => 'Example', 'items' => [['count' => 1], ['count' => 2], ['count' => 3]]], $request->rules()));
$out[] = [$request->validated('name'), $request->validated('items')];
foreach ([
    [],
    ['name' => 'Example', 'items' => [['count' => 1], ['count' => 2], ['count' => 3]]],
    ['a__dot__HASHb' => 1, 'a.b' => 2, 'star__asterisk__HASH' => ['__dot__HASH' => 3]],
    ['0' => 'zero', '01' => 'leading', '-2' => ['1' => 4], '' => 5],
    ['__dot__OTHER' => ['__asterisk__HASH' => null]],
] as $data) { $out[] = $run($data); }
$shared = ['a__dot__HASHb' => 3];
$data = ['first' => &$shared, 'second' => &$shared];
$result = $run($data); $result['first']['a.b'] = 9;
$out[] = [$result, $data, $shared];
// Static placeholder state remains live; stringification warnings/effects remain native.
foreach ([null, 7, new class { public function __toString() { $GLOBALS['effects'][] = 'hash'; return 'HASH'; } }] as $value) {
    $hash->setValue(null, $value);
    $out[] = $run(['a__dot__HASHb' => ['x__asterisk__HASH' => 4]]);
}
$hash->setValue(null, 'HASH');
$warnings = [];
set_error_handler(static function ($severity, $message) use (&$warnings) { $warnings[] = [$severity, $message]; return true; });
$out[] = $run(null); $out[] = $run(7);
restore_error_handler();
$out[] = $warnings;
class PlaceholderOverride extends Illuminate\Validation\Validator {
    protected function replacePlaceholderInString(string $value) { $GLOBALS['effects'][] = ['override', $value]; return parent::replacePlaceholderInString($value); }
}
$sub = new PlaceholderOverride($t, [], []);
$subRun = Closure::bind(function ($data) { return $this->replacePlaceholders($data); }, $sub, Illuminate\Validation\Validator::class);
$out[] = $subRun(['a__dot__HASHb' => ['x' => 1]]);
// A late namespace helper can mutate the live hash during recursion.
eval('namespace Illuminate\\Validation; function str_replace($search, $replace, $subject) { $GLOBALS["effects"][] = ["replace", $subject]; (new \\ReflectionProperty(Validator::class, "placeholderHash"))->setValue(null, "NEW"); return \\str_replace($search, $replace, $subject); } function is_array($value) { $GLOBALS["effects"][] = "array"; return \\is_array($value); }');
$out[] = $run(['first__dot__HASH' => ['nested__dot__NEW' => 1], 'last__asterisk__NEW' => 2]);
$out[] = $GLOBALS['effects'];
echo json_encode($out, JSON_THROW_ON_ERROR);
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '') {
            throw new RuntimeException($mode.': '.$error);
        }
    }
    if ($outputs['native'] !== $outputs['compiled']) {
        throw new RuntimeException('Placeholder differential mismatch.');
    }
    echo "PASS: live placeholder hash, recursive copies, key coercion/collisions/order, references, native warnings, subclasses and late helper effects.\n";
} finally {
    Filesystem::remove($root);
}
