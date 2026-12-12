<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Generated\Container;
use Elide\Support\Filesystem;
use MethodHelperBindingFixture\Target;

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
    $target = new Target;
    if ($when === 'late') {
        $container->call([$target, 'answer']);
    }
    $GLOBALS['method_helper_effects'] = 0;
    $body = $helper === 'array_merge' ? 'function array_merge(...$arrays)' : 'function array_values($array)';
    eval('namespace Illuminate\\Container; '.$body.' { $GLOBALS["method_helper_effects"]++; return ["helper-value"]; }');
    $result = $container->call([$target, 'answer']);
    echo json_encode([$result, $GLOBALS['method_helper_effects']], JSON_THROW_ON_ERROR);
    exit;
}

$root = sys_get_temp_dir().'/elide-method-helper-binding-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/app/Target.php', '<?php namespace MethodHelperBindingFixture; final class Target { public function answer() { return func_get_args(); } }');
    require $root.'/app/Target.php';
    $manifest = (new Compiler)->run(new Configuration($root, classes: [Target::class], passes: ['container', 'methods']));
    if (! array_filter($manifest['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'methods' && $diagnostic->symbol === 'namespace-helper-binding' && $diagnostic->status === 'fallback')) {
        throw new RuntimeException('Ordinary method compilation must report native helper binding fallback.');
    }
    foreach (['array_merge', 'array_values'] as $helper) {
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
            if (($when === 'early' && $rows['native'][1] < 1) || ($when === 'late' && $rows['native'][1] !== 0)) {
                throw new RuntimeException('Probe did not exercise the expected PHP helper binding: '.json_encode($rows));
            }
        }
    }
    echo "PASS: native/compiled method helper effects and first-call binding match in four fresh-process scenarios.\n";
} finally {
    Filesystem::remove($root);
}
