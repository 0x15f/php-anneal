<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;

if (($argv[1] ?? null) === 'child') {
    $root = $argv[2];
    require $root.'/vendor/autoload.php';
    if ($argv[3] === 'compiled') {
        require $root.'/.elide/autoload.php';
    }
    $class = $argv[4];
    $scenario = $argv[5];
    $GLOBALS['storageMagicEffects'] = [];
    $warnings = [];
    set_error_handler(static function ($severity, $message) use (&$warnings) {
        $warnings[] = [$severity, $message];

        return true;
    });
    $initializations = 0;
    if (str_starts_with($scenario, 'lazy-')) {
        $reflection = new ReflectionClass($class);
        if (str_contains($scenario, 'proxy')) {
            $model = $reflection->newLazyProxy(static function () use ($class, &$initializations) {
                $initializations++;
                $model = new $class;
                $model->setRawAttributes(['hits' => '12']);

                return $model;
            });
        } else {
            $model = $reflection->newLazyGhost(static function ($model) use (&$initializations) {
                $initializations++;
                $model->__construct();
                $model->setRawAttributes(['hits' => '12']);
            });
        }
        $key = str_ends_with($scenario, '-empty') ? '' : 'hits';
    } else {
        $model = new $class;
        $model->setRawAttributes(['hits' => '12']);
        if ($model->getAttribute('hits') !== 12) {
            throw new RuntimeException('Warm read failed.');
        }
        Closure::bind(function () use ($scenario) {
            unset($this->$scenario);
        }, $model, $class)();
        $GLOBALS['storageMagicEffects'] = [];
        $warnings = [];
        $key = 'hits';
    }
    try {
        $value = $model->getAttribute($key);
    } catch (Throwable $error) {
        $value = [$error::class, $error->getMessage()];
    }
    restore_error_handler();
    echo json_encode([$value, $GLOBALS['storageMagicEffects'], $warnings, $initializations], JSON_THROW_ON_ERROR);

    return;
}

$root = sys_get_temp_dir().'/elide-model-storage-'.bin2hex(random_bytes(6));
$source = <<<'SOURCE'
<?php
class StorageMetric extends \Illuminate\Database\Eloquent\Model
{
    protected $casts = ['hits' => 'integer'];
}
class MagicStorageMetric extends \Illuminate\Database\Eloquent\Model
{
    protected $casts = ['hits' => 'integer'];
    public function __get($key)
    {
        $GLOBALS['storageMagicEffects'][] = 'get:'.$key;
        return match ($key) {
            'attributes' => ['hits' => '12'],
            'casts' => ['hits' => 'integer'],
            'classCastCache', 'attributeCastCache' => [],
            'incrementing' => true,
            'primaryKey' => 'id',
            'keyType' => throw new \RuntimeException('synthetic key type effect'),
            default => parent::__get($key),
        };
    }
    public function __isset($key)
    {
        $GLOBALS['storageMagicEffects'][] = 'isset:'.$key;
        return true;
    }
}
SOURCE;
$run = static function (array $arguments): string {
    $process = proc_open([PHP_BINARY, __FILE__, 'child', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $stderr !== '') {
        throw new RuntimeException('Storage child failed: '.$stdout.$stderr);
    }

    return $stdout;
};
try {
    Filesystem::write($root.'/app/Metric.php', $source);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (in_array($class, ["StorageMetric", "MagicStorageMetric"], true)) { require_once __DIR__."/../app/Metric.php"; } });');
    $configuration = new Configuration($root, passes: ['models'], intrinsics: ['framework.stock-helpers']);
    Project::load($configuration, false);
    (new Compiler)->run($configuration);
    $generated = file_get_contents($root.'/.elide/source/app/Metric.php');
    if (! str_contains($generated, '__elidePrimitiveCastHelpersWarm')) {
        throw new RuntimeException('Actual ModelPass primitive recipe did not compile.');
    }
    $scenarios = ['attributes', 'casts', 'classCastCache', 'attributeCastCache', 'incrementing', 'primaryKey', 'keyType'];
    if (PHP_VERSION_ID >= 80400) {
        $scenarios = [...$scenarios, 'lazy-ghost-empty', 'lazy-ghost-hits', 'lazy-proxy-empty', 'lazy-proxy-hits'];
    }
    foreach (['StorageMetric', 'MagicStorageMetric'] as $class) {
        foreach ($scenarios as $scenario) {
            $native = $run([$root, 'native', $class, $scenario]);
            $compiled = $run([$root, 'compiled', $class, $scenario]);
            if ($native !== $compiled) {
                throw new RuntimeException($class.' '.$scenario.' mismatch: '.json_encode([$native, $compiled], JSON_THROW_ON_ERROR));
            }
            if (str_ends_with($scenario, '-empty') && json_decode($native, true, 512, JSON_THROW_ON_ERROR)[3] !== 0) {
                throw new RuntimeException('Native empty-key lazy model unexpectedly initialized.');
            }
        }
    }
    echo "PASS: actual ModelPass preserves unset storage, custom magic errors/effects and lazy ghost/proxy initialization.\n";
} finally {
    Filesystem::remove($root);
}
