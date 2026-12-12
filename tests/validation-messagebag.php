<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\GeneratedSyntax;
use Elide\Compiler\ValidationSuccessRecipe;
use Elide\Support\Filesystem;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Validator;
use PhpParser\PrettyPrinter\Standard;

if (! ValidationSuccessRecipe::supported()) {
    echo "SKIP: success protocol unsupported.\n";
    exit;
}
$root = sys_get_temp_dir().'/elide-messagebag-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $class = new ReflectionClass(Validator::class);
    $passes = $class->getMethod('passes');
    $lines = file($class->getFileName());
    $printer = new Standard;
    array_splice($lines, $class->getEndLine() - 1, 0, [$printer->prettyPrint([ValidationSuccessRecipe::method($root)])."\n"]);
    $prefix = GeneratedSyntax::method('public function guard() { if ($this->__elide_builtinSuccess()) { foreach ($this->after as $after) { $after(); } return $this->messages->isEmpty(); } }');
    array_splice($lines, $passes->getStartLine() + 1, 0, [$printer->prettyPrint($prefix->stmts)."\n"]);
    Filesystem::write($root.'/Validator.php', implode('', $lines));
    $bagClass = new ReflectionClass(MessageBag::class);
    $bagSource = file_get_contents($bagClass->getFileName());
    $ctor = str_replace('public function __construct(array $messages = [])'."\n    {", 'public function __construct(array $messages = [])'."\n    {\n        \$GLOBALS['bagEffects'][] = 'ctor'; if (isset(\$GLOBALS['bagVictim'])) { \$GLOBALS['bagVictim']->setData([]); }", $bagSource, $changed);
    if ($changed !== 1) {
        throw new RuntimeException('Constructor substitution failed.');
    }
    Filesystem::write($root.'/ctor.php', $ctor);
    $destructor = file($bagClass->getFileName());
    array_splice($destructor, $bagClass->getEndLine() - 1, 0, ['public function __destruct() { $GLOBALS["bagEffects"][] = "destructor"; }'."\n"]);
    Filesystem::write($root.'/destructor.php', implode('', $destructor));
    $trait = str_replace('class MessageBag implements', 'trait BagLifecycle { public function __destruct() { $GLOBALS["bagEffects"][] = "trait"; } }'."\nclass MessageBag implements", $bagSource);
    $trait = str_replace("{\n    /**\n     * All of the registered messages.", "{\n    use BagLifecycle;\n    /**\n     * All of the registered messages.", $trait, $changed);
    if ($changed !== 1) {
        throw new RuntimeException('Trait substitution failed.');
    }
    Filesystem::write($root.'/trait.php', $trait);
    $variants = ['stock', 'ctor', 'destructor', 'trait'];
    if (PHP_VERSION_ID >= 80400) {
        $hooks = str_replace('protected $messages = [];', 'protected array $messages { get { $GLOBALS["bagEffects"][] = "get"; return $this->bagStorage; } set { $GLOBALS["bagEffects"][] = "set"; $this->bagStorage = $value; } } private array $bagStorage = [];', $bagSource, $changed);
        if ($changed !== 1) {
            throw new RuntimeException('Hook substitution failed.');
        }
        Filesystem::write($root.'/hooks.php', $hooks);
        $variants[] = 'hooks';
    }
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[2] !== 'stock') { require __DIR__.'/'.$argv[2].'.php'; if ($argv[1] === 'native' && Elide\Compiler\ValidationSuccessRecipe::supported()) { throw new RuntimeException('Modified MessageBag must decline success protocol.'); } }
if ($argv[1] === 'compiled') { require __DIR__.'/Validator.php'; }
$loads = [];
spl_autoload_register(static function ($class) use (&$loads) { if ($class === Illuminate\Support\MessageBag::class) { $loads[] = $class; } }, true, true);
$factory = new Illuminate\Validation\Factory(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en'));
$warm = $factory->make(['name' => 'valid'], ['name' => 'required|string']); $out = [[$warm->passes(), $loads]];
$v = $factory->make(['name' => 'valid'], ['name' => 'required|string']); $GLOBALS['bagEffects'] = []; $GLOBALS['bagVictim'] = $v;
$out[] = [$v->passes(), $v->getData(), $GLOBALS['bagEffects']];
unset($GLOBALS['bagVictim']);
if ($argv[2] === 'stock') {
    if ($argv[1] === 'compiled' && ((new ReflectionMethod($v, '__elide_builtinSuccess'))->getStaticVariables()['__elide_sdk'] ?? null) !== true) { throw new RuntimeException('Stock warm bag guard did not activate.'); }
    $unset = $factory->make(['name' => 'valid'], ['name' => 'required|string']);
    Closure::bind(function () { unset($this->messages); }, $unset, $unset)();
    $out[] = $unset->passes();
    // Replacing a stock bag can release messages with application destructors.
    $v = $factory->make(['name' => 'valid'], ['name' => 'required|string']);
    $bag = new Illuminate\Support\MessageBag;
    $message = new class { public function __destruct() { $GLOBALS['bagEffects'][] = 'message'; $GLOBALS['bagVictim']->setData([]); } };
    (new ReflectionProperty($bag, 'messages'))->setValue($bag, ['name' => [$message]]); unset($message);
    (new ReflectionProperty($v, 'messages'))->setValue($v, $bag); unset($bag);
    $GLOBALS['bagEffects'] = []; $GLOBALS['bagVictim'] = $v;
    $out[] = [$v->passes(), $v->getData(), $GLOBALS['bagEffects']];
    unset($GLOBALS['bagVictim']);
}
echo json_encode($out, JSON_THROW_ON_ERROR);
SOURCE);
    foreach ($variants as $variant) {
        $outputs = [];
        foreach (['native', 'compiled'] as $mode) {
            $process = proc_open([PHP_BINARY, $root.'/run.php', $mode, $variant], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[$mode] = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') {
                throw new RuntimeException($variant.' '.$mode.': '.$error);
            }
        }
        if ($outputs['native'] !== $outputs['compiled']) {
            throw new RuntimeException('MessageBag differential mismatch: '.$variant.' '.$outputs['native'].' / '.$outputs['compiled']);
        }
    }
    echo "PASS: MessageBag source/lifecycle guards, cold autoload, constructor data mutation and retained-message destructors preserve native validation.\n";
} finally {
    Filesystem::remove($root);
}
