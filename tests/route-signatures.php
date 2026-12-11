<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

if (ini_get('opcache.enable_cli')) {
    $status = opcache_get_status(false);
    if (! ($status['opcache_enabled'] ?? false) || (ini_get('opcache.jit') === 'tracing' && ! ($status['jit']['on'] ?? false))) {
        throw new RuntimeException('Requested opcode cache/JIT was not active.');
    }
}

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;

interface SignaturePort {}
interface SignatureOtherPort {}
final class SignatureLeaf implements SignaturePort {}
final class SignatureBoth implements SignatureOtherPort, SignaturePort {}
enum SignatureKind
{
    case First;
    case Second;
}
class SignatureBase
{
    public int $id = 40;
}
class SignatureAction extends SignatureBase
{
    public function union(SignaturePort|SignatureBase $value): string
    {
        return $value::class;
    }

    public function intersection(SignaturePort&SignatureOtherPort $value): string
    {
        return $value::class;
    }

    public function dnf((SignaturePort&SignatureOtherPort)|null $value = null): ?string
    {
        return $value === null ? null : $value::class;
    }

    public function scalars(string $label = 'default', int ...$numbers): array
    {
        return [$label, $numbers];
    }

    public function ports(SignaturePort ...$ports): array
    {
        return array_map(static fn ($port) => $port::class, $ports);
    }

    public function reference(string &$value): string
    {
        $value .= '|changed';

        return $value;
    }

    public function relative(self $value): array
    {
        return [$value::class, static::class];
    }

    public function ancestor(parent $value): array
    {
        return [$value::class, $value->id];
    }

    public function optional(?self $value = null): ?string
    {
        return $value === null ? null : $value::class;
    }

    public function kind(SignatureKind $kind = SignatureKind::First): string
    {
        return $kind->name;
    }
}
final class SignatureChild extends SignatureAction {}
trait SignatureParentless
{
    public function parentHint(parent $value): mixed
    {
        return $value;
    }

    public function parentVariadic(parent ...$values): int
    {
        return count($values);
    }

    public function parentDefault(?parent $value = null): mixed
    {
        return $value;
    }

    public function parentConstant($value = parent::MISSING): mixed
    {
        return $value;
    }
}
final class SignatureParentlessAction
{
    use SignatureParentless;
}
trait SignatureParentConstructor
{
    public function __construct(parent $value) {}
}
final class SignatureParentlessConstructor
{
    use SignatureParentConstructor;
}
trait SignatureVariadicConstructor
{
    public int $count;

    public function __construct(parent ...$values)
    {
        $this->count = count($values);
    }
}
final class SignatureParentlessVariadicConstructor
{
    use SignatureVariadicConstructor;
}
trait SignatureDefaultConstructor
{
    public function __construct(public mixed $value = parent::MISSING) {}
}
final class SignatureParentlessDefaultConstructor
{
    use SignatureDefaultConstructor;
}
final class SignatureCallbackContainer extends Container
{
    public array $events = [];

    private ?object $skipped = null;

    public function fireAfterResolvingAttributeCallbacks(array $attributes, $object)
    {
        if ($attributes === []) {
            $this->events[] = [$object::class, $this->skipped === $object];
            if ($object instanceof stdClass) {
                $this->skipped = $object;
            }
        }

        return parent::fireAfterResolvingAttributeCallbacks($attributes, $object);
    }
}
final class SignatureReferenceRoute extends Route
{
    public string $value = 'start';

    public function parametersWithoutNulls()
    {
        return ['value' => &$this->value];
    }
}

$root = sys_get_temp_dir().'/anneal-route-signatures-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    $manifest = (new Compiler)->run(new Configuration($root, classes: [SignatureAction::class, SignatureChild::class, SignatureParentlessAction::class, SignatureParentlessConstructor::class, SignatureParentlessDefaultConstructor::class, SignatureParentlessVariadicConstructor::class], passes: ['container', 'methods', 'controllers']));
    foreach (['union', 'intersection', 'dnf', 'scalars', 'ports', 'reference', 'relative', 'ancestor', 'optional', 'kind'] as $method) {
        if (! array_filter($manifest['diagnostics'], static fn ($d) => $d->pass === 'controllers' && $d->status === 'compiled' && $d->symbol === SignatureAction::class.'::'.$method)) {
            throw new RuntimeException('Route signature did not compile: '.$method);
        }
    }
    if (! array_filter($manifest['diagnostics'], static fn ($d) => $d->status === 'fallback' && str_contains($d->reason, 'parent constant'))) {
        throw new RuntimeException('Unresolved parent constant must report native fallback.');
    }
    require $root.'/.anneal/autoload.php';
    $containers = [new Container, new Anneal\Generated\Container];
    $hits = 0;
    foreach ($containers as $container) {
        $container->bind(SignaturePort::class, static function () use (&$hits) {
            $hits++;

            return new SignatureLeaf;
        });
    }
    $dispatchers = [new ControllerDispatcher($containers[0]), new Anneal\Generated\ControllerDispatcher($containers[1])];
    $warm = new Route(['GET'], '/', []);
    $warm->bind(Request::create('/'));
    $warm->setParameter('value', new SignatureBoth);
    foreach ($dispatchers as $dispatcher) {
        for ($i = 0; $i < 512; $i++) {
            $dispatcher->dispatch($warm, new SignatureChild, 'intersection');
        }
    }
    $checks = [
        ['union', ['value' => new SignatureLeaf], 0], ['union', ['value' => new SignatureBase], 0], ['union', [], 0],
        ['intersection', ['value' => new SignatureBoth], 0], ['intersection', [], 0],
        ['dnf', [], 0], ['dnf', ['value' => new SignatureBoth], 0],
        ['scalars', [], 0], ['scalars', ['label' => 'numbers', 'first' => '4', 'second' => 5], 0],
        ['ports', [], 1], ['ports', ['first' => new SignatureLeaf, 'second' => new SignatureBoth], 0],
        ['relative', [], 0], ['relative', ['value' => new SignatureChild], 0],
        ['ancestor', [], 0], ['ancestor', ['value' => new SignatureBase], 0],
        ['optional', [], 0], ['optional', ['value' => new SignatureChild], 0],
        ['kind', [], 0], ['kind', ['kind' => SignatureKind::Second], 0],
    ];
    foreach ($checks as [$method, $parameters, $expectedHits]) {
        $results = [];
        foreach ($dispatchers as $dispatcher) {
            $hits = 0;
            $route = new Route(['GET'], '/', []);
            $route->bind(Request::create('/'));
            foreach ($parameters as $name => $value) {
                $route->setParameter($name, $value);
            }
            try {
                $results[] = ['value', $dispatcher->dispatch($route, new SignatureChild, $method), $hits];
            } catch (Throwable $error) {
                $results[] = ['error', $error::class, $error->getMessage(), $hits];
            }
            if ($hits !== $expectedHits) {
                throw new RuntimeException('Route union/intersection/variadic service policy changed.');
            }
        }
        if ($results[0] !== $results[1]) {
            throw new RuntimeException('Route signature parity failed: '.$method.' '.json_encode($results));
        }
    }
    $callbackRows = [];
    foreach ([false, true] as $generated) {
        $container = new SignatureCallbackContainer;
        $dispatcher = $generated ? new Anneal\Generated\ControllerDispatcher($container) : new ControllerDispatcher($container);
        $route = new Route(['GET'], '/', []);
        $route->bind(Request::create('/'));
        $route->setParameter('label', 'callbacks');
        $value = $dispatcher->dispatch($route, new SignatureAction, 'scalars');
        $callbackRows[] = [$value, $container->events];
    }
    if ($callbackRows[0] !== $callbackRows[1] || $callbackRows[0][1] !== [[stdClass::class, false], [stdClass::class, true]]) {
        throw new RuntimeException('Empty-attribute callbacks or shared sentinel identity changed.');
    }
    $references = [];
    foreach ($dispatchers as $dispatcher) {
        $route = new SignatureReferenceRoute(['GET'], '/', []);
        $references[] = [$dispatcher->dispatch($route, new SignatureAction, 'reference'), $route->value];
    }
    if ($references !== [['start|changed', 'start|changed'], ['start|changed', 'start|changed']]) {
        throw new RuntimeException('Route parameter references were detached.');
    }
    foreach (['parentHint', 'parentVariadic', 'parentDefault', 'parentConstant'] as $method) {
        foreach ([[], ['value' => 'provided']] as $parameters) {
            $results = [];
            foreach ($dispatchers as $dispatcher) {
                $route = new Route(['GET'], '/', []);
                $route->bind(Request::create('/'));
                foreach ($parameters as $name => $value) {
                    $route->setParameter($name, $value);
                }
                try {
                    $results[] = ['value', $dispatcher->dispatch($route, new SignatureParentlessAction, $method)];
                } catch (Throwable $error) {
                    $results[] = ['error', $error::class, $error->getMessage()];
                }
            }
            if ($results[0] !== $results[1]) {
                throw new RuntimeException('Unresolved parent route policy changed: '.$method);
            }
        }
    }
    $parentless = [];
    foreach ($containers as $container) {
        $row = [];
        foreach (['parentHint', 'parentVariadic', 'parentDefault', 'parentConstant'] as $method) {
            try {
                $row[] = ['value', $container->call([new SignatureParentlessAction, $method])];
            } catch (Throwable $error) {
                $row[] = ['error', $error::class, $error->getMessage()];
            }
        }
        try {
            $container->make(SignatureParentlessConstructor::class);
        } catch (Throwable $error) {
            $row[] = [$error::class, $error->getMessage()];
        }
        $row[] = $container->make(SignatureParentlessVariadicConstructor::class)->count;
        $row[] = $container->make(SignatureParentlessDefaultConstructor::class, ['value' => 'override'])->value;
        $parentless[] = $row;
    }
    if ($parentless[0] !== $parentless[1]) {
        throw new RuntimeException('Unresolved parent container/method/default policy changed: '.json_encode($parentless));
    }
    foreach ($containers as $container) {
        $container->bind(SignaturePort::class, static fn () => [new SignatureLeaf, new SignatureBoth]);
    }
    $errors = [];
    foreach ($dispatchers as $dispatcher) {
        $route = new Route(['GET'], '/', []);
        $route->bind(Request::create('/'));
        try {
            $dispatcher->dispatch($route, new SignatureAction, 'ports');
        } catch (Throwable $error) {
            $errors[] = [$error::class, $error->getMessage()];
        }
    }
    if (count($errors) !== 2 || $errors[0] !== $errors[1] || $errors[0][0] !== TypeError::class) {
        throw new RuntimeException('Route variadic class binding was flattened.');
    }
    echo "PASS: union/intersection/DNF routes, scalar/class variadics, preserved references, relative types, enum defaults and unresolved-parent native policies.\n";
} finally {
    Filesystem::remove($root);
}
