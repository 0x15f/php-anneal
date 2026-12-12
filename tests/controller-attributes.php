<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

if (ini_get('opcache.enable_cli')) {
    $status = opcache_get_status(false);
    if (! ($status['opcache_enabled'] ?? false) || (ini_get('opcache.jit') === 'tracing' && ! ($status['jit']['on'] ?? false))) {
        throw new RuntimeException('Requested opcode cache/JIT was not active.');
    }
}

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Support\Filesystem;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Http\Request;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;

final class RouteAttributeLog
{
    public static array $events = [];

    public static array $parameters = [];

    public static function live(): int
    {
        return count(array_filter(self::$parameters, static fn ($weak) => $weak->get() !== null));
    }
}
final class RouteAttributePayload
{
    public static int $created = 0;

    public function __construct()
    {
        self::$created++;
    }
}
#[Attribute(Attribute::TARGET_METHOD)]
final class RouteMethodNote
{
    public static int $created = 0;

    public function __construct(public RouteAttributePayload $payload)
    {
        self::$created++;
    }
}
#[Attribute(Attribute::TARGET_PARAMETER)]
final class RouteValue implements ContextualAttribute
{
    public static int $created = 0;

    public function __construct(public string $label)
    {
        self::$created++;
    }

    public static function resolve(self $attribute, $container, ?ReflectionParameter $parameter = null): mixed
    {
        RouteAttributeLog::$events[] = ['resolve', $attribute->label, $parameter?->getName(), RouteAttributeLog::live()];
        if ($parameter !== null) {
            RouteAttributeLog::$parameters[] = WeakReference::create($parameter);
        }

        return match ($attribute->label) {
            'null' => null,
            'array' => [1, 2],
            default => $container->make('config')->get('prefix').'|'.$attribute->label,
        };
    }

    public static function after(self $attribute, $value): void
    {
        RouteAttributeLog::$events[] = ['after', $attribute->label, $value, RouteAttributeLog::live()];
    }
}
#[Attribute(Attribute::TARGET_PARAMETER)]
final class RouteNote
{
    public function __construct(public string $label) {}
}
final class RouteRecord
{
    public function __construct(public int $id = 1) {}
}
class RouteAttributedAction
{
    #[RouteMethodNote(new RouteAttributePayload)]
    public function show(#[RouteValue('name')] string $name, #[RouteValue('first')] string $first, RouteRecord $record, string $slug = 'index', #[RouteNote('tail')] string $tail = 'tail'): array
    {
        return [$name, $first, $record->id, $slug, $tail, RouteAttributeLog::live()];
    }

    #[RouteMethodNote(new RouteAttributePayload)]
    public static function work(string $value = 'static'): string
    {
        return $value;
    }

    public function defaults(#[RouteNote('object')] mixed $value = new RouteAttributePayload): array
    {
        return [is_object($value) ? $value::class : $value, RouteAttributePayload::$created, RouteAttributeLog::live()];
    }

    public function missing(RouteMissingPort $port): mixed
    {
        return $port;
    }

    public function nullable(#[RouteValue('null')] ?string $value = 'default'): mixed
    {
        return $value;
    }

    public function variadic(#[RouteValue('array')] array ...$values): array
    {
        return $values;
    }

    public function complex(#[RouteValue('array')] array|string $value): mixed
    {
        return $value;
    }

    public function reference(#[RouteValue('reference')] string &$value): string
    {
        $value .= '|changed';

        return $value;
    }

    #[Deprecated('legacy')]
    public function deprecated(): string
    {
        return 'legacy';
    }
}
final class RouteAttributedChild extends RouteAttributedAction {}
class RouteNativeDispatcher extends ControllerDispatcher
{
    public int $reflectiveCalls = 0;

    public function resolveMethodDependencies(array $parameters, ReflectionFunctionAbstract $reflector)
    {
        $this->reflectiveCalls++;

        $parameters = parent::resolveMethodDependencies($parameters, $reflector);
        $parameters[0] = 'custom';

        return $parameters;
    }
}

$root = sys_get_temp_dir().'/elide-controller-attributes-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    class_alias(RouteAttributedAction::class, 'RouteAlias@Plan');
    $manifest = (new Compiler)->run(new Configuration($root, classes: ['RouteAlias@Plan', RouteAttributedChild::class], passes: ['container', 'methods', 'controllers'], intrinsics: ['framework.stock-helpers']));
    if (RouteValue::$created !== 0 || RouteMethodNote::$created !== 0 || RouteAttributePayload::$created !== 0) {
        throw new RuntimeException('Attribute or default initializer executed during compilation.');
    }
    foreach (['show', 'defaults', 'nullable', 'variadic', 'complex', 'reference', 'deprecated'] as $method) {
        if (! array_filter($manifest['diagnostics'], static fn ($d) => $d->pass === 'controllers' && $d->status === 'compiled' && $d->symbol === RouteAttributedAction::class.'::'.$method)) {
            throw new RuntimeException('Attributed route did not compile: '.$method);
        }
    }
    foreach (['show', 'work', 'deprecated'] as $method) {
        if (! array_filter($manifest['diagnostics'], static fn ($d) => $d->pass === 'methods' && $d->status === 'compiled' && $d->symbol === RouteAttributedAction::class.'::'.$method)) {
            throw new RuntimeException('Annotated callable did not compile: '.$method);
        }
    }
    (new Compiler)->run(new Configuration($root, output: '.immutable', classes: [RouteAttributedAction::class], passes: ['controllers'], intrinsics: ['release.immutable']));
    Filesystem::write($root.'/fake.php', '<?php namespace Illuminate\\Routing; final class ControllerDispatcher {}');
    Filesystem::write($root.'/startup.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; require __DIR__.\'/fake.php\'; try { require __DIR__.\'/.immutable/autoload.php\'; } catch (RuntimeException $error) { if (str_contains($error->getMessage(), \'compiled framework definition\') && !class_exists(\'Elide\\\\Generated\\\\ControllerDispatcher\', false)) { echo \'rejected\'; exit; } throw $error; } throw new RuntimeException(\'Substituted final framework parent was accepted.\');');
    $pipes = [];
    $process = proc_open([PHP_BINARY, $root.'/startup.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $output !== 'rejected') {
        throw new RuntimeException('Framework parent preflight failed: '.$error);
    }
    require $root.'/.elide/autoload.php';
    $normal = new Container;
    $compiled = new Elide\Generated\Container;
    foreach ([$normal, $compiled] as $container) {
        $container->instance('config', new Repository(['prefix' => 'one']));
        $container->afterResolvingAttribute(RouteNote::class, static function ($attribute, $value): void {
            RouteAttributeLog::$events[] = ['note', $attribute->label, $value instanceof stdClass ? 'sentinel' : $value, RouteAttributeLog::live()];
        });
    }
    $dispatchers = [new ControllerDispatcher($normal), new Elide\Generated\ControllerDispatcher($compiled)];
    $warm = new Route(['GET'], '/', []);
    $warm->bind(Request::create('/'));
    $warm->setParameter('record', new RouteRecord(2));
    foreach ($dispatchers as $dispatcher) {
        for ($iteration = 0; $iteration < 512; $iteration++) {
            RouteAttributeLog::$events = [];
            RouteAttributeLog::$parameters = [];
            $dispatcher->dispatch($warm, new RouteAttributedAction, 'show');
        }
    }
    $cases = [
        [new RouteAttributedAction, 'show', ['record' => new RouteRecord(8), 'slug' => 'article']],
        [new RouteAttributedChild, 'show', ['record' => new RouteRecord(9)]],
        [new RouteAttributedAction, 'defaults', []],
        [new RouteAttributedAction, 'defaults', ['value' => 'given']],
        [new RouteAttributedAction, 'nullable', []],
        [new RouteAttributedAction, 'variadic', []],
        [new RouteAttributedAction, 'complex', []],
        [new RouteAttributedAction, 'reference', []],
    ];
    foreach (['one', 'two'] as $prefix) {
        foreach ([$normal, $compiled] as $container) {
            $container->make('config')->set('prefix', $prefix);
        }
        foreach ($cases as [$target, $method, $parameters]) {
            $results = [];
            foreach ($dispatchers as $index => $dispatcher) {
                RouteAttributeLog::$events = [];
                RouteAttributeLog::$parameters = [];
                RouteAttributePayload::$created = 0;
                $route = new Route(['GET'], '/', []);
                $route->bind(Request::create('/'));
                foreach ($parameters as $key => $value) {
                    $route->setParameter($key, $value);
                }
                $result = $dispatcher->dispatch($route, $target, $method);
                $results[] = [$result, RouteAttributeLog::$events, RouteAttributePayload::$created];
                if (RouteAttributeLog::live() !== 0) {
                    throw new RuntimeException('Route reflection metadata leaked.');
                }
            }
            if ($results[0] !== $results[1]) {
                throw new RuntimeException('Attributed route parity failed: '.$method.' '.json_encode($results));
            }
        }
    }
    $custom = [new RouteNativeDispatcher($normal), new class($compiled) extends Elide\Generated\ControllerDispatcher
    {
        public int $reflectiveCalls = 0;

        public function resolveMethodDependencies(array $parameters, ReflectionFunctionAbstract $reflector)
        {
            $this->reflectiveCalls++;
            $parameters = parent::resolveMethodDependencies($parameters, $reflector);
            $parameters[0] = 'custom';

            return $parameters;
        }
    }];
    $route = new Route(['GET'], '/', []);
    $route->bind(Request::create('/'));
    $route->setParameter('record', new RouteRecord(3));
    foreach ($custom as $dispatcher) {
        $value = $dispatcher->dispatch($route, new RouteAttributedAction, 'show');
        if ($dispatcher->reflectiveCalls !== 1 || $value[0] !== 'custom') {
            throw new RuntimeException('Custom route dependency pipeline was bypassed.');
        }
    }
    foreach ([$normal, $compiled] as $container) {
        $container->whenHasAttribute(RouteValue::class, static fn ($attribute) => 'replacement|'.$attribute->label);
    }
    foreach ($dispatchers as $dispatcher) {
        $route = new Route(['GET'], '/', []);
        $route->bind(Request::create('/'));
        $route->setParameter('record', new RouteRecord(6));
        $value = $dispatcher->dispatch($route, new RouteAttributedAction, 'show');
        if (array_slice($value, 0, 2) !== ['replacement|name', 'replacement|first']) {
            throw new RuntimeException('Route attribute handler rebinding was frozen.');
        }
    }
    $missing = [];
    foreach ($dispatchers as $index => $dispatcher) {
        $container = $index === 0 ? $normal : $compiled;
        $calls = 0;
        $container->bind('RouteMissingPort', static function () use (&$calls) {
            $calls++;

            return new stdClass;
        });
        $route = new Route(['GET'], '/', []);
        $route->bind(Request::create('/'));
        try {
            $dispatcher->dispatch($route, new RouteAttributedAction, 'missing');
        } catch (Throwable $error) {
            $missing[] = [$error::class, $error->getMessage(), $calls];
        }
    }
    if (count($missing) !== 2 || $missing[0] !== $missing[1] || $missing[0][0] !== ReflectionException::class || $missing[0][2] !== 0) {
        throw new RuntimeException('Route type lookup changed error ordering or invoked a binding early.');
    }
    $methodResults = [];
    foreach ([$normal, $compiled] as $container) {
        RouteAttributeLog::$events = [];
        RouteAttributeLog::$parameters = [];
        $value = $container->call([new RouteAttributedAction, 'show'], ['record' => new RouteRecord(4)]);
        $methodResults[] = [$value, RouteAttributeLog::$events, $container->call(RouteAttributedAction::class.'::work')];
    }
    if ($methodResults[0] !== $methodResults[1] || RouteMethodNote::$created !== 0) {
        throw new RuntimeException('Opaque method annotations changed injection or were instantiated.');
    }
    $warnings = [];
    foreach ([$normal, $compiled] as $container) {
        $captured = [];
        set_error_handler(static function ($number, $message) use (&$captured): bool {
            $captured[] = [$number, $message];

            return true;
        });
        try {
            $container->call([new RouteAttributedAction, 'deprecated']);
        } finally {
            restore_error_handler();
        }
        $warnings[] = $captured;
    }
    if ($warnings[0] !== $warnings[1]) {
        throw new RuntimeException('Engine method attributes changed behavior.');
    }
    (new ReflectionMethod(RouteAttributedAction::class, 'show'))->getAttributes(RouteMethodNote::class)[0]->newInstance();
    if (RouteMethodNote::$created !== 1) {
        throw new RuntimeException('Original method annotations were lost.');
    }
    echo "PASS: controller attributes, bound models, live config, fresh metadata, sentinels/defaults, complex/variadic/reference attributes and opaque method annotations.\n";
} finally {
    Filesystem::remove($root);
}
