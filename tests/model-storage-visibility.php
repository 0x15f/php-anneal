<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;

if (($argv[1] ?? null) === 'child') {
    $root = $argv[2];
    $mode = $argv[3];
    if (class_exists('Illuminate\\Database\\Eloquent\\Model', false)) {
        throw new RuntimeException('Synthetic SDK model loaded before trait substitution.');
    }
    spl_autoload_register(static function ($class) use ($root) {
        if ($class === 'Illuminate\\Database\\Eloquent\\Concerns\\HasAttributes') {
            require $root.'/sdk/HasAttributes.php';
        }
    }, true, true);
    if ($mode === 'build') {
        $configuration = new Configuration($root, passes: ['models'], intrinsics: ['framework.stock-helpers']);
        Project::load($configuration, false);
        $manifest = (new Compiler)->run($configuration);
        echo json_encode(['compiled' => count(array_filter($manifest['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'models' && $diagnostic->status === 'compiled')) > 0], JSON_THROW_ON_ERROR);

        return;
    }
    require $root.'/vendor/autoload.php';
    if ($mode === 'compiled') {
        require $root.'/.elide/autoload.php';
    }
    $warm = new VisibilityMetric;
    $warm->mergeCasts(['warm' => 'integer']);
    $warm->setRawAttributes(['warm' => '3']);
    if ($warm->getAttribute('warm') !== 3) {
        throw new RuntimeException('Native warm cast did not initialize its shared type cache.');
    }
    $model = new VisibilityMetric;
    $model->setRawAttributes(['hits' => '12']);
    $value = $model->getAttribute('hits');
    echo json_encode([$value, get_debug_type($value)], JSON_THROW_ON_ERROR);

    return;
}

$package = dirname(__DIR__);
$base = sys_get_temp_dir().'/elide-model-visibility-'.bin2hex(random_bytes(6));
mkdir($base, 0700);
$base = realpath($base);
$child = static function (string $root, string $mode): string {
    $process = proc_open([PHP_BINARY, __FILE__, 'child', $root, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $error !== '') {
        throw new RuntimeException('Model private-storage child failed: '.$output.$error);
    }

    return $output;
};
try {
    $trait = file_get_contents($package.'/vendor/laravel/framework/src/Illuminate/Database/Eloquent/Concerns/HasAttributes.php');
    foreach (['casts', 'attributes'] as $property) {
        $root = $base.'/'.$property;
        mkdir($root, 0700);
        $source = str_replace('protected $'.$property.' = [];', 'private $'.$property.' = [];', $trait, $count);
        if ($count !== 1) {
            throw new RuntimeException('Synthetic private model storage declaration was not found.');
        }
        Filesystem::write($root.'/sdk/HasAttributes.php', $source);
        Filesystem::write($root.'/app/Metric.php', <<<'SOURCE'
<?php
class VisibilityMetric extends \Illuminate\Database\Eloquent\Model
{
    protected $casts = ['hits' => 'integer'];
    protected $attributes = ['hits' => 'child-shadow'];
}
SOURCE);
        Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === \'VisibilityMetric\') { require_once __DIR__.\'/../app/Metric.php\'; } });');
        $build = json_decode($child($root, 'build'), true, flags: JSON_THROW_ON_ERROR);
        $expected = $child($root, 'native');
        $actual = $child($root, 'compiled');
        if ($actual !== $expected) {
            throw new RuntimeException('Private '.$property.' shadow changed native storage: '.json_encode([$expected, $actual]));
        }
        if ($build['compiled']) {
            throw new RuntimeException('Private SDK model storage was specialized: '.$property);
        }
    }
    echo "PASS: private SDK model cast/attribute slots and child shadows retain native storage and values.\n";
} finally {
    Filesystem::remove($base);
}
