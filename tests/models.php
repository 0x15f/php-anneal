<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$package = dirname(__DIR__);
$root = sys_get_temp_dir().'/anneal-models-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
function child(array $command): array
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
    Filesystem::write($root.'/app/Metric.php', <<<'PHP'
<?php
namespace ModelFixture;
class Metric extends \Illuminate\Database\Eloquent\Model
{
    protected $casts = ['hits' => 'integer', 'enabled' => 'boolean', 'label' => 'string'];
}
class DerivedMetric extends Metric
{
    public function getHitsAttribute($value) { return 100; }
}
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('ModelFixture\\', true).')) { require_once __DIR__.\'/../app/Metric.php\'; } });');
    $config = new Configuration($root, passes: ['models']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $compiled = array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'models' && $d->status === 'compiled');
    if (count($compiled) < 3) {
        throw new RuntimeException('Native cast fields were not compiled.');
    }
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
if (($argv[1] ?? '') === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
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
    echo "PASS: scalar casts, dynamic cast changes, null/missing fields and subclass accessor parity.\n";
} finally {
    Filesystem::remove($root);
}
