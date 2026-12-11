<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Generated\SerializerPlans;
use Anneal\Project;
use Anneal\Runtime\SerializerPolicy;
use Anneal\Support\Filesystem;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use SerializerBenchmarkCompiled\Score;
use SerializerBenchmarkNative\Child;
use SerializerBenchmarkNative\Nested;
use SerializerBenchmarkNative\Payload;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelData\Resolvers\TransformedDataResolver;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\Transformation\TransformationContext;
use Spatie\LaravelData\Transformers\Transformer;

$measuring = ($argv[1] ?? '') === 'measure';
$scope = $measuring ? ($argv[3] ?? '') === 'data.scope' : in_array('--scope', $argv, true);
$nativePlan = $scope || ($measuring ? ($argv[3] ?? '') === 'data.native' : in_array('--native', $argv, true));
$stock = $measuring ? ($argv[5] ?? '') === 'stock' : in_array('--stock-helpers', $argv, true);
$baseline = $measuring && ($argv[4] ?? '') === 'baseline';
$contract = $scope ? 'data.scope' : ($nativePlan ? 'data.native' : 'data.plain');
$root = $measuring ? $argv[2] : sys_get_temp_dir().'/anneal-serializer-benchmark-'.bin2hex(random_bytes(6));
if (! $measuring) {
    mkdir($root, 0700);
}
$root = realpath($root);
try {
    if (! $measuring) {
        $classes = <<<'SOURCE'
class Score extends \Spatie\LaravelData\Data { public function __construct(public int $id, public string $name, public ?float $score) {} }
class Payload extends \Spatie\LaravelData\Data { public function __construct(public array $values) {} }
class Child extends \Spatie\LaravelData\Data { public function __construct(public string $name) {} }
class Nested extends \Spatie\LaravelData\Data { public function __construct(public Child $child, public string $label) {} }
SOURCE;
        Filesystem::write($root.'/Native.php', '<?php namespace SerializerBenchmarkNative; '.$classes);
        Filesystem::write($root.'/app/Types.php', '<?php namespace SerializerBenchmarkCompiled; '.$classes);
        Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'SerializerBenchmarkCompiled\\\\\')) { require_once __DIR__.\'/../app/Types.php\'; } });');
        $config = new Configuration($root, passes: ['serializers'], intrinsics: [$contract, ...($stock ? ['framework.stock-helpers'] : [])]);
        Project::load($config, false);
        (new Compiler)->run($config);
        $command = [PHP_BINARY];
        foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
            $command = [...$command, '-d', $option.'='.ini_get($option)];
        }
        foreach ($scope ? ['baseline', 'compiled'] : ['compiled'] as $mode) {
            $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', __FILE__, 'measure', $root, $contract, $mode, $stock ? 'stock' : 'guarded'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Serializer benchmark child failed: '.$error);
            }
            echo $output;
        }
    } else {
        require $root.'/vendor/autoload.php';
        if (! $baseline) {
            require $root.'/.anneal/autoload.php';
        }
        require $root.'/Native.php';
        $app = new Application($root);
        $app->instance('env', 'testing');
        $dataConfig = dirname((new ReflectionClass(Data::class))->getFileName(), 2).'/config/data.php';
        $app->instance('config', new Repository(['data' => require $dataConfig]));
        $app->register(LaravelDataServiceProvider::class);
        $app->boot();
        $score = new Score(1, 'Example', 0.5);
        if (! $baseline && ($scope ? (new ReflectionClass(TransformedDataResolver::class))->getFileName() !== $root.'/.anneal/framework/TransformedDataResolver.php' : (new ReflectionMethod($score, $nativePlan ? 'transform' : 'toArray'))->getFileName() !== $root.'/.anneal/source/app/Types.php')) {
            throw new RuntimeException('Serializer benchmark did not load the generated method.');
        }
        $native = new SerializerBenchmarkNative\Score(1, 'Example', 0.5);
        $cases = ['scalar native' => [$native, 'toArray'], 'scalar compiled' => [$score, 'toArray'],
            'array native' => [new Payload(['nested' => [1, true, null]]), 'toArray'],
            'array compiled' => [new SerializerBenchmarkCompiled\Payload(['nested' => [1, true, null]]), 'toArray']];
        if ($nativePlan) {
            $cases['nested native'] = [new Nested(new Child('child'), 'label'), 'toArray'];
            $cases['nested compiled'] = [new SerializerBenchmarkCompiled\Nested(new SerializerBenchmarkCompiled\Child('child'), 'label'), 'toArray'];
        }
        if ($scope) {
            $cases = array_filter($cases, static fn (string $name) => str_ends_with($name, $baseline ? 'native' : 'compiled'), ARRAY_FILTER_USE_KEY);
        }
        foreach ($cases as $call) {
            for ($i = 0; $i < 512; $i++) {
                $call();
            }
        }
        if (! $baseline && ($scope ? ! method_exists(TransformedDataResolver::class, '__anneal_fields_'.substr(hash('sha256', $score::class), 0, 20)) : ($nativePlan ? SerializerPlans::$definition !== true : ! SerializerPolicy::accepts(SerializerPolicy::config(), $score::class, ['id', 'name', 'score'], get_object_vars($score))))) {
            throw new RuntimeException('Serializer benchmark fast path was not activated.');
        }
        $samples = [];
        foreach (['plain', 'changed-registry'] as $phase) {
            if ($phase === 'changed-registry') {
                $app->make(DataConfig::class)->transformers->add('int', new class implements Transformer
                {
                    public function transform(DataProperty $property, mixed $value, TransformationContext $context): mixed
                    {
                        return 'wire-'.$value;
                    }
                });
                $cases = ['changed registry native' => [$native, 'toArray'], 'changed registry compiled' => [$score, 'toArray']];
                if ($score->toArray() !== $native->toArray() || $score->toArray()['id'] !== 'wire-1') {
                    throw new RuntimeException('Changed registry fallback differs.');
                }
                foreach ($cases as $call) {
                    for ($i = 0; $i < 512; $i++) {
                        $call();
                    }
                }
            }
            if ($scope) {
                $cases = array_filter($cases, static fn (string $name) => str_ends_with($name, $baseline ? 'native' : 'compiled'), ARRAY_FILTER_USE_KEY);
            }
            $expected = [];
            foreach ($cases as $name => $call) {
                $expected[$name] = $call();
            }
            for ($round = 0; $round < 9; $round++) {
                foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $call) {
                    $start = hrtime(true);
                    for ($i = 0; $i < 20000; $i++) {
                        $result = $call();
                    }
                    $samples[$name][] = (hrtime(true) - $start) / 20000;
                    if ($result !== $expected[$name]) {
                        throw new RuntimeException('Timed serializer result changed.');
                    }
                }
            }
        }
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        echo 'PHP '.PHP_VERSION.'; OPcache '.(($status['opcache_enabled'] ?? false) ? 'on' : 'off').'; JIT '.(($status['jit']['on'] ?? false) ? 'on' : 'off')."\n";
        echo $contract.($stock ? '; explicit stock helper contract' : '; guarded helpers')."; warm DTO serialization, 9 rounds x 20,000 calls. Startup excluded; no I/O.\n";
        foreach ($samples as $name => $values) {
            sort($values);
            printf("%-28s %8.1f ns/op\n", $name, $values[4]);
        }
    }
} finally {
    if (! $measuring) {
        Filesystem::remove($root);
    }
}
