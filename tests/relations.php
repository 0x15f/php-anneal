<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;
use RelationFixture\Record;

function relationChild(string $script, bool $compiled, bool $shadow = false): array
{
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.($option === 'opcache.file_update_protection' ? '0' : ini_get($option))];
    }
    $process = proc_open([...$command, $script, $compiled ? 'compiled' : 'native', $shadow ? 'shadow' : 'late'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

$root = sys_get_temp_dir().'/anneal-relations-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Record.php', <<<'SOURCE'
<?php
namespace RelationFixture;
class MemoryRelation extends \Illuminate\Database\Eloquent\Relations\Relation
{
    public function __construct($parent) {
        $builder = (new \Illuminate\Database\Eloquent\Builder((new \Illuminate\Database\Connection(null))->query()))->setModel($parent);
        parent::__construct($builder, $parent);
    }
    public function addConstraints() {}
    public function addEagerConstraints(array $models) {}
    public function initRelation(array $models, $relation) { return $models; }
    public function match(array $models, \Illuminate\Database\Eloquent\Collection $results, $relation) { return $models; }
    public function getResults() { return (object) ['id' => 7]; }
}
class Record extends \Illuminate\Database\Eloquent\Model
{
    public static int $factories = 0;
    public function item(): MemoryRelation { self::$factories++; return new MemoryRelation($this); }
    public function nullable(): ?MemoryRelation { return null; }
    public function save(array $options = []): MemoryRelation { throw new \RuntimeException('Base method collision was treated as a relation.'); }
}
class CustomRecord extends Record
{
    public int $checks = 0;
    public function isRelation($key) { $this->checks++; return parent::isRelation($key); }
}
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('RelationFixture\\', true).')) { require_once __DIR__.\'/../app/Record.php\'; } });');
    $config = new Configuration($root, passes: ['models']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $compiled = array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'models' && $d->status === 'compiled' && $d->symbol === 'RelationFixture\Record::$item');
    if (count($compiled) !== 1 || Record::$factories !== 0) {
        throw new RuntimeException('Typed relation was not compiled without invoking its factory.');
    }
    Filesystem::write($root.'/helpers.php', <<<'SOURCE'
<?php
namespace Illuminate\Database\Eloquent\Concerns;
function method_exists($object, $method): bool { $GLOBALS['relationHelperCalls']++; return \method_exists($object, $method); }
SOURCE);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$GLOBALS['relationHelperCalls'] = 0;
if (($argv[2] ?? '') === 'shadow') { require __DIR__.'/helpers.php'; }
if ($argv[1] === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
if (ini_get('opcache.enable_cli') && ! ($status['opcache_enabled'] ?? false)) { throw new RuntimeException('Requested OPcache is inactive.'); }
if (ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0' && ! in_array(ini_get('opcache.jit'), ['', '0', 'off', 'disable'], true) && ! ($status['jit']['on'] ?? false)) { throw new RuntimeException('Requested JIT is inactive.'); }
$results = [];
foreach ([RelationFixture\Record::class, RelationFixture\CustomRecord::class] as $class) {
    $m = new $class;
    $first = $m->item;
    $results[] = [$first->id, $first === $m->item];
    $m->setRelation('item', (object) ['id' => 9]);
    $results[] = $m->item->id;
    $m->unsetRelation('item');
    $results[] = $m->item->id;
    $m->setRawAttributes(['item' => 'raw']);
    $results[] = $m->item;
    $m->mergeCasts(['item' => 'integer']);
    $m->setRawAttributes(['item' => '12']);
    $results[] = $m->item;
    $results[] = $m->save;
    try { $m->nullable; } catch (LogicException $error) { $results[] = [$error::class, $error->getMessage()]; }
    if ($m instanceof RelationFixture\CustomRecord) { $results[] = $m->checks; }
}
$m = new RelationFixture\Record;
$m->exists = true;
$m->preventsLazyLoading = true;
$violations = [];
\Illuminate\Database\Eloquent\Model::handleLazyLoadingViolationUsing(static function ($model, $key, ...$rest) use (&$violations) { $violations[] = $key; });
$results[] = $m->item->id;
$results[] = $m->item->id;
$results[] = $violations;
\Illuminate\Database\Eloquent\Model::handleLazyLoadingViolationUsing(null);
$m->unsetRelation('item');
try { $m->item; throw new RuntimeException('Missing lazy-loading violation.'); }
catch (\Illuminate\Database\LazyLoadingViolationException $error) { $results[] = [$error::class, $error->getMessage()]; }
$m->setRelation('item', null);
$results[] = $m->item;
$results[] = RelationFixture\Record::$factories;
$hot = new RelationFixture\Record;
$hot->setRelation('item', (object) ['id' => 10]);
for ($i = 0; $i < 512; $i++) { $hot->item; }
$hot->setRelation('item', (object) ['id' => 11]);
$results[] = $hot->item->id;
require_once __DIR__.'/helpers.php';
$GLOBALS['relationHelperCalls'] = 0;
$results[] = $hot->item->id;
$results[] = $GLOBALS['relationHelperCalls'];
echo json_encode($results, JSON_THROW_ON_ERROR);
SOURCE);
    [$code, $native, $error] = relationChild($root.'/run.php', false);
    if ($code !== 0) {
        throw new RuntimeException('Native relation fixture failed: '.$error);
    }
    [$code, $generated, $error] = relationChild($root.'/run.php', true);
    if ($code !== 0 || $native !== $generated) {
        throw new RuntimeException('Relation parity failed: '.$error.' native='.$native.' generated='.$generated);
    }
    $values = json_decode($native, true, flags: JSON_THROW_ON_ERROR);
    if (array_slice($values, 0, 6) !== [[7, true], 9, 7, 'raw', 12, null] || array_slice($values, -3) !== [11, 11, 0]) {
        throw new RuntimeException('Relation controls were not exercised: '.$native);
    }
    [$nativeCode, $shadowNative, $nativeError] = relationChild($root.'/run.php', false, true);
    [$compiledCode, $shadowCompiled, $compiledError] = relationChild($root.'/run.php', true, true);
    if ($nativeCode !== 0 || $compiledCode !== 0 || $shadowNative !== $shadowCompiled
        || array_slice(json_decode($shadowNative, true, flags: JSON_THROW_ON_ERROR), -3) !== [11, 11, 3]) {
        throw new RuntimeException('Framework namespace helper fallback diverged: '.$nativeError.$compiledError);
    }
    echo "PASS: typed relation lookup, attribute/cast precedence, relation-cache identity/mutation, custom classification, base-method collisions, nullable errors and lazy-loading policy.\n";
} finally {
    Filesystem::remove($root);
}
