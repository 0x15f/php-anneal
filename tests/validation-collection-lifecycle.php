<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\ValidationRuleParserCompiler;
use Elide\Compiler\ValidationSetupRecipe;
use Elide\Runtime\FrameworkOverlay;
use Elide\Support\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Traits\Macroable;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;
use PhpParser\PrettyPrinter\Standard;

if (isset($argv[1])) {
    $root = $argv[2];
    require $root.'/Macroable.php';
    if (is_file($root.'/Collection.php')) {
        require $root.'/Collection.php';
    }
    if ($argv[1] === '--compile') {
        $validator = new ReflectionClass(Validator::class);
        $lines = file($validator->getFileName());
        if (ValidationSetupRecipe::supported()) {
            $method = $validator->getMethod('setRules');
            array_splice($lines, $method->getStartLine() + 1, 0, [(new Standard)->prettyPrint(ValidationSetupRecipe::prefix($root)->stmts)."\n"]);
        }
        Filesystem::write($root.'/Validator.php', implode('', $lines));
        $parser = (new ValidationRuleParserCompiler)->compile($root, true);
        foreach ($parser['files'] as $file => $source) {
            Filesystem::write($root.'/'.$file, $source);
        }
        Filesystem::write($root.'/map.php', '<?php return '.var_export($parser['map'], true).';');
        exit;
    }
    if ($argv[1] === '--compiled') {
        FrameworkOverlay::install(require $root.'/map.php', $root);
        require $root.'/Validator.php';
    } elseif ($argv[1] === '--helper-compiled') {
        // Setup runs without the stock-helper contract; leave the parser native.
        require $root.'/Validator.php';
    }
    class_exists(Collection::class);
    if (str_starts_with($argv[1], '--helper-')) {
        $GLOBALS['collectionDestructs'] = 0;
        eval('namespace Illuminate\\Support\\Traits; function is_array($value) { $GLOBALS["collectionDestructs"]++; return \\is_array($value); } function is_null($value) { $GLOBALS["collectionDestructs"]++; return \\is_null($value); } function is_scalar($value) { $GLOBALS["collectionDestructs"]++; return \\is_scalar($value); }');
        eval('namespace Illuminate\\Support; function is_array($value) { $GLOBALS["collectionDestructs"]++; return \\is_array($value); }');
    }
    $translator = new Translator(new ArrayLoader, 'en');
    $validator = new Validator($translator, ['name' => 'value'], []);
    $GLOBALS['collectionDestructs'] = 0;
    $validator->setRules(['name' => 'required|string']);
    $setup = [$validator->getRules(), $GLOBALS['collectionDestructs']];
    $GLOBALS['collectionDestructs'] = 0;
    $rules = ValidationRuleParser::filterConditionalRules(['name' => 'required|string']);
    echo json_encode([$setup, [$rules, $GLOBALS['collectionDestructs']]], JSON_THROW_ON_ERROR);
    exit;
}

function lifecycleRun(string $mode, string $root): string
{
    $process = proc_open([PHP_BINARY, __FILE__, $mode, $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $error !== '') {
        throw new RuntimeException('Collection lifecycle child failed: '.$output.$error);
    }

    return $output;
}

$root = sys_get_temp_dir().'/elide-collection-lifecycle-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $macro = new ReflectionClass(Macroable::class);
    $source = file_get_contents($macro->getFileName());
    $source = preg_replace('/trait Macroable\s*\{/', 'trait Macroable { public function __destruct() { $GLOBALS["collectionDestructs"] = ($GLOBALS["collectionDestructs"] ?? 0) + 1; }', $source, 1);
    Filesystem::write($root.'/Macroable.php', $source);
    lifecycleRun('--compile', $root);
    $native = json_decode(lifecycleRun('--native', $root), true, flags: JSON_THROW_ON_ERROR);
    $compiled = json_decode(lifecycleRun('--compiled', $root), true, flags: JSON_THROW_ON_ERROR);
    if ($native[0][1] === 0 || $native[1][1] === 0) {
        throw new RuntimeException('The synthetic Collection destructor was not observed.');
    }
    if ($native !== $compiled) {
        throw new RuntimeException('Collection destructor effects changed: '.json_encode(['native' => $native, 'compiled' => $compiled], JSON_THROW_ON_ERROR));
    }
    // A runtime identity proof alone also accepts a modified constructor at compile time.
    Filesystem::write($root.'/Macroable.php', file_get_contents($macro->getFileName()));
    $collection = new ReflectionClass(Collection::class);
    $constructor = file_get_contents($collection->getFileName());
    $constructor = preg_replace('/public function __construct\(\$items = \[\]\)\s*\{/', 'public function __construct($items = []) { $GLOBALS["collectionDestructs"] = ($GLOBALS["collectionDestructs"] ?? 0) + 1;', $constructor, 1, $changes);
    if ($changes !== 1) {
        throw new RuntimeException('Synthetic constructor mutation was not applied.');
    }
    Filesystem::write($root.'/Collection.php', $constructor);
    lifecycleRun('--compile', $root);
    $native = json_decode(lifecycleRun('--native', $root), true, flags: JSON_THROW_ON_ERROR);
    $compiled = json_decode(lifecycleRun('--compiled', $root), true, flags: JSON_THROW_ON_ERROR);
    if ($native[0][1] === 0 || $native[1][1] === 0 || $native !== $compiled) {
        throw new RuntimeException('Collection constructor effects changed.');
    }
    unlink($root.'/Collection.php');
    lifecycleRun('--compile', $root);
    $native = json_decode(lifecycleRun('--helper-native', $root), true, flags: JSON_THROW_ON_ERROR);
    $compiled = json_decode(lifecycleRun('--helper-compiled', $root), true, flags: JSON_THROW_ON_ERROR);
    if ($native[0][1] === 0 || $native !== $compiled) {
        throw new RuntimeException('Ordinary setup elided late Collection helper effects: '.json_encode([$native, $compiled], JSON_THROW_ON_ERROR));
    }
    echo "PASS: Collection destructor/constructor effects and late ordinary-mode setup helper effects.\n";
} finally {
    Filesystem::remove($root);
}
