<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

class PlainModel extends Model
{
    protected $table = 'items';
}
class ScopedModel extends PlainModel
{
    public function scopeSelectRaw(Builder $builder, $expression): Builder
    {
        $builder->getQuery()->selectRaw('5 AS scoped');

        return $builder;
    }
}
class CustomBuilder extends Builder
{
    public function selectRaw($expression, array $bindings = [])
    {
        $this->getQuery()->selectRaw('7 AS subclass');

        return $this;
    }
}
class ObservingScopeModel extends ScopedModel
{
    public int $checks = 0;

    public function hasNamedScope($scope)
    {
        $this->checks++;

        return parent::hasNamedScope($scope);
    }
}

$root = sys_get_temp_dir().'/anneal-dispatch-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
$count = 0;
function expectDispatch(bool $ok, string $message): void
{
    global $count;
    $count++;
    if (! $ok) {
        throw new RuntimeException($message);
    }
}
function query(?Model $model = null, string $type = Builder::class): Builder
{
    return (new $type((new Connection(null))->query()))->setModel($model ?? new PlainModel);
}
try {
    Filesystem::write($root.'/app/functions.php', <<<'PHP'
<?php
namespace DispatchFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
function select(Builder $builder) { return $builder->selectRaw('1 AS n'); }
function sql(Builder $builder) { return $builder->toSql(); }
function raw() { return DB::raw('2'); }
function managerMacro() { return DB::fixtureMacro('x'); }
PHP);
    $manifest = (new Compiler)->run(new Configuration($root, passes: ['eloquent', 'facades', 'managers']));
    expectDispatch(count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'eloquent' && $d->status === 'compiled')) === 2, 'Typed builder sites compiled');
    require $root.'/.anneal/autoload.php';
    require $root.'/.anneal/source/app/functions.php';
    $builder = query();
    expectDispatch(DispatchFixture\select($builder) === $builder, 'Fluent builder identity');
    expectDispatch($builder->toSql() === 'select 1 AS n from "items"', 'Forwarded query SQL');
    $builder = query();
    $builder->withGlobalScope('tenant', fn ($q) => $q->where('tenant_id', '=', 3));
    expectDispatch(DispatchFixture\sql($builder) === $builder->toSql(), 'Passthrough applies scopes');
    $local = query();
    $local->macro('selectRaw', function ($builder, $expression) {
        $builder->getQuery()->selectRaw('9 AS local');

        return $builder;
    });
    DispatchFixture\select($local);
    expectDispatch(str_contains($local->toSql(), '9 AS local'), 'Local macro fallback');
    $scoped = query(new ScopedModel);
    DispatchFixture\select($scoped);
    expectDispatch(str_contains($scoped->toSql(), '5 AS scoped'), 'Named scope fallback');
    $observer = new ObservingScopeModel;
    DispatchFixture\select(query($observer));
    expectDispatch($observer->checks === 1, 'Custom scope checks are not invoked twice by fallback');
    $mutated = query();
    (Closure::bind(function () {
        $this->passthru[] = 'selectraw';
    }, $mutated, Builder::class))();
    expectDispatch(DispatchFixture\select($mutated) instanceof Illuminate\Database\Query\Builder, 'Mutated forwarding tables retain original dispatch');
    $custom = query(type: CustomBuilder::class);
    DispatchFixture\select($custom);
    expectDispatch(str_contains($custom->toSql(), '7 AS subclass'), 'Subclass override fallback');
    Builder::macro('selectRaw', function ($expression) {
        $this->getQuery()->selectRaw('11 AS global');

        return $this;
    });
    $global = query();
    DispatchFixture\select($global);
    expectDispatch(str_contains($global->toSql(), '11 AS global'), 'Global macro fallback');

    $app = new Container;
    $app->instance('config', new Repository(['database' => ['default' => 'test', 'connections' => ['test' => ['driver' => 'sqlite', 'database' => ':memory:']]]]));
    $manager = new DatabaseManager($app, new ConnectionFactory($app));
    $app->instance('db', $manager);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $expression = DispatchFixture\raw();
    expectDispatch($expression->getValue($manager->connection()->getQueryGrammar()) === '2', 'Database manager specialization');
    DatabaseManager::macro('raw', fn ($value) => 'macro:'.$value);
    expectDispatch(DispatchFixture\raw() === 'macro:2', 'Manager macro precedence');
    DatabaseManager::macro('fixtureMacro', fn ($value) => 'fixture:'.$value);
    expectDispatch(DispatchFixture\managerMacro() === 'fixture:x', 'Manager-only macro fallback');
    DatabaseManager::flushMacros();
    echo "PASS: $count dispatch checks.\n";
} finally {
    Filesystem::remove($root);
}
