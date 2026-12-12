<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use ConstructorHelperBindingFixture\Failure;
use ConstructorHelperBindingFixture\Target;
use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Generated\Container;
use Elide\Support\Filesystem;

if (($argv[1] ?? '') === 'child') {
    $root = $argv[2];
    $mode = $argv[3];
    $helper = $argv[4];
    $when = $argv[5];
    require $root.'/app/Target.php';
    if ($mode === 'compiled') {
        require $root.'/.elide/autoload.php';
    }
    $container = $mode === 'compiled' ? new Container : new Illuminate\Container\Container;
    $target = Target::class;
    if ($when === 'late') {
        $container->build($target);
    }
    $GLOBALS['constructor_helper_effects'] = 0;
    $body = $helper === 'is_null' ? 'function is_null($value)' : 'function array_pop(&$value)';
    eval('namespace Illuminate\\Container; '.$body.' { $GLOBALS["constructor_helper_effects"]++; return \\'.$helper.'($value); }');
    $first = $container->build($target);
    $second = $container->build($target);
    $override = $container->make($target, ['value' => 'bound']);
    try {
        $container->build(Failure::class);
    } catch (RuntimeException $error) {
        $failure = $error->getMessage();
    }
    $result = [$first->value, $second->value, $override->value, $failure ?? null];
    echo json_encode([$result, $GLOBALS['constructor_helper_effects']], JSON_THROW_ON_ERROR);
    exit;
}

$root = sys_get_temp_dir().'/elide-constructor-helper-binding-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/app/Target.php', '<?php namespace ConstructorHelperBindingFixture; final class Target { public function __construct(public string $value = "default") {} } final class Failure { public function __construct() { throw new \\RuntimeException("fixture-failure"); } }');
    require $root.'/app/Target.php';
    $manifest = (new Compiler)->run(new Configuration($root, classes: [Target::class], passes: ['container', 'graphs']));
    if (! array_filter($manifest['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'container' && $diagnostic->symbol === 'namespace-helper-binding' && $diagnostic->status === 'fallback')) {
        throw new RuntimeException('Ordinary constructor compilation must report native helper binding fallback.');
    }
    foreach (['is_null', 'array_pop'] as $helper) {
        foreach (['early', 'late'] as $when) {
            $rows = [];
            foreach (['native', 'compiled'] as $mode) {
                $command = [PHP_BINARY];
                foreach (['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
                    $command = [...$command, '-d', $option.'='.ini_get($option)];
                }
                $process = proc_open([...$command, __FILE__, 'child', $root, $mode, $helper, $when], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($process) !== 0 || $error !== '') {
                    throw new RuntimeException($helper.' '.$when.' '.$mode.': '.$error.$output);
                }
                $rows[$mode] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            }
            if ($rows['native'] !== $rows['compiled']) {
                throw new RuntimeException($helper.' '.$when.' binding differs: '.json_encode($rows));
            }
            if (($when === 'early' && $rows['native'][1] < 1)) {
                throw new RuntimeException('Probe did not exercise the expected PHP helper binding: '.json_encode($rows));
            }
        }
    }
    echo "PASS: native/compiled constructor helper effects, overrides, exceptions and first-call binding match in four fresh-process scenarios.\n";
} finally {
    Filesystem::remove($root);
}
