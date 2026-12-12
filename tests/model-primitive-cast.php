<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Compiler\ModelPrimitiveCastRecipe;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;
use Illuminate\Database\Eloquent\Model;

class PrimitiveCastProbe extends Model
{
    protected $casts = ['hits' => 'integer', 'enabled' => 'boolean', 'label' => 'string', 'score' => 'float'];
}

class PrimitiveCastOverrideProbe extends PrimitiveCastProbe
{
    public function getCasts()
    {
        return parent::getCasts();
    }
}

if (($argv[1] ?? null) === 'helper') {
    eval('namespace Illuminate\\Database\\Eloquent\\Concerns; function array_merge(...$arguments) { return \\array_merge(...$arguments); }');
    if (ModelPrimitiveCastRecipe::guard(new ReflectionClass(PrimitiveCastProbe::class), 'hits', 'integer', true) !== null) {
        throw new RuntimeException('Existing helper incorrectly accepted.');
    }

    if (isset($argv[2])) {
        $configuration = new Configuration($argv[2], output: '.elide-helper', passes: ['models'], intrinsics: ['framework.stock-helpers']);
        Project::load($configuration, false);
        $manifest = (new Compiler)->run($configuration);
        if (count(array_filter($manifest['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'models' && $diagnostic->status === 'fallback' && $diagnostic->symbol === 'PrimitiveCastMetric')) !== 1) {
            throw new RuntimeException('Existing cast helper did not decline model transformation.');
        }
    }

    return;
}
if (($argv[1] ?? null) === 'child') {
    $root = $argv[2];
    $mode = $argv[3];
    if (($argv[4] ?? null) === 'early') {
        eval('namespace Illuminate\\Database\\Eloquent\\Concerns; function array_merge(...$arguments) { $GLOBALS[\'primitiveMergeCalls\'] = ($GLOBALS[\'primitiveMergeCalls\'] ?? 0) + 1; return \\array_merge(...$arguments); }');
    }
    require $root.'/'.$mode.'.php';
    $model = new PrimitiveCastMetric;
    if (($argv[4] ?? null) === 'late') {
        $cache = new ReflectionProperty(Model::class, 'castTypeCache');
        $cache->setValue(null, ['integer' => 'integer']);
        $model->setRawAttributes(['hits' => '12']);
        $first = $model->hits;
        eval('namespace Illuminate\\Database\\Eloquent\\Concerns; function array_merge(...$arguments) { $GLOBALS[\'primitiveMergeCalls\'] = ($GLOBALS[\'primitiveMergeCalls\'] ?? 0) + 1; return \\array_merge(...$arguments); }');
        echo json_encode([$first, $model->hits, $GLOBALS['primitiveMergeCalls'] ?? 0], JSON_THROW_ON_ERROR);

        return;
    }
    $cache = new ReflectionProperty(Model::class, 'castTypeCache');
    $casts = new ReflectionProperty(Model::class, 'casts');
    $primitive = new ReflectionProperty(Model::class, 'primitiveCastTypes');
    $originalPrimitive = $primitive->getValue();
    $cache->setValue(null, []);
    $events = [];
    spl_autoload_register(static function ($name) use (&$events) {
        $events[] = $name;
    });
    $results = [];
    $errors = [];
    set_error_handler(static function ($level, $message) use (&$errors) {
        $errors[] = [$level, $message];

        return true;
    });
    $read = static function () use ($model): array {
        $result = [];
        foreach (['hits', 'enabled', 'label', 'score'] as $key) {
            try {
                $result[$key] = $model->getAttribute($key);
            } catch (Throwable $error) {
                $result[$key] = [$error::class, $error->getMessage()];
            }
        }

        return $result;
    };
    $model->setRawAttributes(['hits' => '12', 'enabled' => '0', 'label' => 42, 'score' => '4.5']);
    $results[] = $read();
    $results[] = $read();
    $results[] = $cache->getValue();
    $model->setKeyName('hits')->setKeyType('string')->setIncrementing(true);
    $results[] = $read();
    $model->setKeyName([]);
    $results[] = $read();
    $model->setIncrementing(false);
    $results[] = $read();
    $model->setKeyName('id')->setIncrementing(true);
    $model->mergeCasts(['hits' => 'string']);
    $results[] = $read();
    $model->mergeCasts(['hits' => 'integer']);
    $cache->setValue(null, ['integer' => 'string', 'boolean' => 'integer', 'string' => 'boolean', 'float' => 'integer']);
    $results[] = $read();
    $cache->setValue(null, []);
    $model->setRawAttributes(['hits' => null, 'enabled' => null, 'label' => null, 'score' => null]);
    $results[] = $read();
    $primitive->setValue(null, []);
    $results[] = $read();
    $primitive->setValue(null, $originalPrimitive);
    $model->exists = true;
    $model->wasRecentlyCreated = false;
    Model::preventAccessingMissingAttributes(true);
    $model->setRawAttributes([]);
    $results[] = $read();
    Model::preventAccessingMissingAttributes(false);
    $raw = '19';
    $model->setRawAttributes(['hits' => &$raw]);
    $results[] = $model->hits;
    $raw = '23';
    $results[] = $model->hits;
    $casts->setValue($model, new ArrayObject(['hits' => 'integer']));
    $results[] = $read();
    $casts->setValue($model, ['hits' => 'integer']);
    $cache->setValue(null, new ArrayObject(['integer' => 'string']));
    $results[] = $read();
    $derived = new DerivedPrimitiveCastMetric;
    $derived->setRawAttributes(['hits' => '12']);
    $results[] = $derived->hits;
    restore_error_handler();
    if ($mode === 'compiled' && ($GLOBALS['primitiveCastFastHits'] ?? 0) < 4) {
        throw new RuntimeException('The primitive cast path did not activate.');
    }
    if ($mode === 'integrated') {
        $method = new ReflectionMethod($model, 'getAttribute');
        $statics = $method->getStaticVariables();
        if ($method->getFileName() !== $root.'/.elide/source/app/Metric.php' || ($statics['__elidePrimitiveCastHelpersWarm'] ?? false) !== true) {
            throw new RuntimeException('Integrated primitive cast path did not activate.');
        }
    }
    if ($mode === 'helper-integrated' && (new ReflectionMethod($model, 'getAttribute'))->getDeclaringClass()->getName() !== Model::class) {
        throw new RuntimeException('Existing helper model did not retain native dispatch.');
    }
    echo json_encode([$results, $events, $errors, $GLOBALS['primitiveMergeCalls'] ?? 0], JSON_THROW_ON_ERROR);

    return;
}

$root = sys_get_temp_dir().'/elide-model-primitive-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
$run = static function (array $arguments): string {
    $process = proc_open([PHP_BINARY, __FILE__, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $err !== '') {
        throw new RuntimeException('Primitive cast child failed: '.$out.$err);
    }

    return $out;
};
try {
    $reflection = new ReflectionClass(PrimitiveCastProbe::class);
    $predicates = [];
    foreach (['hits' => 'integer', 'enabled' => 'boolean', 'label' => 'string', 'score' => 'float'] as $key => $cast) {
        $predicate = ModelPrimitiveCastRecipe::guard($reflection, $key, $cast, true);
        if ($predicate === null) {
            echo "SKIP: installed SDK primitive-cast protocol is unsupported.\n";

            return;
        }
        $predicates[$key] = $predicate;
    }
    foreach ([[$reflection, 'hits', 'integer', false], [$reflection, 'hits', 'array', true], [$reflection, 'unknown', 'integer', true], [new ReflectionClass(PrimitiveCastOverrideProbe::class), 'hits', 'integer', true]] as $arguments) {
        if (ModelPrimitiveCastRecipe::guard(...$arguments) !== null) {
            throw new RuntimeException('Unsupported primitive specialization accepted.');
        }
    }
    if (PHP_VERSION_ID >= 80400) {
        eval('class HookedPrimitiveCastProbe extends PrimitiveCastProbe { public string $marker = "x" { get => $this->marker; } }');
        if (ModelPrimitiveCastRecipe::guard(new ReflectionClass('HookedPrimitiveCastProbe'), 'hits', 'integer', true) !== null) {
            throw new RuntimeException('Hooked model storage accepted.');
        }
    }
    $source = <<<'SOURCE'
<?php
class PrimitiveCastMetric extends \Illuminate\Database\Eloquent\Model
{
    protected $casts = ['hits' => 'integer', 'enabled' => 'boolean', 'label' => 'string', 'score' => 'float'];
    __RECIPE__
}
class DerivedPrimitiveCastMetric extends PrimitiveCastMetric
{
    public function getHitsAttribute($value) { return 'derived-'.$value; }
}
SOURCE;
    $body = 'public function getAttribute($key) { static $__elidePrimitiveCastHelpersWarm; if (static::class !== self::class || $this->classCastCache !== [] || $this->attributeCastCache !== []) { return parent::getAttribute($key); }';
    foreach (['hits' => '(int) $value', 'enabled' => '(bool) $value', 'label' => '(string) $value', 'score' => '$this->fromFloat($value)'] as $key => $expression) {
        $type = ['hits' => 'integer', 'enabled' => 'boolean', 'label' => 'string', 'score' => 'float'][$key];
        $body .= 'if ($key === '.var_export($key, true).' && \\array_key_exists($key, $this->attributes) && '.$predicates[$key].') { $value = $this->attributes[$key]; if ($value === null && ! \\in_array('.var_export($type, true).', static::$primitiveCastTypes, true)) { return parent::getAttribute($key); } $GLOBALS[\'primitiveCastFastHits\'] = ($GLOBALS[\'primitiveCastFastHits\'] ?? 0) + 1; return $value === null ? null : '.$expression.'; }';
    }
    $body .= 'return parent::getAttribute($key); }';
    Filesystem::write($root.'/native.php', str_replace('__RECIPE__', '', $source));
    Filesystem::write($root.'/compiled.php', str_replace('__RECIPE__', $body, $source));
    $expected = $run(['child', $root, 'native']);
    $actual = $run(['child', $root, 'compiled']);
    if ($expected !== $actual) {
        throw new RuntimeException('Primitive cast differential mismatch: '.json_encode([$expected, $actual]));
    }
    Filesystem::write($root.'/app/Metric.php', str_replace('__RECIPE__', '', $source));
    $package = dirname(__DIR__);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function($class) { if (in_array($class, [\'PrimitiveCastMetric\', \'DerivedPrimitiveCastMetric\'], true)) { require_once __DIR__.\'/../app/Metric.php\'; } });');
    $configuration = new Configuration($root, passes: ['models'], intrinsics: ['framework.stock-helpers']);
    Project::load($configuration, false);
    (new Compiler)->run($configuration);
    Filesystem::write($root.'/integrated.php', '<?php require __DIR__.\'/vendor/autoload.php\'; require __DIR__.\'/.elide/autoload.php\';');
    Filesystem::write($root.'/helper-integrated.php', '<?php require __DIR__.\'/vendor/autoload.php\'; require __DIR__.\'/.elide-helper/autoload.php\';');
    if ($run(['child', $root, 'integrated']) !== $expected) {
        throw new RuntimeException('Full ModelPass primitive integration mismatch.');
    }
    $late = $run(['child', $root, 'native', 'late']);
    if ($late !== $run(['child', $root, 'compiled', 'late']) || $late !== $run(['child', $root, 'integrated', 'late'])) {
        throw new RuntimeException('Late helper fallback changed native first-call binding.');
    }
    $run(['helper', $root]);
    if ($run(['child', $root, 'native', 'early']) !== $run(['child', $root, 'helper-integrated', 'early'])) {
        throw new RuntimeException('Existing helper fallback changed native helper effects.');
    }
    echo "PASS: live casts/key policy/cache corruption, cold autoload, null/missing strictness, references, helper rejection, hooks and subclasses.\n";
} finally {
    Filesystem::remove($root);
}
