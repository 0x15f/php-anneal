<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\ValidationPlaceholderRecipe;
use Elide\Support\Filesystem;
use Illuminate\Validation\Validator;

if (! ValidationPlaceholderRecipe::supported()) {
    echo "SKIP: ordinary placeholder source protocol unsupported.\n";
    exit;
}
$root = sys_get_temp_dir().'/elide-placeholder-strict-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    mkdir($root.'/app');
    $validator = new ReflectionClass(Validator::class);
    $source = preg_replace('/^<\?php\s*/', "<?php\ndeclare(strict_types=1);\n", file_get_contents($validator->getFileName()), 1, $count);
    if ($count !== 1) {
        throw new RuntimeException('Strict SDK fixture could not be created.');
    }
    Filesystem::write($root.'/Validator.php', $source);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === "Illuminate\\\\Validation\\\\Validator") { require __DIR__."/../Validator.php"; } }, true, true);');
    // Keep only the file's coercion policy different: the two method recipes still match.
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'build') {
    if (Elide\Compiler\ValidationPlaceholderRecipe::supported()) {
        throw new RuntimeException('Strict SDK must decline placeholder string coercion specialization.');
    }
    $configuration = new Elide\Configuration(__DIR__, passes: ['validators']);
    Elide\Project::load($configuration, false);
    (new Elide\Compiler\Compiler)->run($configuration);
    if (str_contains(file_get_contents(__DIR__.'/.elide/framework/Validator.php'), '__elide_replacePlaceholders')) {
        throw new RuntimeException('Strict SDK emitted the weak-coercion placeholder helper.');
    }
    echo 'built';
    exit;
}
if ($argv[1] === 'compiled') { require __DIR__.'/.elide/autoload.php'; }
$v = new Illuminate\Validation\Validator(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en'), [], []);
$call = Closure::bind(function ($data) { return $this->replacePlaceholders($data); }, $v, Illuminate\Validation\Validator::class);
$output = [];
foreach ([[1 => 'value'], ['nested' => [2 => 'value']], ['string' => 'value']] as $data) {
    try { $output[] = ['value', $call($data)]; }
    catch (Throwable $error) { $output[] = [$error::class, explode(', called in ', $error->getMessage())[0]]; }
}
echo json_encode($output, JSON_THROW_ON_ERROR);
SOURCE);
    $outputs = [];
    foreach (['build', 'native', 'compiled'] as $mode) {
        $errorPath = $root.'/'.$mode.'.stderr';
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['file', $errorPath, 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $error = file_get_contents($errorPath);
        if ($status !== 0 || $error !== '') {
            throw new RuntimeException($mode.': '.$outputs[$mode].$error);
        }
    }
    $native = json_decode($outputs['native'], true, flags: JSON_THROW_ON_ERROR);
    if ($outputs['native'] !== $outputs['compiled'] || $native[0][0] !== TypeError::class || $native[1][0] !== TypeError::class || $native[2] !== ['value', ['string' => 'value']]) {
        throw new RuntimeException('Strict SDK placeholder coercion differential mismatch: '.$outputs['native'].' / '.$outputs['compiled']);
    }
    echo "PASS: strict SDK placeholder specialization declines and preserves integer-key TypeErrors and string-key results.\n";
} finally {
    Filesystem::remove($root);
}
