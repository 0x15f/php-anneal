<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

function receiverChild(array $command): array
{
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

function receiverHasPath(array $nodes, string $function, string $helper): bool
{
    $finder = new NodeFinder;
    foreach ($finder->findInstanceOf($nodes, Node\Stmt\Function_::class) as $candidate) {
        if ($candidate->name->toString() !== $function) {
            continue;
        }

        return $finder->findFirst($candidate->stmts, static fn ($node) => $node instanceof Node\Expr\StaticCall
            && $node->class instanceof Node\Name && $node->class->toString() === $helper) !== null;
    }

    throw new RuntimeException('Receiver fixture function is missing.');
}

$root = sys_get_temp_dir().'/anneal-receivers-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    Filesystem::write($root.'/app/Types.php', <<<'PHP'
<?php
namespace ReceiverFixture;
use Illuminate\Database\Eloquent\Builder;
class PlainModel extends \Illuminate\Database\Eloquent\Model { protected $table = 'items'; }
class Counter {
    use \Illuminate\Support\Traits\Macroable;
    public function __construct(private int $base = 5) {}
}
class OtherCounter {
    use \Illuminate\Support\Traits\Macroable;
    public function __construct(private int $base = 11) {}
}
class ReferenceCounter extends Counter {
    public function add(int &$number): int { $number += 100; return $number; }
}
class ReferenceBuilder extends Builder {
    public function selectRaw(&$expression, array $bindings = []) { $expression = 'reference'; return $this; }
}
class LexicalCalls {
    private function selectRaw(string &$value): string { $value = 'query-mutated'; return 'private-query'; }
    private function add(int &$value): int { $value *= 10; return $value; }
    public function query(Builder $builder): array {
        $swap = function () use (&$builder) { $builder = $this; };
        $swap(); $value = 'before'; $result = $builder->selectRaw($value); return [$result, $value];
    }
    public function macro(Counter $counter): array {
        $swap = function () use (&$counter) { $counter = $this; };
        $swap(); $value = 3; $result = $counter->add($value); return [$result, $value];
    }
}
function register(): void {
    Counter::macro('add', function (int $number): int { return $this->base + $number; });
    OtherCounter::macro('add', function (int $number): int { return $this->base + $number; });
}
function choose(bool $other): Counter|OtherCounter { return $other ? new OtherCounter : new Counter; }
function factoryAlias(bool $other): int { $counter = choose($other); $alias = $counter; return $alias->add(3); }
function localNew(): int { $counter = new Counter(7); $alias = $counter; return $alias->add(3); }
function closureAliases(Counter $counter): array {
    $arrow = fn () => $counter->add(3);
    $closure = function () use ($counter) { $alias = $counter; return $alias->add(4); };
    return [$arrow(), $closure()];
}
function macroReference(Counter $counter): array { $value = 3; $result = $counter->add($value); return [$result, $value]; }
function queryFactory(Builder $query): Builder { return $query; }
function queryAlias(Builder $query): array { $alias = $query; $alias->selectRaw('1 AS n'); return [$alias === $query, $alias->toSql()]; }
function queryFactoryAlias(Builder $query): string { $alias = queryFactory($query); $alias->selectRaw('2 AS n'); return $alias->toSql(); }
function queryNew(Builder $query): string {
    $local = new Builder($query->getQuery()); $local->setModel($query->getModel());
    $local->selectRaw('3 AS n'); return $local->toSql();
}
function queryReference(Builder $query): string { $value = 'before'; $query->selectRaw($value); return $value; }
function sink(&$value): string { $value = 'replaced'; return 'called'; }
function argumentPosition(Builder $query): string { return sink($query->selectRaw('4 AS n')); }
function directReference(Builder $query): bool { $alias =& $query->selectRaw('5 AS n'); return $alias === $query; }
function &referenceReturn(Builder $query) { return $query->selectRaw('6 AS n'); }
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('ReceiverFixture\\', true).')) { require_once __DIR__.\'/../app/Types.php\'; } });');
    $config = new Configuration($root, passes: ['macros', 'eloquent'], intrinsics: ['macros.static']);
    Project::load($config, false);
    (new Compiler)->run($config);
    $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse(file_get_contents($root.'/.anneal/source/app/Types.php'));
    foreach (['factoryAlias', 'localNew', 'closureAliases', 'macroReference'] as $function) {
        if (! receiverHasPath($nodes, $function, 'Anneal\Generated\MacroDispatch')) {
            throw new RuntimeException('Missing compiled macro receiver path: '.$function);
        }
    }
    foreach (['queryAlias', 'queryFactoryAlias', 'queryNew', 'queryReference'] as $function) {
        if (! receiverHasPath($nodes, $function, 'Anneal\Generated\EloquentDispatch')) {
            throw new RuntimeException('Missing compiled query receiver path: '.$function);
        }
    }
    foreach (['argumentPosition', 'directReference', 'referenceReturn'] as $function) {
        if (receiverHasPath($nodes, $function, 'Anneal\Generated\EloquentDispatch')) {
            throw new RuntimeException('Reference-sensitive call syntax was replaced: '.$function);
        }
    }
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
if (($argv[1] ?? '') === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
function builder(string $type = \Illuminate\Database\Eloquent\Builder::class) {
    return (new $type((new \Illuminate\Database\Connection(null))->query()))->setModel(new ReceiverFixture\PlainModel);
}
$warnings = [];
set_error_handler(static function ($level, $message) use (&$warnings) { $warnings[] = [$level, $message]; return true; });
class_exists(ReceiverFixture\Counter::class);
ReceiverFixture\register();
$results[] = ReceiverFixture\factoryAlias(false);
$results[] = ReceiverFixture\factoryAlias(true);
$results[] = ReceiverFixture\localNew();
$results[] = ReceiverFixture\closureAliases(new ReceiverFixture\Counter);
$results[] = ReceiverFixture\macroReference(new ReceiverFixture\ReferenceCounter);
$results[] = (new ReceiverFixture\LexicalCalls)->macro(new ReceiverFixture\Counter);
$results[] = ReceiverFixture\queryAlias(builder());
$results[] = ReceiverFixture\queryFactoryAlias(builder());
$results[] = ReceiverFixture\queryNew(builder());
$results[] = ReceiverFixture\queryReference(builder(ReceiverFixture\ReferenceBuilder::class));
$results[] = (new ReceiverFixture\LexicalCalls)->query(builder());
$results[] = ReceiverFixture\argumentPosition(builder());
$results[] = ReceiverFixture\directReference(builder());
$ref =& ReceiverFixture\referenceReturn(builder());
$results[] = $ref->toSql();
restore_error_handler();
echo json_encode([$results, $warnings], JSON_THROW_ON_ERROR);
PHP);
    [$code, $original, $error] = receiverChild([PHP_BINARY, $root.'/run.php']);
    if ($code !== 0) {
        throw new RuntimeException('Original receiver fixture failed: '.$error);
    }
    [$code, $compiled, $error] = receiverChild([PHP_BINARY, $root.'/run.php', 'compiled']);
    if ($code !== 0 || $original !== $compiled) {
        throw new RuntimeException('Receiver scope/reference parity differs: '.$error.' original='.$original.' compiled='.$compiled);
    }
    [$values, $warnings] = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    if (array_slice($values, 0, 6) !== [8, 14, 10, [8, 9], [103, 103], [30, 30]]
        || $values[9] !== 'reference' || $values[10] !== ['private-query', 'query-mutated'] || count($warnings) !== 3) {
        throw new RuntimeException('Receiver control did not exercise reference/scope behavior.');
    }
    echo "PASS: local/new/factory/closure receiver hints, union candidates, lexical fallbacks, subclass references and reference-sensitive syntax.\n";
} finally {
    Filesystem::remove($root);
}
