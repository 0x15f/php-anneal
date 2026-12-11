<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

function verificationChild(string $script, string $mode): array
{
    $process = proc_open([PHP_BINARY, $script, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

$root = sys_get_temp_dir().'/anneal-verification-loading-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Value.php', '<?php namespace VerificationFixture; class Value { public function value(): int { return 1; } }');
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    $config = new Configuration($root, passes: []);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    if (array_keys($manifest['framework']) !== array_keys($manifest['framework_sources'])) {
        throw new RuntimeException('Framework source provenance is incomplete.');
    }
    Filesystem::write($root.'/fake.php', '<?php namespace Illuminate\Container; class Container {}');
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$mode = $argv[1];
if ($mode === 'loaded') { require __DIR__.'/fake.php'; }
$manifest = json_decode(file_get_contents(__DIR__.'/.anneal/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$cold = array_filter(array_keys($manifest['framework']), fn ($class) => ! class_exists($class, false) && ! trait_exists($class, false));
if ($cold === []) { throw new RuntimeException('No cold framework declarations were available.'); }
$attempts = [];
spl_autoload_register(static function ($class) use ($manifest, &$attempts) {
    if (isset($manifest['framework'][$class])) { $attempts[] = $class; throw new RuntimeException('framework-autoload'); }
}, true, true);
if ($mode === 'default') {
    try { \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal'); throw new LogicException('Default autoload control was not exercised.'); }
    catch (RuntimeException $error) { if ($error->getMessage() !== 'framework-autoload' || $attempts === []) { throw $error; } }
    echo 'default'; exit;
}
if ($mode === 'loaded') {
    try { \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal', autoloadFramework: false); throw new LogicException('Substituted framework definition was accepted.'); }
    catch (RuntimeException $error) { if ($error->getMessage() !== 'Build is stale: framework implementation changed.') { throw $error; } }
} elseif ($mode === 'activate') {
    \Anneal\Runtime\Artifact::activate(__DIR__.'/.anneal', autoloadFramework: false);
    if (constant('Anneal\Generated\PROJECT_ROOT') !== __DIR__) { throw new RuntimeException('Activation root was not installed.'); }
} elseif ($mode === 'cli' || $mode === 'explain') {
    ob_start(); $code = (new \Anneal\Console\Application)->run(['anneal', $mode === 'explain' ? 'explain' : 'verify', '--no-autoload', '--project='.__DIR__]); $output = ob_get_clean();
    if ($code !== 0 || ! str_contains($output, '1 files')) { throw new RuntimeException('CLI non-loading verification failed.'); }
} elseif ($mode === 'stale') {
    try { \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal', autoloadFramework: false); throw new LogicException('Changed framework source was accepted.'); }
    catch (RuntimeException $error) { if ($error->getMessage() !== 'Build is stale: framework implementation changed.') { throw $error; } }
} else {
    \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal', autoloadFramework: false);
}
if ($attempts !== []) { throw new RuntimeException('Verification invoked a framework autoloader.'); }
foreach ($cold as $class) { if (class_exists($class, false) || trait_exists($class, false)) { throw new RuntimeException('Verification declared a cold framework symbol.'); } }
echo $mode;
SOURCE);
    foreach (['verify', 'activate', 'cli', 'explain', 'loaded', 'default'] as $mode) {
        [$code, $output, $error] = verificationChild($root.'/run.php', $mode);
        if ($code !== 0 || $output !== $mode || $error !== '') {
            throw new RuntimeException('Verification loading control failed: '.$mode.' '.$output.$error);
        }
    }
    // Use a private copy of a public framework input to exercise project-relative pins and staleness.
    $class = 'Illuminate\\Container\\Container';
    $source = $manifest['framework_sources'][$class];
    $file = isset($source['project']) ? $root.'/'.$source['project'] : $source['external'];
    Filesystem::write($root.'/vendor/Framework.php', file_get_contents($file));
    $manifest['framework_sources'][$class] = ['project' => 'vendor/Framework.php'];
    Filesystem::write($root.'/.anneal/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    [$code, $output, $error] = verificationChild($root.'/run.php', 'verify');
    if ($code !== 0 || $output !== 'verify' || $error !== '') {
        throw new RuntimeException('Pinned project-relative framework source failed: '.$output.$error);
    }
    file_put_contents($root.'/vendor/Framework.php', "\n// Changed private test copy.\n", FILE_APPEND);
    [$code, $output, $error] = verificationChild($root.'/run.php', 'stale');
    if ($code !== 0 || $output !== 'stale' || $error !== '') {
        throw new RuntimeException('Stale framework source control failed: '.$output.$error);
    }
    echo "PASS: framework verification without declaration/autoload, CLI and activation paths, loaded-definition rejection and pinned-source staleness.\n";
} finally {
    Filesystem::remove($root);
}
