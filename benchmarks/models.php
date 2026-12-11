<?php

declare(strict_types=1);

ini_set('opcache.file_update_protection', '0');
require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;
use Illuminate\Support\Collection;
use ModelWorkload\Metric;

if (($argv[1] ?? '') === '--worker') {
    $root = $argv[2];
    require $root.'/vendor/autoload.php';
    if ($argv[3] === 'Anneal') {
        require $root.'/.anneal/autoload.php';
    }
    $model = new Metric;
    $method = new ReflectionMethod($model, 'getAttribute');
    if (($argv[3] === 'Anneal') !== str_starts_with($method->getFileName(), $root.'/.anneal/source/')) {
        throw new RuntimeException('Benchmark loaded the wrong model implementation.');
    }
    $model->setRawAttributes(['hits' => '12', 'score' => '4.5', 'payload' => '{"a":1}', 'metadata' => '{"b":2}', 'records' => '[3,4]', 'scaled' => '5', 'instant' => '2024-05-06 12:34:56', 'caption' => 'value', 'doubled' => 5, 'cached_label' => 'cached']);
    $cached = clone $model;
    $changed = clone $model;
    $changed->mergeCasts(['hits' => 'string']);
    $cases = [];
    foreach (['hits', 'score', 'payload', 'metadata', 'records', 'scaled', 'instant', 'caption', 'doubled'] as $field) {
        $cases[$field] = static fn () => $model->$field;
    }
    $cases['cached accessor'] = static fn () => $cached->cached_label;
    $cases['changed cast'] = static fn () => $changed->hits;
    $expected = ['hits' => 12, 'score' => 4.5, 'payload' => ['a' => 1], 'metadata' => (object) ['b' => 2], 'records' => [3, 4], 'scaled' => 15, 'instant' => '2024-05-06 12:34:56', 'caption' => 'VALUE', 'doubled' => 10, 'cached accessor' => 'cached', 'changed cast' => '12'];
    $samples = [];
    foreach ($cases as $name => $case) {
        for ($i = 0; $i < 512; $i++) {
            $case();
        }
        $start = hrtime(true);
        for ($i = 0; $i < 20000; $i++) {
            $result = $case();
        }
        $samples[$name] = (hrtime(true) - $start) / 20000;
        if ($name === 'records') {
            if (! $result instanceof Collection) {
                throw new RuntimeException('Collection cast changed result type.');
            }
            $result = $result->all();
        }
        if ($name === 'instant') {
            if (! $result instanceof DateTimeInterface) {
                throw new RuntimeException('Datetime cast changed result type.');
            }
            $result = $result->format('Y-m-d H:i:s');
        }
        if (serialize($result) !== serialize($expected[$name])) {
            throw new RuntimeException('Model benchmark result changed: '.$name);
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    echo json_encode(['samples' => $samples, 'cache' => $status['opcache_enabled'] ?? false, 'jit' => $status['jit']['on'] ?? false], JSON_THROW_ON_ERROR);
    exit;
}

$root = sys_get_temp_dir().'/anneal-model-bench-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Metric.php', <<<'SOURCE'
<?php
namespace ModelWorkload;
class Metric extends \Illuminate\Database\Eloquent\Model
{
    protected $dateFormat = 'Y-m-d H:i:s';
    protected $casts = ['hits' => 'integer', 'score' => 'float', 'payload' => 'array', 'metadata' => 'object', 'records' => 'collection', 'scaled' => ScaleCast::class.':3', 'instant' => 'datetime'];
    public function getCaptionAttribute($value) { return \strtoupper($value); }
    protected function doubled(): \Illuminate\Database\Eloquent\Casts\Attribute {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn ($value) => (int) $value * 2);
    }
    protected function cachedLabel(): \Illuminate\Database\Eloquent\Casts\Attribute {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn ($value) => $value)->shouldCache();
    }
}
class ScaleCast implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes
{
    public function __construct(public int $factor = 2) {}
    public function get($model, string $key, $value, array $attributes) { return (int) $value * $this->factor; }
    public function set($model, string $key, $value, array $attributes) { return $value; }
}
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === '.var_export('ModelWorkload\Metric', true).') { require_once __DIR__.\'/../app/Metric.php\'; } });');
    $config = new Configuration($root, passes: ['models']);
    Project::load($config, false);
    (new Compiler)->run($config);
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? ['Anneal', 'Laravel'] : ['Laravel', 'Anneal'] as $mode) {
            $command = [PHP_BINARY, '-d', 'opcache.file_update_protection=0'];
            foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
                $command = [...$command, '-d', $option.'='.ini_get($option)];
            }
            $command = [...$command, __FILE__, '--worker', $root, $mode];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Model benchmark worker failed: '.$error);
            }
            $row = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            foreach ($row['samples'] as $field => $time) {
                $samples[$mode.' '.$field][] = $time;
            }
        }
    }
    printf("PHP %s; OPcache %s; JIT %s; no database IO; nine alternating fresh-process rounds, 20,000 reads per case after warmup; startup excluded.\n", PHP_VERSION, $row['cache'] ? 'on' : 'off', $row['jit'] ? 'on' : 'off');
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%-24s median %.1f ns/read; range %.1f–%.1f\n", $name, $times[4], min($times), max($times));
    }
} finally {
    Filesystem::remove($root);
}
