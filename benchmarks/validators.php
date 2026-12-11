<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Compiler\FrameworkClass;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;

$measuring = ($argv[1] ?? '') === 'measure';
$stock = $measuring ? ($argv[4] ?? '') === 'stock' : in_array('--stock-helpers', $argv, true);
$root = $measuring ? $argv[2] : sys_get_temp_dir().'/anneal-validation-benchmark-'.bin2hex(random_bytes(6));
if (! $measuring) {
    mkdir($root, 0700);
}
$root = realpath($root);
try {
    if (! $measuring) {
        Filesystem::write($root.'/app/Placeholder.php', '<?php namespace ValidationBenchmark; class Placeholder {}');
        Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
        $config = new Configuration($root, passes: ['validators'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
        Project::load($config, false);
        (new Compiler)->run($config);
        $control = (new FrameworkClass(Validator::class, $root, 'framework/Validator.php', $stock))->generate();
        foreach ($control['files'] as $file => $contents) {
            Filesystem::write($root.'/.control/'.$file, $contents);
        }
        Filesystem::write($root.'/.control/autoload.php', '<?php define(\'Anneal\\\\Generated\\\\PROJECT_ROOT\', '.var_export($root, true).'); \\Anneal\\Runtime\\FrameworkOverlay::install('.var_export($control['map'], true).', __DIR__);');
        $command = [PHP_BINARY];
        foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
            $command = [...$command, '-d', $option.'='.ini_get($option)];
        }
        foreach (['native', 'overlay', 'compiled'] as $mode) {
            $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', __FILE__, 'measure', $root, $mode, $stock ? 'stock' : 'guarded'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Validation benchmark child failed: '.$error);
            }
            echo $output;
        }
    } else {
        require $root.'/vendor/autoload.php';
        $mode = $argv[3];
        if ($mode === 'compiled') {
            require $root.'/.anneal/autoload.php';
        }
        if ($mode === 'overlay') {
            require $root.'/.control/autoload.php';
        }
        $translator = new Translator(new ArrayLoader, 'en');
        $factory = new Factory($translator, new Container);
        $factory->extend('control', static fn () => true);
        $data = ['name' => 'Example', 'count' => 3, 'active' => true];
        $rules = ['name' => 'required|string|min:2|max:20', 'count' => 'required|integer|min:1', 'active' => 'boolean'];
        $reused = $factory->make($data, $rules);
        $extension = $factory->make(['value' => 'x'], ['value' => 'control']);
        $cases = [
            'reused validator' => static fn () => $reused->passes(),
            'make and validate' => static fn () => $factory->make($data, $rules)->passes(),
            'extension control' => static fn () => $extension->passes(),
        ];
        foreach ($cases as $case) {
            for ($i = 0; $i < 128; $i++) {
                if (! $case()) {
                    throw new RuntimeException('Validation warmup failed.');
                }
            }
        }
        if ($mode === 'compiled' && (new ReflectionClass(Validator::class))->getFileName() !== $root.'/.anneal/framework/Validator.php') {
            throw new RuntimeException('Literal rule dispatcher did not activate.');
        }
        if ($mode === 'overlay' && (new ReflectionClass(Validator::class))->getFileName() !== $root.'/.control/framework/Validator.php') {
            throw new RuntimeException('Unchanged SDK overlay control did not activate.');
        }
        $samples = [];
        for ($round = 0; $round < 9; $round++) {
            foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
                $start = hrtime(true);
                for ($i = 0; $i < 3000; $i++) {
                    $result = $case();
                }
                $samples[$name][] = (hrtime(true) - $start) / 3000;
                if ($result !== true) {
                    throw new RuntimeException('Timed validation result changed.');
                }
            }
        }
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        echo 'PHP '.PHP_VERSION.'; OPcache '.(($status['opcache_enabled'] ?? false) ? 'on' : 'off').'; JIT '.(($status['jit']['on'] ?? false) ? 'on' : 'off')."\n";
        echo $mode.($stock ? '; explicit stock helper contract' : '; guarded helpers')."; 9 rounds x 3,000 validations; startup and I/O excluded.\n";
        foreach ($samples as $event => $values) {
            sort($values);
            printf("%-24s %8.1f ns/validation\n", $event, $values[4]);
        }
    }
} finally {
    if (! $measuring) {
        Filesystem::remove($root);
    }
}
