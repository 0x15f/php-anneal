<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\GeneratedSyntax;
use Elide\Compiler\ValidationSuccessRecipe;
use Elide\Support\Filesystem;
use Illuminate\Validation\Validator;
use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;

if (! ValidationSuccessRecipe::supported()) {
    echo "SKIP: success helper protocol unsupported.\n";
    exit;
}
$root = sys_get_temp_dir().'/elide-helper-names-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $class = new ReflectionClass(Validator::class);
    $passes = $class->getMethod('passes');
    $printer = new Standard;
    foreach (['upper', 'lower'] as $variant) {
        $method = ValidationSuccessRecipe::method($root);
        $names = [];
        foreach ($method->stmts as $statement) {
            if (! $statement instanceof Node\Stmt\Foreach_ || ! $statement->expr instanceof Node\Expr\Array_ || ! $statement->valueVar instanceof Node\Expr\Variable || $statement->valueVar->name !== 'helper') {
                continue;
            }
            foreach ($statement->expr->items as $item) {
                $emitted = $item->value->value;
                if ($emitted !== strtolower($emitted)) {
                    throw new RuntimeException('Production helper names were not folded to lowercase.');
                }
                if ($variant === 'upper') {
                    $parts = explode('\\', $emitted);
                    $function = array_pop($parts);
                    $item->value->value = implode('\\', array_map(ucfirst(...), $parts)).'\\'.$function;
                }
                $names[] = strtolower($item->value->value);
            }
        }
        // Pin the reviewed ordered inventory, including its first and last checks.
        if (count($names) !== 37 || hash('sha256', implode("\n", $names)) !== 'f41350f988b53515718ef9663df6f35db45d2936589383a81ed54c727a31f8a0') {
            throw new RuntimeException('Ordered helper inventory changed.');
        }
        $lines = file($class->getFileName());
        array_splice($lines, $class->getEndLine() - 1, 0, [$printer->prettyPrint([$method])."\n"]);
        $prefix = GeneratedSyntax::method('public function guard() { if ($this->__elide_builtinSuccess()) { foreach ($this->after as $after) { $after(); } return $this->messages->isEmpty(); } }');
        array_splice($lines, $passes->getStartLine() + 1, 0, [$printer->prettyPrint($prefix->stmts)."\n"]);
        Filesystem::write($root.'/'.$variant.'.php', implode('', $lines));
    }
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[1] !== 'native') { require __DIR__.'/'.$argv[1].'.php'; }
$factory = new Illuminate\Validation\Factory(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en'));
$make = static fn () => $factory->make(['name' => 'Example', 'items' => [['count' => 1], ['count' => 2], ['count' => 3]]], ['name' => 'required|string|min:2|max:30', 'items' => 'required|array', 'items.*.count' => 'required|integer|min:1']);
$warm = $make(); $warm->passes(); $v = $make(); $v->passes();
if ($argv[1] !== 'native' && ((new ReflectionMethod($v, '__elide_builtinSuccess'))->getStaticVariables()['__elide_sdk'] ?? null) !== true) { throw new RuntimeException('Warm success source guards did not activate.'); }
$GLOBALS['effects'] = [];
// Define the first/last helper AFTER successful warmup, using mixed-case namespaces.
if ($argv[2] === 'early') { eval('namespace iLLuminate\\vALidation\\cONcerns; function is_numeric($value) { $GLOBALS["effects"][] = "early"; return \\is_numeric($value); }'); }
if ($argv[2] === 'late') { eval('namespace iLLuminate\\vALidation; function strtolower($value) { $GLOBALS["effects"][] = "late"; return \\strtolower($value); }'); }
$v = $make();
echo json_encode([$v->passes(), $v->validated(), $GLOBALS['effects']], JSON_THROW_ON_ERROR);
SOURCE);
    foreach (['none', 'early', 'late'] as $position) {
        $outputs = [];
        foreach (['native', 'upper', 'lower'] as $variant) {
            $process = proc_open([PHP_BINARY, $root.'/run.php', $variant, $position], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[$variant] = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') {
                throw new RuntimeException($variant.'/'.$position.': '.$error);
            }
        }
        if (count(array_unique($outputs)) !== 1) {
            throw new RuntimeException('Helper case/order fallback differential mismatch.');
        }
    }
    echo "PASS: exact ordered 37 helper names, case-insensitive identity and first/last late namespace overrides preserve native validation.\n";
} finally {
    Filesystem::remove($root);
}
