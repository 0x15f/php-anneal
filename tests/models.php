<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;
use ModelFixture\MoneyCast;

$package = dirname(__DIR__);
$root = sys_get_temp_dir().'/elide-models-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
function child(array $command): array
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
    Filesystem::write($root.'/app/Metric.php', <<<'PHP'
<?php
namespace ModelFixture;
function array_key_exists(...$arguments) { throw new \RuntimeException('Application namespace array_key_exists intercepted generated internals.'); }
function in_array(...$arguments) { throw new \RuntimeException('Application namespace in_array intercepted generated internals.'); }
class Metric extends \Illuminate\Database\Eloquent\Model
{
    protected $casts = ['hits' => 'integer', 'enabled' => 'boolean', 'label' => 'string', 'score' => 'float', 'payload' => 'array', 'tags' => 'json', 'metadata' => 'object', 'records' => 'collection'];
}
class CustomDecoderMetric extends Metric
{
    public function fromJson($value, $asObject = false) { return $asObject ? (object) ['custom' => $value] : ['custom' => $value]; }
    public function fromFloat($value) { return 123.0; }
}
class DateMetric extends Metric
{
    protected $dateFormat = 'Y-m-d H:i:s';
    protected $casts = ['day' => 'date', 'instant' => 'datetime', 'frozen_day' => 'immutable_date', 'frozen_instant' => 'immutable_datetime', 'epoch' => 'timestamp'];
}
class DateHelperMetric extends DateMetric
{
    public int $calls = 0;
    protected function asDateTime($value) { $this->calls++; return parent::asDateTime($value)->addDay(); }
}
class Money { public function __construct(public int $amount) {} }
class MoneyCast implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes
{
    public static int $constructed = 0;
    public function __construct() { self::$constructed++; }
    public function get($model, string $key, $value, array $attributes) { return new Money((int) $value); }
    public function set($model, string $key, $value, array $attributes) { return $value instanceof Money ? $value->amount : $value; }
}
class UncachedMoneyCast extends MoneyCast { public bool $withoutObjectCaching = true; }
class ScaleCast implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes
{
    public static bool $fail = false;
    public function __construct(public int $factor = 2) {}
    public function get($model, string $key, $value, array $attributes) { if (self::$fail) { throw new \RuntimeException('caster failed'); } return $value === null ? 'null@'.$this->factor : (int) $value * $this->factor; }
    public function set($model, string $key, $value, array $attributes) { return $value; }
}
class ScaleSpec implements \Illuminate\Contracts\Database\Eloquent\Castable
{
    public static int $factor = 4;
    public static function castUsing(array $arguments) { return new ScaleCast(self::$factor); }
}
class InboundCast implements \Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes
{
    public function set($model, string $key, $value, array $attributes) { return 'stored-'.$value; }
}
enum CastState: string { case Ready = 'ready'; }
class CustomCastMetric extends Metric
{
    protected $dateFormat = 'Y-m-d H:i:s';
    protected $casts = ['money' => MoneyCast::class, 'uncached' => UncachedMoneyCast::class, 'scaled' => ScaleCast::class.':3', 'spec' => ScaleSpec::class, 'inbound' => InboundCast::class, 'state' => CastState::class, 'secret' => 'encrypted:array', 'rounded' => 'decimal:2', 'formatted' => 'datetime:Y-m-d'];
}
class AccessorMetric extends \Illuminate\Database\Eloquent\Model
{
    public static int $factoryCalls = 0;
    public function getCaptionAttribute($value) { return $value.'!'; }
    public function getVirtualValueAttribute($value) { return $this->attributes['source'].'-virtual'; }
    public function getPriorityAttribute($value) { return 'traditional-'.$value; }
    protected function PRIORITY(): \Illuminate\Database\Eloquent\Casts\Attribute { throw new \RuntimeException('Traditional accessor lost precedence.'); }
    protected function summary(): \Illuminate\Database\Eloquent\Casts\Attribute {
        self::$factoryCalls++;
        $this->attributes['summary'] = 'changed';
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn ($value, $attributes) => $value.':'.$attributes['source']);
    }
    protected function setterOnly(): \Illuminate\Database\Eloquent\Casts\Attribute {
        self::$factoryCalls++;
        $this->attributes['setter_only'] = 'changed';
        return \Illuminate\Database\Eloquent\Casts\Attribute::set(fn ($value) => $value);
    }
    protected function wallet(): \Illuminate\Database\Eloquent\Casts\Attribute {
        self::$factoryCalls++;
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(get: fn ($value) => new Money((int) $value), set: fn ($value) => $value->amount);
    }
    protected function cachedLabel(): \Illuminate\Database\Eloquent\Casts\Attribute {
        self::$factoryCalls++;
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn ($value, $attributes) => $attributes['source'])->shouldCache();
    }
}
class DerivedMetric extends Metric
{
    public function getHitsAttribute($value) { return 100; }
}
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('ModelFixture\\', true).')) { require_once __DIR__.\'/../app/Metric.php\'; } });');
    $config = new Configuration($root, passes: ['models'], intrinsics: in_array('--stock-helpers', $argv, true) ? ['framework.stock-helpers'] : []);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $compiled = array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'models' && $d->status === 'compiled');
    if (count($compiled) < 3) {
        throw new RuntimeException('Native cast fields were not compiled.');
    }
    foreach (['score', 'payload', 'tags', 'metadata', 'records'] as $field) {
        if (count(array_filter($compiled, fn ($d) => $d->symbol === 'ModelFixture\\Metric::$'.$field)) !== 1) {
            throw new RuntimeException('Missing generated native cast: '.$field);
        }
    }
    foreach (['day', 'instant', 'frozen_day', 'frozen_instant', 'epoch'] as $field) {
        if (count(array_filter($compiled, fn ($d) => $d->symbol === 'ModelFixture\\DateMetric::$'.$field)) !== 1) {
            throw new RuntimeException('Missing generated date cast: '.$field);
        }
    }
    if (MoneyCast::$constructed !== 0) {
        throw new RuntimeException('Compilation instantiated a custom caster.');
    }
    foreach (['money', 'uncached', 'scaled', 'spec', 'inbound'] as $field) {
        if (count(array_filter($compiled, fn ($d) => $d->symbol === 'ModelFixture\\CustomCastMetric::$'.$field)) !== 1) {
            throw new RuntimeException('Missing compiled custom cast lookup: '.$field);
        }
    }
    foreach (['caption', 'virtual_value', 'summary', 'setter_only', 'wallet', 'cached_label'] as $field) {
        if (count(array_filter($compiled, fn ($d) => $d->symbol === 'ModelFixture\\AccessorMetric::$'.$field)) !== 1) {
            throw new RuntimeException('Missing compiled accessor: '.$field);
        }
    }
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
if (($argv[1] ?? '') === 'compiled') { require __DIR__.'/.elide/autoload.php'; }
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
if (ini_get('opcache.enable_cli') && ! ($status['opcache_enabled'] ?? false)) { throw new RuntimeException('Requested OPcache is inactive.'); }
if (ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0' && ! in_array(ini_get('opcache.jit'), ['', '0', 'off', 'disable'], true) && ! ($status['jit']['on'] ?? false)) { throw new RuntimeException('Requested JIT is inactive.'); }
$warm = new ModelFixture\Metric;
$warm->setRawAttributes(['score' => '4.5', 'payload' => '{"a":1}', 'metadata' => '{"a":1}', 'records' => '[1]']);
for ($i = 0; $i < 512; $i++) { $warm->score; $warm->payload; $warm->metadata; $warm->records; }
$results = [];
foreach ([ModelFixture\Metric::class, ModelFixture\DerivedMetric::class] as $class) {
    $m = new $class;
    $m->setRawAttributes(['hits' => '12', 'enabled' => '0', 'label' => 42]);
    $results[] = [$m->hits, $m->enabled, $m->label, $m->getAttributes()];
    $m->mergeCasts(['hits' => 'string']);
    $results[] = [$m->hits, $m->enabled];
    $m->setRawAttributes(['hits' => null, 'enabled' => null, 'label' => null]);
    $results[] = [$m->hits, $m->enabled, $m->label];
    $m->setRawAttributes([]);
    $results[] = [$m->hits, $m->enabled, $m->label];
}
foreach ([ModelFixture\Metric::class, ModelFixture\CustomDecoderMetric::class] as $class) {
    $m = new $class;
    foreach (['4.5', 'Infinity', '-Infinity', 'NaN', null] as $score) {
        $m->setRawAttributes(['score' => $score, 'payload' => '{"a":1}', 'tags' => '["b"]', 'metadata' => '{"c":2}', 'records' => '[3,4]']);
        $results[] = [var_export($m->score, true), $m->payload, $m->tags, $m->metadata, $m->records->all(), $m->records !== $m->records];
    }
    $m->setRawAttributes(['payload' => '', 'metadata' => '', 'records' => '', 'tags' => '{bad']);
    $results[] = [$m->payload, $m->metadata, $m->records->all(), $m->tags];
    $m->mergeCasts(['payload' => 'object']);
    $m->setRawAttributes(['payload' => '{"changed":true}']);
    $results[] = $m->payload;
}
$m = new ModelFixture\Metric;
$m->setRawAttributes(['payload' => '{"a":1}', 'metadata' => '{"b":2}', 'records' => '[3]']);
\Illuminate\Database\Eloquent\Casts\Json::decodeUsing(static fn ($value, $associative) => $associative ? ['live' => $value] : (object) ['live' => $value]);
$results[] = [$m->payload, $m->metadata, $m->records->all()];
\Illuminate\Database\Eloquent\Casts\Json::decodeUsing(static fn () => throw new RuntimeException('decoder failed'));
try { $m->payload; } catch (RuntimeException $error) { $results[] = $error->getMessage(); }
\Illuminate\Database\Eloquent\Casts\Json::decodeUsing(null);
$results[] = $m->payload;
foreach ([ModelFixture\DateMetric::class, ModelFixture\DateHelperMetric::class] as $class) {
    $m = new $class;
    foreach (['UTC', 'America/New_York'] as $timezone) {
        date_default_timezone_set($timezone);
        foreach (['2024-05-06 12:34:56', 1700000000, null] as $raw) {
            $m->setRawAttributes(array_fill_keys(['day', 'instant', 'frozen_day', 'frozen_instant', 'epoch'], $raw));
            $row = [];
            foreach (['day', 'instant', 'frozen_day', 'frozen_instant', 'epoch'] as $field) {
                $value = $m->$field;
                $row[$field] = $value instanceof DateTimeInterface ? [$value::class, $value->format('Y-m-d H:i:sP')] : $value;
                if ($raw !== null && str_starts_with($field, 'frozen_') && ! $value instanceof DateTimeImmutable) { throw new RuntimeException('Immutable cast did not return an immutable date.'); }
            }
            $results[] = $row;
        }
    }
    $m->setDateFormat('d/m/Y H:i:s');
    $m->setRawAttributes(['instant' => '06/05/2024 12:34:56']);
    $results[] = $m->instant->format('Y-m-d H:i:sP');
    $m->mergeCasts(['instant' => 'string']);
    $results[] = $m->instant;
    if ($m instanceof ModelFixture\DateHelperMetric) { $results[] = $m->calls; }
}
$accessor = new ModelFixture\AccessorMetric;
$accessor->setRawAttributes(['caption' => 'raw', 'source' => 'alpha', 'priority' => 'base', 'summary' => 'before', 'setter_only' => 'before', 'wallet' => 5]);
$accessorValues = [$accessor->caption, $accessor->virtual_value, $accessor->priority, $accessor->getAttribute('PRIORITY'), $accessor->summary, $accessor->setter_only];
if ($accessorValues !== ['raw!', 'alpha-virtual', 'traditional-base', 'traditional-', 'before:alpha', 'before']) { throw new RuntimeException('Accessor precedence or raw-value timing control failed.'); }
$results[] = [$accessorValues, ModelFixture\AccessorMetric::$factoryCalls];
$results[] = [$accessor->summary, $accessor->setter_only, ModelFixture\AccessorMetric::$factoryCalls];
$wallet = $accessor->wallet;
$results[] = [$wallet === $accessor->wallet, $wallet->amount];
$wallet->amount = 8;
$results[] = $accessor->getAttributes()['wallet'];
$accessor->setRawAttributes(['source' => 'alpha']);
$first = $accessor->cached_label;
$accessor->source = 'beta';
$results[] = [$first, $accessor->cached_label, ModelFixture\AccessorMetric::$factoryCalls];
$accessor->setRawAttributes(['source' => 'gamma']);
$results[] = $accessor->cached_label;
$encrypter = new \Illuminate\Encryption\Encrypter(str_repeat('x', 32), 'AES-256-CBC');
\Illuminate\Database\Eloquent\Model::encryptUsing($encrypter);
$generic = new ModelFixture\CustomCastMetric;
$generic->setRawAttributes(['state' => 'ready', 'secret' => $encrypter->encrypt('{"a":1}', false), 'rounded' => '1.236', 'formatted' => '2024-05-06 12:34:56']);
$genericValues = [$generic->state->value, $generic->secret, $generic->rounded, $generic->formatted->format('Y-m-d')];
if ($genericValues !== ['ready', ['a' => 1], '1.24', '2024-05-06']) { throw new RuntimeException('Other cast pipeline controls were not exercised.'); }
$results[] = $genericValues;
\Illuminate\Database\Eloquent\Model::encryptUsing(new \Illuminate\Encryption\Encrypter(str_repeat('y', 32), 'AES-256-CBC'));
try { $generic->secret; throw new RuntimeException('Expected changed-key decryption failure.'); }
catch (\Illuminate\Contracts\Encryption\DecryptException $error) { $results[] = $error->getMessage(); }
\Illuminate\Database\Eloquent\Model::encryptUsing($encrypter);
$results[] = $generic->secret;
$m = new ModelFixture\CustomCastMetric;
$m->setRawAttributes(['scaled' => '5', 'spec' => '5', 'inbound' => 'raw', 'money' => '7', 'uncached' => '8']);
$results[] = [$m->scaled, $m->spec, $m->inbound];
ModelFixture\ScaleSpec::$factor = 6;
$results[] = $m->spec;
$m->setRawAttributes(['scaled' => null, 'inbound' => null]);
$results[] = [$m->scaled, $m->inbound];
$m->setRawAttributes(['money' => '7', 'uncached' => '8']);
$money = $m->money;
$results[] = [$money === $m->money, $money->amount];
$money->amount = 9;
$results[] = $m->getAttributes()['money'];
$m->setRawAttributes(['uncached' => '8']);
$results[] = [$m->uncached !== $m->uncached, $m->uncached->amount];
$m->inbound = 'value';
$results[] = $m->inbound;
$m->setRawAttributes(['scaled' => '5']);
ModelFixture\ScaleCast::$fail = true;
try { $m->scaled; } catch (RuntimeException $error) { $results[] = $error->getMessage(); }
ModelFixture\ScaleCast::$fail = false;
$results[] = $m->scaled;
$m->mergeCasts(['scaled' => 'string']);
$results[] = $m->scaled;
date_default_timezone_set('UTC');
echo json_encode($results, JSON_THROW_ON_ERROR);
PHP);
    [$a, $original, $error] = child([PHP_BINARY, $root.'/run.php']);
    if ($a !== 0) {
        throw new RuntimeException('Original model fixture failed: '.$error);
    }
    [$b, $generated, $error] = child([PHP_BINARY, $root.'/run.php', 'compiled']);
    if ($b !== 0 || $original !== $generated) {
        throw new RuntimeException('Compiled model parity failed: '.$error);
    }
    $values = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    if (array_slice($values, -10) !== [[15, 20, 'raw'], 30, ['null@3', null], [true, 7], 9, [true, 8], 'stored-value', 'caster failed', 15, '5']) {
        throw new RuntimeException('Custom caster controls were not exercised.');
    }
    echo "PASS: scalar/float/JSON/object/collection/date casts, live timezones/date formats and date-helper overrides, traditional/Attribute accessors, raw capture, precedence, accessor factories/cache/writeback, live custom decoders/casters, caster arguments/factories/nulls/caching/writeback/failures, decoder failures, registry changes and null/missing/subclass parity.\n";
} finally {
    Filesystem::remove($root);
}
