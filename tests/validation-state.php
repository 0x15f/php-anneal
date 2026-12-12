<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Compiler\ValidationState;
use Elide\Compiler\ValidationSuccessRecipe;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;
use Illuminate\Validation\Validator;

$validator = new ReflectionClass(Validator::class);
if (! ValidationState::plain($validator)) {
    throw new RuntimeException('Stock SDK validator state must remain plain.');
}
$root = sys_get_temp_dir().'/elide-validation-state-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    mkdir($root.'/app');
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    $config = new Configuration($root, passes: ['validators']);
    Project::load($config, false);
    (new Compiler)->run($config);
    if (str_contains(file_get_contents($root.'/.elide/framework/Validator.php'), '__elide_builtinSuccess') !== ValidationSuccessRecipe::supported()) {
        throw new RuntimeException('Ordinary SDK state must preserve supported success optimization.');
    }
    if (PHP_VERSION_ID < 80400) {
        echo "PASS: ordinary validation state remains eligible; property hooks require PHP 8.4.\n";
    } else {
        Filesystem::remove($root.'/.elide');
        $source = str_replace('protected $data;', 'protected $data { get { $GLOBALS["validationStateEvents"][] = "data"; return $this->data; } }', file_get_contents($validator->getFileName()), $changed);
        if ($changed !== 1) {
            throw new RuntimeException('Backed SDK state hook fixture could not be created.');
        }
        Filesystem::write($root.'/Validator.php', $source);
        Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === "Illuminate\\Validation\\Validator") { require __DIR__."/../Validator.php"; } }, true, true);');
        Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'build') {
    foreach ([Elide\Compiler\ValidationSuccessRecipe::class, Elide\Compiler\ValidationSetupRecipe::class, Elide\Compiler\ValidationResultRecipe::class] as $recipe) {
        if ($recipe::supported()) { throw new RuntimeException($recipe.' accepted hooked SDK state.'); }
    }
    $config = new Elide\Configuration(__DIR__, passes: ['validators']);
    Elide\Project::load($config, false);
    (new Elide\Compiler\Compiler)->run($config);
    if (str_contains(file_get_contents(__DIR__.'/.elide/framework/Validator.php'), '__elide_builtinSuccess')) { throw new RuntimeException('Hooked SDK emitted success shortcut.'); }
    echo 'built';
    exit;
}
if ($argv[1] === 'compiled') { require __DIR__.'/.elide/autoload.php'; }
$translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
$v = new Illuminate\Validation\Validator($translator, ['name' => 'valid'], ['name' => ['required', 'string', 'min:2']]);
$v->passes();
$GLOBALS['validationStateEvents'] = [];
$passed = $v->passes();
$result = $v->validated();
echo json_encode([$passed, $result, $v->errors()->toArray(), $GLOBALS['validationStateEvents']], JSON_THROW_ON_ERROR);
SOURCE);
        $outputs = [];
        foreach (['build', 'native', 'compiled'] as $mode) {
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
        if ($outputs['native'] !== $outputs['compiled'] || json_decode($outputs['native'], true, flags: JSON_THROW_ON_ERROR)[3] === []) {
            throw new RuntimeException('Hooked SDK state differential mismatch: '.$outputs['native'].' / '.$outputs['compiled']);
        }
        echo "PASS: ordinary SDK state stays eligible; all validation recipes decline hooked state and preserve native getter effects.\n";
    }
} finally {
    Filesystem::remove($root);
}
