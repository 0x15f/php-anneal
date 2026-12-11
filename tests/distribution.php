<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Support\Filesystem;

/** Exercise Composer's distribution archive and installed executable, without dev dependencies. */
function distributionRun(array $command, string $directory, array $environment): string
{
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, $environment);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start distribution check.');
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Distribution command failed: '.$output.$error);
    }

    return $output;
}

$package = dirname(__DIR__);
$composer = $argv[1] ?? 'composer';
$root = sys_get_temp_dir().'/anneal-distribution-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/archives');
mkdir($root.'/application');
$stage = $package.'/.anneal-staging-distribution-'.bin2hex(random_bytes(6));
Filesystem::write($stage.'/sentinel.php', '<?php // Synthetic generated-artifact sentinel.');
$environment = getenv();
foreach (['COMPOSER_VENDOR_DIR', 'COMPOSER_BIN_DIR', 'COMPOSER_ROOT_VERSION'] as $variable) {
    unset($environment[$variable]);
}
$environment = [...$environment, 'COMPOSER' => 'composer.json', 'COMPOSER_AUTH' => '{}',
    'COMPOSER_HOME' => $root.'/composer-home', 'COMPOSER_CACHE_DIR' => $root.'/composer-cache', 'COMPOSER_NO_INTERACTION' => '1'];
try {
    distributionRun([$composer, 'archive', '--format=zip', '--dir='.$root.'/archives', '--file=anneal', '--no-interaction'], $package, $environment);
    $archive = $root.'/archives/anneal.zip';
    $zip = new ZipArchive;
    if ($zip->open($archive) !== true) {
        throw new RuntimeException('Composer did not produce a readable archive.');
    }
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = $zip->getNameIndex($index);
        if (preg_match('~(^|/)(vendor|tests|benchmarks|\.git|\.github|\.cache|build)/|(^|/)\.anneal[^/]*(/|$)|(^|/)composer\.lock$|(^|/)\.env($|\.)~', $name)) {
            throw new RuntimeException('Distribution includes a development, generated or private configuration artifact.');
        }
    }
    $metadata = json_decode($zip->getFromName('composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $zip->close();
    $definition = [
        'name' => $metadata['name'], 'version' => 'dev-main', 'type' => 'library',
        'require' => $metadata['require'], 'autoload' => $metadata['autoload'], 'bin' => $metadata['bin'],
        'dist' => ['type' => 'zip', 'url' => 'file://'.$archive],
    ];
    $application = $root.'/application';
    Filesystem::write($application.'/composer.json', json_encode([
        'name' => 'demo/distribution-consumer',
        'repositories' => [['type' => 'package', 'package' => $definition]],
        'require' => [$metadata['name'] => 'dev-main'],
        'autoload' => ['psr-4' => ['DistributionFixture\\' => 'app/']],
        'config' => ['allow-plugins' => false],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    distributionRun([$composer, 'install', '--no-dev', '--no-scripts', '--no-plugins', '--prefer-dist', '--no-interaction'], $application, $environment);
    $binary = $application.'/vendor/bin/anneal';
    $version = distributionRun([PHP_BINARY, $binary, 'version'], $application, $environment);
    if (! str_starts_with($version, 'Anneal ')) {
        throw new RuntimeException('Installed CLI did not report its version.');
    }
    distributionRun([PHP_BINARY, $binary, 'init'], $application, $environment);
    Filesystem::write($application.'/anneal.php', "<?php return ['sources' => ['app'], 'passes' => []];\n");
    Filesystem::write($application.'/app/Greeting.php', '<?php namespace DistributionFixture; final class Greeting { public function message(): string { return \'installed\'; } }');
    distributionRun([PHP_BINARY, $binary, 'compile'], $application, $environment);
    distributionRun([PHP_BINARY, $binary, 'verify'], $application, $environment);
    Filesystem::write($application.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/.anneal/autoload.php';
$class = new ReflectionClass(\DistributionFixture\Greeting::class);
$compiler = new ReflectionClass(\Anneal\Compiler\Compiler::class);
if (!str_starts_with($class->getFileName(), __DIR__.'/.anneal/source/')
    || $compiler->getFileName() !== realpath(__DIR__.'/vendor/0x15f/anneal/src/Compiler/Compiler.php')) {
    throw new RuntimeException('Smoke check bypassed installed package or generated source.');
}
echo (new \DistributionFixture\Greeting)->message();
PHP);
    if (distributionRun([PHP_BINARY, $application.'/run.php'], $application, $environment) !== 'installed') {
        throw new RuntimeException('Installed package failed generated-source activation.');
    }
    $source = $root.'/linked-source';
    $zip = new ZipArchive;
    $zip->open($archive);
    $zip->extractTo($source);
    $zip->close();
    $consumer = json_decode(file_get_contents($application.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $consumer['repositories'] = [['type' => 'path', 'url' => $source, 'options' => ['symlink' => true, 'versions' => [$metadata['name'] => 'dev-main']]]];
    Filesystem::write($application.'/composer.json', json_encode($consumer, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    unlink($application.'/composer.lock');
    Filesystem::remove($application.'/vendor');
    Filesystem::remove($application.'/.anneal');
    distributionRun([$composer, 'install', '--no-dev', '--no-scripts', '--no-plugins', '--prefer-dist', '--no-interaction'], $application, $environment);
    distributionRun([PHP_BINARY, $binary, 'version'], $application, $environment);
    distributionRun([PHP_BINARY, $binary, 'compile'], $application, $environment);
    if (! is_link($application.'/vendor/0x15f/anneal') || distributionRun([PHP_BINARY, $application.'/run.php'], $application, $environment) !== 'installed') {
        throw new RuntimeException('Symlinked path package failed installed CLI or generated-source activation.');
    }
    echo "PASS: Composer archive exclusions, production-only dist/path installs, installed CLI and source-overlay activation.\n";
} finally {
    Filesystem::remove($stage);
    Filesystem::remove($root);
}
