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
class Mapped extends \Spatie\LaravelData\Data
{
    public function __construct(#[\Spatie\LaravelData\Attributes\MapOutputName('wire')] public string $name) {}
}
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('SerializerFixture\\', true).')) { require_once __DIR__.\'/../app/Score.php\'; } });');
    $config = new Configuration($root, passes: ['serializers'], intrinsics: ['data.plain']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    if (count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'serializers' && $d->status === 'compiled')) !== 3) {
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
    echo "PASS: scalar/array DTOs, live iterable policy, nested-array partials, documented-element fallback, partials, additional-data callbacks, mapping, subclasses and attribute fallback.\n";
} finally {
    Filesystem::remove($root);
}
