<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-dispatch-recipe-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/Framework.php';
require $argv[1];
function outcome(callable $callback): array {
    try { return ['value', $callback()]; }
    catch (Throwable $error) { return [$error::class, explode(', called in ', $error->getMessage())[0]]; }
}
$builder = new \Illuminate\Database\Eloquent\Builder;
if (($argv[2] ?? '') === 'static') {
    try { \Anneal\Compiler\EloquentRecipe::make('limit'); }
    catch (LogicException $error) { echo json_encode(['rejected', $builder->limit(), $builder->offset()], JSON_THROW_ON_ERROR); exit; }
    throw new RuntimeException('Dispatch-local static state was split across specializations.');
}
$recipe = \Anneal\Compiler\EloquentRecipe::make('limit');
file_put_contents(__DIR__.'/Generated.php', \Anneal\Compiler\EloquentPass::generate(['test' => $recipe]));
require __DIR__.'/Generated.php';
$call = \Anneal\Generated\EloquentDispatch::$test;
$original = outcome(fn () => $builder->limit('12'));
$compiled = outcome(fn () => $call($builder, ['12']));
if ($original !== $compiled) { throw new RuntimeException('Dispatch scalar mode or class/helper scope changed.'); }
$reflection = new ReflectionFunction($call);
$weak = WeakReference::create($builder);
unset($builder);
gc_collect_cycles();
if ($weak->get() !== null || $reflection->getClosureThis() !== null || $reflection->getStaticVariables() !== []) {
    throw new RuntimeException('Cached dispatch retains a receiver or captured execution state.');
}
echo json_encode($compiled, JSON_THROW_ON_ERROR);
PHP);
    foreach ([0, 1, 'static'] as $mode) {
        $body = $mode === 'static' ? 'static $count = 0; return ++$count;' : 'return [$method, $this->value, helper($parameters[0])];';
        Filesystem::write($root.'/Framework.php', '<?php declare(strict_types='.($mode === 1 ? '1' : '0').'); namespace Illuminate\Database\Eloquent; '
            .'function helper(int $value): int { return $value; } '
            .'class Builder { private int $value = 7; public function __call($method, $parameters) { '.$body.' } }');
        $pipes = [];
        $process = proc_open([PHP_BINARY, $root.'/run.php', dirname(__DIR__).'/vendor/autoload.php', (string) $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Independent dispatch recipe fixture failed: '.$error);
        }
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        if (($mode === 0 && $result !== ['value', ['limit', 7, 12]]) || ($mode === 1 && $result[0] !== TypeError::class)
            || ($mode === 'static' && $result !== ['rejected', 1, 2])) {
            throw new RuntimeException('Independent dispatch recipe control failed.');
        }
    }
    echo "PASS: dispatch body namespace/class scope, weak/strict scalars, stateless caching and static-state rejection.\n";
} finally {
    Filesystem::remove($root);
}
