<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

function nativeSerializerChild(string $script, string $mode, bool $ignoreArguments): array
{
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $process = proc_open([...$command, '-d', 'zend.exception_ignore_args='.($ignoreArguments ? '1' : '0'), '-d', 'opcache.file_update_protection=0', $script, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

$scope = in_array('--scope', $argv, true);
$stock = in_array('--stock-helpers', $argv, true);
$root = sys_get_temp_dir().'/anneal-native-data-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Types.php', <<<'SOURCE'
<?php declare(strict_types=1);
namespace NativeDataFixture;
function config(...$arguments) { throw new \RuntimeException('Application helper intercepted native recipe.'); }
enum Status: string { case Ready = 'ready'; }
class Child extends \Spatie\LaravelData\Data { public function __construct(public string $name) {} }
class Envelope extends \Spatie\LaravelData\Data {
    /** @param Child[] $children */
    public function __construct(public Child $child, public string $later, public ?Child $nullable = null, public array $children = [], public Status $status = Status::Ready, public ?\DateTimeImmutable $created = null) {}
}
class Mapped extends \Spatie\LaravelData\Data {
    public function __construct(#[\Spatie\LaravelData\Attributes\MapOutputName('wire')] public Child $child) {}
}
class EffectChild extends Child {
    public function transform(null|\Spatie\LaravelData\Support\Transformation\TransformationContextFactory|\Spatie\LaravelData\Support\Transformation\TransformationContext $context = null): array {
        if ($context instanceof \Spatie\LaravelData\Support\Transformation\TransformationContext) { $GLOBALS['events'][] = ['child', $context->depth, $context->transformValues, $context->mapPropertyNames, $context->wrapExecutionType->name, $context->throwWhenMaxDepthReached]; }
        $GLOBALS['parent']->later = 'changed';
        return parent::transform($context);
    }
}
class ObservedTransformer implements \Spatie\LaravelData\Transformers\Transformer {
    public function __construct() { $GLOBALS['attributeConstructors'] = ($GLOBALS['attributeConstructors'] ?? 0) + 1; }
    public function transform(\Spatie\LaravelData\Support\DataProperty $property, mixed $value, \Spatie\LaravelData\Support\Transformation\TransformationContext $context): mixed { return $value; }
    public function __destruct() { $GLOBALS['lifecycle'][] = 'destroy'; }
}
class Dropper extends \Spatie\LaravelData\Data {
    public function transform(null|\Spatie\LaravelData\Support\Transformation\TransformationContextFactory|\Spatie\LaravelData\Support\Transformation\TransformationContext $context = null): array {
        if ($GLOBALS['dropMetadata'] ?? false) { $metadata = \app(\Spatie\LaravelData\Support\DataConfig::class)->getDataClass($GLOBALS['lifetimeClass'] ?? Lifetime::class); $metadata->properties->forget('later'); foreach ($metadata->constructorMethod->parameters as $key => $parameter) { if ($parameter->name === 'later') { $metadata->constructorMethod->parameters->forget($key); } } }
        if ($GLOBALS['throwField'] ?? false) { throw new \RuntimeException('field-failure'); } return ['drop' => true];
    }
}
class Lifetime extends \Spatie\LaravelData\Data {
    public function __construct(public Dropper $child, #[\Spatie\LaravelData\Attributes\WithTransformer(ObservedTransformer::class)] public string $later) {}
    public function with(): array { $GLOBALS['lifecycle'][] = 'append'; return []; }
}
class TracedContext extends \Spatie\LaravelData\Support\Transformation\TransformationContext {
    public int $marker = 0;
    public function __clone(): void { parent::__clone(); $this->marker = ++$GLOBALS['contextClones']; }
    public function __destruct() { $GLOBALS['lifecycle'][] = 'ctx-'.$this->marker; }
}
class LifetimeFailure extends \Spatie\LaravelData\Data {
    public function __construct(public Dropper $child, #[\Spatie\LaravelData\Attributes\WithTransformer(ObservedTransformer::class)] public string $later, public Child $unused) {}
    public function with(): array { $GLOBALS['lifecycle'][] = 'unexpected-append'; return []; }
}
class Contextual extends \Spatie\LaravelData\Data {
    public function __construct(public string $name) {}
    public function defaultWrap(): string { $GLOBALS['events'][] = 'wrap'; return 'payload'; }
}
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'NativeDataFixture\\\\\')) { require_once __DIR__.\'/../app/Types.php\'; } });');
    $config = new Configuration($root, passes: ['serializers'], intrinsics: [$scope ? 'data.scope' : 'data.native', ...($stock ? ['framework.stock-helpers'] : [])]);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    foreach ([['data.plain', 'data.native'], ['data.plain', 'data.scope'], ['data.native', 'data.scope']] as $contracts) {
        try {
            new Configuration($root, intrinsics: $contracts);
            throw new RuntimeException('Ambiguous Data contracts were accepted.');
        } catch (InvalidArgumentException $error) {
            if (! str_contains($error->getMessage(), 'Choose one Data')) {
                throw $error;
            }
        }
    }

    $compiled = array_filter($manifest['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'serializers' && $diagnostic->status === 'compiled');
    if (count($compiled) !== ($scope ? 8 : 6)) {
        throw new RuntimeException('Native Data plans did not compile: '.json_encode($manifest['diagnostics']));
    }
    if (isset($GLOBALS['events']) || isset($GLOBALS['attributeConstructors'])) {
        throw new RuntimeException('Compiler executed Data callbacks.');
    }
    Filesystem::write($root.'/vendor-helper.php', '<?php namespace Spatie\\LaravelData\\Resolvers; function array_key_exists($key, $array) { return \\array_key_exists($key, $array); }');
    Filesystem::write($root.'/stock.php', '<?php return '.var_export($stock, true).';');
    Filesystem::write($root.'/scope.php', '<?php return '.var_export($scope, true).';');
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] !== 'native';
$scope = require __DIR__.'/scope.php';
$stock = require __DIR__.'/stock.php';
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; }
$app = new \Illuminate\Foundation\Application(__DIR__);
$app->instance('env', 'testing');
$dataConfig = dirname((new ReflectionClass(\Spatie\LaravelData\Data::class))->getFileName(), 2).'/config/data.php';
$app->instance('config', new \Illuminate\Config\Repository(['data' => require $dataConfig]));
$app->register(\Spatie\LaravelData\LaravelDataServiceProvider::class); $app->boot();
$GLOBALS['events'] = [];
$child = new NativeDataFixture\Child('one');
$parent = new NativeDataFixture\Envelope($child, 'original', children: [new NativeDataFixture\Child('two')], created: new DateTimeImmutable('2024-01-02T03:04:05+00:00'));
$results = [$parent->toArray(), $parent->only('child.name')->toArray()];
$parent = new NativeDataFixture\Envelope(new NativeDataFixture\EffectChild('effect'), 'original');
$GLOBALS['parent'] = $parent;
$results[] = $parent->toArray();
if ($results[2]['later'] !== 'changed' || $GLOBALS['events'][0][1] !== 1) { throw new RuntimeException('Child context/mutation controls were not exercised.'); }
$results[] = $GLOBALS['events'];
$results[] = (new NativeDataFixture\Mapped($child))->toArray();
$results[] = $parent->all();
$results[] = $parent->transform(\Spatie\LaravelData\Support\Transformation\TransformationContextFactory::create()->only('later'));
$app['config']->set('data.max_transformation_depth', 1);
$app['config']->set('data.throw_when_max_transformation_depth_reached', false);
$results[] = (new NativeDataFixture\Envelope($child, 'depth'))->toArray();
$app['config']->set('data.throw_when_max_transformation_depth_reached', true);
try { (new NativeDataFixture\Envelope($child, 'depth'))->toArray(); throw new LogicException('Expected depth failure.'); }
catch (\Spatie\LaravelData\Exceptions\MaxTransformationDepthReached $error) { $results[] = $error::class; }
$app['config']->set('data.max_transformation_depth', null);
$app['config']->set('data.throw_when_max_transformation_depth_reached', '1');
$results[] = (new NativeDataFixture\Contextual('weak-mode'))->toArray();
$app['config']->set('data.throw_when_max_transformation_depth_reached', true);
$warm = new NativeDataFixture\Envelope($child, 'warm');
for ($i = 0; $i < 512; $i++) { $warm->toArray(); }
if ($compiled) {
    if ($scope) {
        if ((new ReflectionMethod($warm, 'transform'))->getDeclaringClass()->getName() !== \Spatie\LaravelData\Data::class) { throw new RuntimeException('Scope backend changed DTO method ownership.'); }
        if ((new ReflectionClass(\Spatie\LaravelData\Resolvers\TransformedDataResolver::class))->getFileName() !== __DIR__.'/.anneal/framework/TransformedDataResolver.php') { throw new RuntimeException('Scoped resolver was not activated.'); }
        \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal');
    } elseif ((new ReflectionMethod($warm, 'transform'))->getFileName() !== __DIR__.'/.anneal/source/app/Types.php'
        || \Anneal\Generated\SerializerPlans::$definition !== true) { throw new RuntimeException('Native serializer path was not activated.'); }
    $metadata = $app->make(\Spatie\LaravelData\Support\DataConfig::class)->getDataClass($warm::class);
    if (\Anneal\Runtime\SerializerFields::snapshot($metadata, ['child', 'later', 'nullable', 'children', 'status', 'created'], \Anneal\Generated\SerializerPlans::SHAPES) === null) { throw new RuntimeException('Unrolled metadata plan did not activate.'); }
}
$results[] = $warm->toArray();
// Field order determines unrolling. Property identity and names remain live native inputs.
$metadata = $app->make(\Spatie\LaravelData\Support\DataConfig::class)->getDataClass($warm::class);
$originalProperty = $metadata->properties->get('later');
foreach (['later', 'nullable'] as $propertyName) {
    $arguments = [];
    foreach ((new ReflectionClass($originalProperty))->getConstructor()->getParameters() as $parameter) {
        $arguments[$parameter->getName()] = $parameter->getName() === 'name' ? $propertyName : $originalProperty->{$parameter->getName()};
    }
    $replacement = new class(...$arguments) extends \Spatie\LaravelData\Support\DataProperty {};
    $metadata->properties->put('later', $replacement);
    if ($compiled && (\Anneal\Generated\SerializerPlans::$shapes !== true || \Anneal\Runtime\SerializerFields::capture($metadata, ['child', 'later', 'nullable', 'children', 'status', 'created']) === null)) { throw new RuntimeException('Live property objects unnecessarily disabled unrolling.'); }
    $results[] = $warm->toArray();
}
$metadata->properties->put('later', $originalProperty);
unset($replacement, $arguments, $originalProperty);
if ((bool) ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0' && ! (opcache_get_status(false)['jit']['on'] ?? false)) { throw new RuntimeException('Requested JIT is not active.'); }
$released = new NativeDataFixture\Child('released');
$released->toArray(); $weakData = WeakReference::create($released); unset($released); gc_collect_cycles();
if ($weakData->get() !== null) { throw new RuntimeException('Generated serializer retained a DTO.'); }
$GLOBALS['lifecycle'] = [];
$lifetime = new NativeDataFixture\Lifetime(new NativeDataFixture\Dropper, 'last');
$lifetime->toArray();
$GLOBALS['lifecycle'] = []; $GLOBALS['dropMetadata'] = true;
$results[] = $lifetime->toArray();
if ($GLOBALS['lifecycle'] !== ['destroy', 'append']) { throw new RuntimeException('Metadata/transformer cleanup moved after append: '.json_encode($GLOBALS['lifecycle'])); }
$results[] = $GLOBALS['lifecycle'];
$GLOBALS['dropMetadata'] = false;
$failure = new NativeDataFixture\LifetimeFailure(new NativeDataFixture\Dropper, 'last', new NativeDataFixture\Child('unused'));
$failure->toArray();
$GLOBALS['lifecycle'] = []; $GLOBALS['dropMetadata'] = true; $GLOBALS['throwField'] = true; $GLOBALS['lifetimeClass'] = $failure::class;
$GLOBALS['contextClones'] = 0; $traceContext = new NativeDataFixture\TracedContext;
try { $failure->transform($traceContext); throw new LogicException('Expected field failure.'); }
catch (RuntimeException $fieldError) { if ($fieldError->getMessage() !== 'field-failure' || $GLOBALS['lifecycle'] !== ((bool) ini_get('zend.exception_ignore_args') ? ['ctx-3', 'destroy', 'ctx-1', 'ctx-2'] : ['destroy', 'ctx-2'])) { throw new RuntimeException('Exceptional field cleanup order changed: '.json_encode($GLOBALS['lifecycle'])); } }
$results[] = $GLOBALS['lifecycle']; $GLOBALS['throwField'] = false;

$container = \Spatie\LaravelData\Support\DataContainer::get();
$old = $container->transformedDataResolver(); $weakResolver = WeakReference::create($old); unset($old); $container->reset(); gc_collect_cycles();
if ($weakResolver->get() !== null) { throw new RuntimeException('Generated serializer retained a resolver.'); }
$app->bind(\Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver::class, function () {
    return new class extends \Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver {
        public function execute(\Spatie\LaravelData\Contracts\BaseData $data, \Spatie\LaravelData\Support\DataClass $metadata, \Spatie\LaravelData\Support\Transformation\TransformationContext $context): array {
            $fields = parent::execute($data, $metadata, $context);
            if ($data instanceof NativeDataFixture\Envelope) {
                $GLOBALS['visibilityCalls'] = ($GLOBALS['visibilityCalls'] ?? 0) + 1;
                $later = $metadata->properties->pull('later'); $metadata->properties->put('alias', $later);
            }
            return $fields;
        }
    };
});
$drift = new NativeDataFixture\Envelope($child, 'drift');
$results[] = $drift->toArray();
if ($GLOBALS['visibilityCalls'] !== 1 || array_key_last($results[array_key_last($results)]) !== 'later') { throw new RuntimeException('Schema drift repeated visibility or ignored native field order.'); }
$container->reset();
$app->bind(\Spatie\LaravelData\Resolvers\TransformedDataResolver::class, function ($app) {
    $GLOBALS['resolverFactories'] = ($GLOBALS['resolverFactories'] ?? 0) + 1;
    $app['config']->set('data.throw_when_max_transformation_depth_reached', false);
    return new class($app->make(\Spatie\LaravelData\Support\DataConfig::class), new \Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver) extends \Spatie\LaravelData\Resolvers\TransformedDataResolver {
        public function execute(\Spatie\LaravelData\Contracts\BaseData&\Spatie\LaravelData\Contracts\TransformableData $data, \Spatie\LaravelData\Support\Transformation\TransformationContext $context): array { return ['custom' => $context->throwWhenMaxDepthReached]; }
    };
});
$app['config']->set('data.throw_when_max_transformation_depth_reached', true);
$custom = new NativeDataFixture\Child('custom');
if ($custom->toArray() !== ['custom' => true] || $custom->toArray() !== ['custom' => false] || $GLOBALS['resolverFactories'] !== 1) { throw new RuntimeException('Custom resolver/context snapshot was changed.'); }
if ($compiled) {
    foreach ((new ReflectionClass(\Anneal\Generated\SerializerPlans::class))->getStaticProperties() as $value) {
        if ($value instanceof Closure && ((new ReflectionFunction($value))->getClosureThis() !== null || (new ReflectionFunction($value))->getStaticVariables() !== [])) { throw new RuntimeException('Serializer plan captured execution state.'); }
    }
}

$encoded = json_encode($results, JSON_THROW_ON_ERROR);
if ($argv[1] === 'sdk-helper') {
    $container->reset();
    $app->bind(\Spatie\LaravelData\Resolvers\TransformedDataResolver::class, fn ($app) => new \Spatie\LaravelData\Resolvers\TransformedDataResolver($app->make(\Spatie\LaravelData\Support\DataConfig::class), new \Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver));
    eval('namespace Spatie\\LaravelData\\Resolvers; function is_array($value) { return true; }');
    try { (new NativeDataFixture\Child('helper'))->toArray(); throw new RuntimeException('SDK helper substitution was accepted.'); }
    catch (LogicException $error) { if ($error->getMessage() !== 'Framework overlays require stock helper namespaces.') { throw $error; } }
    echo 'sdk-helper'; exit;
}
if ($compiled && ! $stock) {
    if ($scope) { $container->reset(); $app->bind(\Spatie\LaravelData\Resolvers\TransformedDataResolver::class, fn ($app) => new \Spatie\LaravelData\Resolvers\TransformedDataResolver($app->make(\Spatie\LaravelData\Support\DataConfig::class), new \Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver)); }
    require __DIR__.'/vendor-helper.php';
    try { $warm->toArray(); throw new RuntimeException('Unsupported vendor helper mutation was accepted.'); }
    catch (LogicException $contractError) { if ($contractError->getMessage() !== 'The data.native contract requires stock vendor helper namespaces.') { throw $contractError; } }
}
echo $encoded;
SOURCE);
    if ($scope && ! $stock) {
        [$code, $output, $error] = nativeSerializerChild($root.'/run.php', 'sdk-helper', false);
        if ($code !== 0 || $output !== 'sdk-helper' || $error !== '') {
            throw new RuntimeException('Copied SDK helper substitution guard failed: '.$output.$error);
        }
    }
    if ($scope) {
        Filesystem::write($root.'/overlay.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$mode = $argv[1];
$target = \Spatie\LaravelData\Resolvers\TransformedDataResolver::class;
$trait = 'Spatie\\LaravelData\\Resolvers\\Concerns\\ChecksTransformationDepth';
if ($mode === 'loaded') { class_exists($target); }
$seen = [];
spl_autoload_register(static function ($class) use ($trait, $mode, &$seen) {
    if ($class !== $trait) { return; }
    $seen[] = in_array(__DIR__.'/.anneal/framework/TransformedDataResolver.php', get_included_files(), true);
    if ($mode === 'substituted') { eval('namespace Spatie\\LaravelData\\Resolvers\\Concerns; trait ChecksTransformationDepth { public function syntheticMarker() {} }'); }
}, true, true);
try { require __DIR__.'/.anneal/autoload.php'; }
catch (RuntimeException $error) {
    if ($mode !== 'loaded' || $error->getMessage() !== 'Framework overlays must activate before their target classes are loaded.') { throw $error; }
    echo 'loaded'; exit;
}
if ($mode === 'loaded') { throw new RuntimeException('Already loaded SDK target was accepted.'); }
if (class_exists($target, false) || trait_exists($trait, false)) { throw new RuntimeException('Overlay activation eagerly loaded SDK declarations.'); }
class_exists($target);
$reflection = new ReflectionClass($target);
$generated = $reflection->getFileName() === __DIR__.'/.anneal/framework/TransformedDataResolver.php';
if ($seen !== [true] || $generated !== ($mode === 'stock')) { throw new RuntimeException('Trait loading order or substituted-trait fallback changed.'); }
if ($mode === 'stock') { \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal'); }
else {
    if (! $reflection->hasMethod('syntheticMarker')) { throw new RuntimeException('Original SDK did not retain substituted trait.'); }
    if (\Anneal\Runtime\DefinitionPlan::accepts($trait, [$trait => ['external' => 'missing', 'parent' => null, 'traits' => [], 'interfaces' => [], 'instantiable' => false]])) { throw new RuntimeException('Substituted trait was trusted.'); }
}
echo $mode;
SOURCE);
        foreach (['stock', 'substituted', 'loaded'] as $mode) {
            [$code, $output, $error] = nativeSerializerChild($root.'/overlay.php', $mode, false);
            if ($code !== 0 || $output !== $mode || $error !== '') {
                throw new RuntimeException('Framework overlay loading failed: '.$mode.' '.$output.$error);
            }
        }
    }
    foreach ([false, true] as $ignoreArguments) {
        [$nativeCode, $native, $nativeError] = nativeSerializerChild($root.'/run.php', 'native', $ignoreArguments);
        [$compiledCode, $result, $compiledError] = nativeSerializerChild($root.'/run.php', 'compiled', $ignoreArguments);
        if ($nativeCode !== 0 || $compiledCode !== 0 || $native !== $result || $nativeError !== '' || $compiledError !== '') {
            throw new RuntimeException('Native Data parity failed: '.$nativeError.$compiledError.' native='.$native.' compiled='.$result);
        }
    }
    echo "PASS: nested DTO field plans, child mutation/context, documented arrays, enums/dates, mapping, partials, depth, all/factories weak native source mode and both exception-argument settings.\n";
} finally {
    Filesystem::remove($root);
}
