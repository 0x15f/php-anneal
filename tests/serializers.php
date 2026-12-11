<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$package = dirname(__DIR__);
$root = sys_get_temp_dir().'/anneal-serializers-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
function serializerChild(array $command): array
{
    if (ini_get('opcache.enable_cli')) {
        $command = [$command[0], '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0',
            '-d', 'opcache.jit='.ini_get('opcache.jit'), '-d', 'opcache.jit_buffer_size='.ini_get('opcache.jit_buffer_size'), ...array_slice($command, 1)];
    }
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out, $err];
}
try {
    Filesystem::write($root.'/app/Score.php', <<<'PHP'
<?php
namespace SerializerFixture;
function config(...$arguments) { throw new \RuntimeException('Application namespace config intercepted generated internals.'); }
function get_object_vars(...$arguments) { throw new \RuntimeException('Application namespace get_object_vars intercepted generated internals.'); }
function array_key_exists(...$arguments) { throw new \RuntimeException('Application namespace array_key_exists intercepted generated internals.'); }
class Score extends \Spatie\LaravelData\Data
{
    public function __construct(public int $id, public string $displayName, public ?float $score = null) {}
}
class DerivedScore extends Score { public bool $extra = true; }
class Payload extends \Spatie\LaravelData\Data
{
    public function __construct(public array $values, public ?array $optional = null) {}
}
class DocumentedPayload extends \Spatie\LaravelData\Data
{
    /** @var Score[] */
    public array $values = [];
}
class ConstructorDocumentedPayload extends \Spatie\LaravelData\Data
{
    /** @param Score[] $values */
    public function __construct(public array $values) {}
}
/** @property Score[] $values */
class ClassDocumentedPayload extends \Spatie\LaravelData\Data
{
    public function __construct(public array $values) {}
}
class CachedMapping extends \Spatie\LaravelData\Data { public function __construct(public string $displayName) {} }
class CustomWrapping extends \Spatie\LaravelData\Data {
    public function __construct(public string $name) {}
    public function defaultWrap(): string { $GLOBALS['wrapCalls'] = ($GLOBALS['wrapCalls'] ?? 0) + 1; return 'payload'; }
}
class Mapped extends \Spatie\LaravelData\Data
{
    public function __construct(#[\Spatie\LaravelData\Attributes\MapOutputName('wire')] public string $name) {}
}
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('SerializerFixture\\', true).')) { require_once __DIR__.\'/../app/Score.php\'; } });');
    $config = new Configuration($root, passes: ['serializers'], intrinsics: ['data.plain']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    if (count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'serializers' && $d->status === 'compiled')) !== 4) {
        throw new RuntimeException('Plain scalar Data eligibility failed.');
    }
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
if (($argv[1] ?? '') === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
$app = new \Illuminate\Foundation\Application(__DIR__);
$app->instance('env', 'testing');
$dataConfig = dirname((new ReflectionClass(\Spatie\LaravelData\Data::class))->getFileName(), 2).'/config/data.php';
$app->instance('config', new \Illuminate\Config\Repository(['data' => require $dataConfig]));
$app->register(\Spatie\LaravelData\LaravelDataServiceProvider::class);
$app->boot();
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
if (ini_get('opcache.enable_cli') && ! ($status['opcache_enabled'] ?? false)) { throw new RuntimeException('Requested OPcache is inactive.'); }
if (ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0' && ! in_array(ini_get('opcache.jit'), ['', '0', 'off', 'disable'], true) && ! ($status['jit']['on'] ?? false)) { throw new RuntimeException('Requested JIT is inactive.'); }
$warm = new SerializerFixture\Payload(['a' => [1, 2]]);
for ($i = 0; $i < 512; $i++) { $warm->toArray(); }
$results = [];
$probe = new SerializerFixture\Score(0, 'Probe');
$probe->toArray();
if (($argv[1] ?? '') === 'compiled') {
    if ((new ReflectionMethod($probe, 'toArray'))->getFileName() !== __DIR__.'/.anneal/source/app/Score.php'
        || ! \Anneal\Runtime\SerializerPolicy::accepts(\Anneal\Runtime\SerializerPolicy::config(), $probe::class, ['id', 'displayName', 'score'], get_object_vars($probe))) {
        throw new RuntimeException('Plain serializer fast path was not activated.');
    }
}

foreach ([SerializerFixture\Score::class, SerializerFixture\DerivedScore::class] as $class) {
    $d = new $class(1, 'Ada', 0.5); $results[] = $d->toArray();
    $results[] = $d->only('displayName')->toArray();
    $d = new $class(2, 'Grace');
    $calls = 0;
    $d->additional(['extraValue' => function () use (&$calls) { return ++$calls; }]);
    $results[] = $d->toArray(); $results[] = $calls;
    $app['config']->set('data.name_mapping_strategy.output', \Spatie\LaravelData\Mappers\SnakeCaseMapper::class);
    $results[] = (new $class(3, 'Lin'))->toArray();
    $app['config']->set('data.name_mapping_strategy.output', null);
}
$results[] = (new SerializerFixture\Mapped('mapped'))->toArray();
$results[] = (new SerializerFixture\CustomWrapping('wrapped'))->toArray();
if ($GLOBALS['wrapCalls'] !== 1) { throw new RuntimeException('Custom default wrapping callback was bypassed or repeated.'); }
$payload = new SerializerFixture\Payload(['nested' => [1, true, null], 'name' => 'Ada']);
$results[] = $payload->toArray();
$results[] = $payload->only('values.nested')->toArray();
$payload = new SerializerFixture\Payload(['name' => 'Ada'], []);
$results[] = $payload->toArray();
$payload->values['name'] = 'Grace';
$results[] = $payload->toArray();
$app['config']->set('data.features.cast_and_transform_iterables', true);
$payload = new SerializerFixture\Payload([new SerializerFixture\Score(9, 'Nested')]);
$results[] = $payload->toArray();
$app['config']->set('data.features.cast_and_transform_iterables', false);
$documented = new SerializerFixture\DocumentedPayload;
$documented->values = [new SerializerFixture\Score(10, 'Documented')];
$results[] = $documented->toArray();
$nested = new SerializerFixture\Score(11, 'Annotation');
foreach ([new SerializerFixture\ConstructorDocumentedPayload([$nested]), new SerializerFixture\ClassDocumentedPayload([$nested])] as $documented) {
    $row = $documented->toArray();
    if (! is_array($row['values'][0])) { throw new RuntimeException('Data element annotations were not exercised.'); }
    $results[] = $row;
}
$app['config']->set('data.name_mapping_strategy.output', \Spatie\LaravelData\Mappers\SnakeCaseMapper::class);
(new SerializerFixture\CachedMapping('Before'))->toArray();
$app['config']->set('data.name_mapping_strategy.output', null);
$cachedMapping = (new SerializerFixture\CachedMapping('After'))->toArray();
if ($cachedMapping !== ['display_name' => 'After']) { throw new RuntimeException('Cached output mapper was ignored.'); }
$results[] = $cachedMapping;
$effective = $app->make(\Spatie\LaravelData\Support\DataConfig::class);
$metadata = $effective->getDataClass(SerializerFixture\Score::class);
$originalSelection = $metadata->transformationFields;
$selected = new \Spatie\LaravelData\Support\DataStructureProperty;
$selected->setResolved(['displayName' => null]);
$metadata->transformationFields = $selected;
$filtered = (new SerializerFixture\Score(43, 'Selection'))->toArray();
if ($filtered !== ['displayName' => 'Selection']) { throw new RuntimeException('Effective cached field selection was ignored.'); }
$results[] = $filtered;
$metadata->transformationFields = $originalSelection;
$savedTransformers = iterator_to_array($effective->transformers);
$effective->transformers->add('int', new class implements \Spatie\LaravelData\Transformers\Transformer {
    public function transform(\Spatie\LaravelData\Support\DataProperty $property, mixed $value, \Spatie\LaravelData\Support\Transformation\TransformationContext $context): mixed { return 'wire-'.$value; }
});
$registered = (new SerializerFixture\Score(42, 'Registry'))->toArray();
if ($registered['id'] !== 'wire-42') { throw new RuntimeException('Effective transformer registry was ignored.'); }
$results[] = $registered;
(new ReflectionProperty(\Spatie\LaravelData\Support\Transformation\GlobalTransformersCollection::class, 'transformers'))->setValue($effective->transformers, $savedTransformers);
$container = \Spatie\LaravelData\Support\DataContainer::get();
$oldResolver = $container->transformedDataResolver();
$weakResolver = WeakReference::create($oldResolver);
unset($oldResolver);
$container->reset();
gc_collect_cycles();
if ($weakResolver->get() !== null) { throw new RuntimeException('Serializer policy retained an old resolver.'); }
$app->bind(\Spatie\LaravelData\Resolvers\TransformedDataResolver::class, function ($app) {
    $app['config']->set('data.throw_when_max_transformation_depth_reached', false);
    $GLOBALS['serializerFactories'] = ($GLOBALS['serializerFactories'] ?? 0) + 1;
    if ((new ReflectionProperty(\Spatie\LaravelData\Data::class, '_dataContext'))->getValue($GLOBALS['customDto']) !== null) { throw new RuntimeException('Custom resolver factory moved after data context initialization.'); }
    return new class($app->make(\Spatie\LaravelData\Support\DataConfig::class), $app->make(\Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver::class)) extends \Spatie\LaravelData\Resolvers\TransformedDataResolver {
        public function execute(\Spatie\LaravelData\Contracts\BaseData&\Spatie\LaravelData\Contracts\TransformableData $data, \Spatie\LaravelData\Support\Transformation\TransformationContext $context): array { return ['custom' => $data->id, 'throw' => $context->throwWhenMaxDepthReached]; }
    };
});
$app['config']->set('data.throw_when_max_transformation_depth_reached', true);
$GLOBALS['customDto'] = new SerializerFixture\Score(44, 'Custom');
$custom = $GLOBALS['customDto']->toArray();
if ($custom !== ['custom' => 44, 'throw' => true] || $GLOBALS['serializerFactories'] !== 1) { throw new RuntimeException('Custom serializer resolver policy was bypassed or resolved repeatedly.'); }
$results[] = $custom;
$hotCustom = $GLOBALS['customDto']->toArray();
if ($hotCustom !== ['custom' => 44, 'throw' => false] || $GLOBALS['serializerFactories'] !== 1) { throw new RuntimeException('Warm custom resolver was bypassed or frozen.'); }
$results[] = $hotCustom;
$container->reset();
$app->bind(\Spatie\LaravelData\Resolvers\TransformedDataResolver::class, \Spatie\LaravelData\Resolvers\TransformedDataResolver::class);
$app->bind(\Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver::class, function () {
    return new class extends \Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver {
        public function execute(\Spatie\LaravelData\Contracts\BaseData $data, \Spatie\LaravelData\Support\DataClass $dataClass, \Spatie\LaravelData\Support\Transformation\TransformationContext $context): array { $GLOBALS['visibleCalls'] = ($GLOBALS['visibleCalls'] ?? 0) + 1; return ['displayName' => null]; }
    };
});
$visibleDto = new SerializerFixture\Score(45, 'Visible');
$visible = $visibleDto->toArray();
if ($visible !== ['displayName' => 'Visible'] || $GLOBALS['visibleCalls'] !== 1) { throw new RuntimeException('Custom field visibility was bypassed or executed repeatedly.'); }
$results[] = $visible;
if ($visibleDto->toArray() !== $visible || $GLOBALS['visibleCalls'] !== 2) { throw new RuntimeException('Warm custom visibility was bypassed.'); }


echo json_encode($results, JSON_THROW_ON_ERROR);
PHP);
    [$code, $original, $error] = serializerChild([PHP_BINARY, $root.'/run.php']);
    if ($code !== 0) {
        throw new RuntimeException('Original serializer fixture failed: '.$error);
    }
    [$code, $compiled, $error] = serializerChild([PHP_BINARY, $root.'/run.php', 'compiled']);
    if ($code !== 0 || $original !== $compiled) {
        throw new RuntimeException('Serializer parity failed: '.$error);
    }
    echo "PASS: scalar/array DTOs, live iterable policy, nested-array partials, documented-element fallback, effective transformers/metadata/mapping, custom resolver/visibility pipelines, resolver lifetime, partials, additional-data callbacks and attribute fallback.\n";
} finally {
    Filesystem::remove($root);
}
