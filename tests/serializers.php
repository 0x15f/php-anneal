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
class Score extends \Spatie\LaravelData\Data
{
    public function __construct(public int $id, public string $displayName, public ?float $score = null) {}
}
class DerivedScore extends Score { public bool $extra = true; }
class Mapped extends \Spatie\LaravelData\Data
{
    public function __construct(#[\Spatie\LaravelData\Attributes\MapOutputName('wire')] public string $name) {}
}
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('SerializerFixture\\', true).')) { require_once __DIR__.\'/../app/Score.php\'; } });');
    $config = new Configuration($root, passes: ['serializers'], intrinsics: ['data.plain']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    if (count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'serializers' && $d->status === 'compiled')) !== 2) {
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
    echo "PASS: scalar DTOs, partials, additional-data callbacks, mapping, subclasses and attribute fallback.\n";
} finally {
    Filesystem::remove($root);
}
