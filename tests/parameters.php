<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;

interface FirstPort {}
interface SecondPort {}
final class BothPorts implements FirstPort, SecondPort {}
final class ParameterEffect
{
    public static int $calls = 0;

    public function __construct()
    {
        self::$calls++;
    }
}
final class RequiredParameters
{
    public function __construct(
        public ParameterEffect $effect,
        public int $number,
        public FirstPort|SecondPort $union,
        public FirstPort&SecondPort $intersection,
        public ?string $nullable,
        public mixed $mixed,
        public $untyped,
    ) {}

    public function action(int $number, FirstPort|SecondPort $union, FirstPort&SecondPort $intersection, ?string $nullable): array
    {
        return [$number, $union::class, $intersection::class, $nullable];
    }
}

final class VariadicNumbers
{
    public array $numbers;

    public function __construct(public string $label = 'default', int ...$numbers)
    {
        $this->numbers = $numbers;
    }
}
final class VariadicPorts
{
    public array $ports;

    public function __construct(ParameterEffect $effect, FirstPort ...$ports)
    {
        $this->ports = array_map(static fn ($port) => $port::class, $ports);
    }
}
final class VariadicIntersections
{
    public array $ports;

    public function __construct((FirstPort&SecondPort)|null ...$ports)
    {
        $this->ports = array_map(static fn ($port) => $port === null ? null : $port::class, $ports);
    }
}

final class VariadicActions
{
    public function numbers(string $label = 'default', int ...$numbers): array
    {
        return [$label, $numbers];
    }

    public function ports(FirstPort ...$ports): array
    {
        return array_map(static fn ($port) => $port::class, $ports);
    }

    public function unions(FirstPort|SecondPort ...$ports): array
    {
        return array_map(static fn ($port) => $port::class, $ports);
    }

    public function values(...$values): array
    {
        return $values;
    }

    public function references(int &...$numbers): array
    {
        foreach ($numbers as &$number) {
            $number += 10;
        }

        return $numbers;
    }

    public function mutate(int &$value, int &$other = 1): array
    {
        $value = 9;

        return [$value, $other];
    }
}
final class FailureConsumer
{
    public function fail(): never
    {
        throw new RuntimeException('Expected method failure');
    }

    public function success(FirstPort $port): string
    {
        return $port::class;
    }
}

final class ReferenceParameters
{
    public int $value;

    public int $other;

    public function __construct(int &$value, int &$other)
    {
        $value = 9;
        $this->value = &$value;
        $this->other = &$other;
    }
}

function parameterOutcome(callable $callback): mixed
{
    try {
        return $callback();
    } catch (Throwable $error) {
        return [$error::class, $error->getMessage()];
    }
}

function parameterCheck(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$checks = 0;
$root = sys_get_temp_dir().'/elide-parameters-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    $manifest = (new Compiler)->run(new Configuration($root, classes: [RequiredParameters::class, ParameterEffect::class, VariadicActions::class, VariadicNumbers::class, VariadicPorts::class, VariadicIntersections::class, BothPorts::class, ReferenceParameters::class, FailureConsumer::class], passes: ['container', 'methods'], intrinsics: ['framework.stock-helpers']));
    parameterCheck(count(array_filter($manifest['diagnostics'], fn ($d) => $d->status === 'compiled' && $d->symbol === RequiredParameters::class)) === 1, 'Required primitive/union/intersection constructor compiles');
    parameterCheck(count(array_filter($manifest['diagnostics'], fn ($d) => $d->status === 'compiled' && $d->symbol === RequiredParameters::class.'::action')) === 1, 'Required non-class method parameters compile');
    foreach (['numbers', 'ports', 'unions', 'values'] as $method) {
        parameterCheck(count(array_filter($manifest['diagnostics'], fn ($d) => $d->status === 'compiled' && $d->symbol === VariadicActions::class.'::'.$method)) === 1, 'Variadic method compiles: '.$method);
    }
    parameterCheck(count(array_filter($manifest['diagnostics'], fn ($d) => $d->status === 'compiled' && $d->symbol === VariadicActions::class.'::references')) === 1, 'Variadic reference argument binding compiles');
    foreach ([VariadicNumbers::class, VariadicPorts::class, VariadicIntersections::class, ReferenceParameters::class] as $class) {
        parameterCheck(count(array_filter($manifest['diagnostics'], fn ($d) => $d->status === 'compiled' && $d->symbol === $class)) === 1, 'Variadic/reference constructor compiles: '.$class);
    }
    require $root.'/.elide/autoload.php';
    $normal = new Container;
    $compiled = new Elide\Generated\Container;
    foreach (['number' => '12', 'union' => new BothPorts, 'intersection' => new BothPorts, 'untyped' => 'value'] as $name => $value) {
        $outcomes = [];
        foreach ([$normal, $compiled] as $container) {
            ParameterEffect::$calls = 0;
            $outcomes[] = [parameterOutcome(fn () => $container->make(RequiredParameters::class)), ParameterEffect::$calls];
            $container->when(RequiredParameters::class)->needs('$'.$name)->give(fn () => $value);
        }
        parameterCheck($outcomes[0] === $outcomes[1], 'Missing parameter errors and preceding side effects match: '.$name);
    }
    foreach ([$normal, $compiled] as $container) {
        $instance = $container->make(RequiredParameters::class);
        parameterCheck($instance->number === 12 && $instance->union instanceof BothPorts && $instance->intersection instanceof BothPorts
            && $instance->nullable === null && $instance->mixed === null && $instance->untyped === 'value', 'Primitive contexts, union/intersection values and nullable constructor policy');
    }
    $target = $normal->make(RequiredParameters::class);
    $parameters = [];
    foreach (['number' => '12', 'union' => new BothPorts, 'intersection' => new BothPorts, 'nullable' => null] as $name => $value) {
        parameterCheck(parameterOutcome(fn () => $normal->call([$target, 'action'], $parameters)) === parameterOutcome(fn () => $compiled->call([$target, 'action'], $parameters)), 'Missing method parameter error matches: '.$name);
        $parameters[$name] = $value;
    }
    parameterCheck($normal->call([$target, 'action'], $parameters) === $compiled->call([$target, 'action'], $parameters), 'Method explicit required/union/intersection values and scalar coercion');
    parameterCheck($normal->call([$target, 'action'], $parameters) === [12, BothPorts::class, BothPorts::class, null], 'Method null overrides retain BoundMethod policy');
    $actions = new VariadicActions;
    foreach ([
        ['numbers', []],
        ['numbers', ['label' => 'named', 1, '2', 3]],
        ['numbers', ['numbers' => '7', 8]],
        ['values', ['values' => ['one'], 'tail', 'extra' => 'last']],
        ['unions', []],
        ['unions', ['ports' => new BothPorts, new BothPorts]],
        ['ports', [FirstPort::class => new BothPorts]],
    ] as [$method, $arguments]) {
        parameterCheck($normal->call([$actions, $method], $arguments) === $compiled->call([$actions, $method], $arguments), 'Variadic explicit name/type and trailing argument parity: '.$method);
    }
    foreach ([new BothPorts, [new BothPorts, new BothPorts], ['left' => new BothPorts, 'right' => new BothPorts]] as $binding) {
        foreach ([$normal, $compiled] as $container) {
            $container->bind(FirstPort::class, fn () => $binding);
        }
        parameterCheck($normal->call([$actions, 'ports']) === $compiled->call([$actions, 'ports']), 'Variadic injected single/array/associative values');
    }
    foreach ([$normal, $compiled] as $container) {
        $container->offsetUnset(FirstPort::class);
    }
    parameterCheck(parameterOutcome(fn () => $normal->call([$actions, 'ports'])) === parameterOutcome(fn () => $compiled->call([$actions, 'ports'])), 'Variadic missing class binding retains failure');
    $typeErrors = [];
    foreach ([$normal, $compiled] as $container) {
        $error = parameterOutcome(fn () => $container->call([$actions, 'ports'], ['ports' => [new BothPorts]]));
        $typeErrors[] = [$error[0], explode(', called in ', $error[1])[0]];
    }
    parameterCheck($typeErrors[0] === $typeErrors[1] && $typeErrors[0][0] === TypeError::class, 'Explicit variadic array override is one value, not an injected array to flatten');
    foreach ([
        static function ($container) {},
        static fn ($container) => $container->when(VariadicNumbers::class)->needs('$numbers')->give(fn () => [1, '2']),
        static fn ($container) => $container->when(VariadicIntersections::class)->needs('$ports')->give(fn () => [new BothPorts, null]),
    ] as $configure) {
        $results = [];
        foreach ([new Container, new Elide\Generated\Container] as $container) {
            $configure($container);
            $numbers = $container->make(VariadicNumbers::class);
            $intersections = $container->make(VariadicIntersections::class);
            $results[] = [$numbers->label, $numbers->numbers, $intersections->ports];
        }
        parameterCheck($results[0] === $results[1], 'Primitive and DNF variadic constructor context/empty/coercion parity');
    }
    foreach ([
        static function ($container) {},
        static fn ($container) => $container->bind(FirstPort::class, fn () => [new BothPorts, new BothPorts]),
        static fn ($container) => $container->when(VariadicPorts::class)->needs(FirstPort::class)->give([BothPorts::class, BothPorts::class]),
        static function ($container) {
            $container->alias('ports', FirstPort::class);
            $container->when(VariadicPorts::class)->needs('ports')->give([BothPorts::class]);
        },
    ] as $configure) {
        $results = [];
        foreach ([new Container, new Elide\Generated\Container] as $container) {
            $configure($container);
            ParameterEffect::$calls = 0;
            $results[] = [$container->make(VariadicPorts::class)->ports, ParameterEffect::$calls];
            parameterCheck($container->make(ParameterEffect::class) instanceof ParameterEffect, 'Constructor variadic failure leaves later resolution usable');
        }
        parameterCheck($results[0] === $results[1], 'Variadic constructor missing/array/context/alias parity and side effects');
    }
    $errors = [];
    foreach ([new Container, new Elide\Generated\Container] as $container) {
        $container->bind(FirstPort::class, fn () => new BothPorts);
        $error = parameterOutcome(fn () => $container->make(VariadicPorts::class));
        $errors[] = [$error[0], explode(', called in ', $error[1])[0]];
    }
    parameterCheck($errors[0] === $errors[1] && $errors[0][0] === TypeError::class, 'Constructor class variadic requires an array even when method injection accepts a single object');
    $referenceResults = [];
    foreach ([new Container, new Elide\Generated\Container] as $container) {
        $shared = 5;
        $arguments = ['value' => &$shared, 'other' => &$shared];
        $method = $container->call([$actions, 'mutate'], $arguments);
        parameterCheck($method === [9, 5] && $shared === 5, 'Method references bind to resolved local values, not caller overrides');
        parameterCheck($container->call([$actions, 'references'], ['numbers' => &$shared]) === [15] && $shared === 5, 'Consumed named variadic override retains value-copy boundary');
        $numbers = [&$shared, &$shared];
        parameterCheck($container->call([$actions, 'references'], $numbers) === [25, 25] && $shared === 25, 'Unconsumed positional references retain their alias to caller input');
        $shared = 5;
        $container->when(ReferenceParameters::class)->needs('$value')->give(fn () => $shared);
        $container->when(ReferenceParameters::class)->needs('$other')->give(fn () => $shared);
        $instance = $container->make(ReferenceParameters::class);
        $referenceResults[] = [$instance->value, $instance->other, $shared];
        $instance->value = 20;
        parameterCheck($instance->other === 5 && $shared === 5, 'Constructor retained reference does not alias independent arguments or contextual input');
    }
    parameterCheck($referenceResults[0] === $referenceResults[1] && $referenceResults[0] === [9, 5, 5], 'Constructor reference lifetime and aliasing parity');
    $failureContexts = [];
    foreach ([new Container, new Elide\Generated\Container] as $container) {
        $container->when(FailureConsumer::class)->needs(FirstPort::class)->give(BothPorts::class);
        $failure = parameterOutcome(fn () => $container->call([new FailureConsumer, 'fail']));
        $after = parameterOutcome(fn () => $container->make(FirstPort::class)::class);
        $success = $container->call([new FailureConsumer, 'success']);
        $afterSuccess = parameterOutcome(fn () => $container->make(FirstPort::class)::class);
        $failureContexts[] = [$failure, $after, $success, $afterSuccess];
    }
    parameterCheck($failureContexts[0] === $failureContexts[1], 'Failed and subsequent successful calls retain installed framework build-stack cleanup policy');
    echo "PASS: $checks parameter-policy checks.\n";
} finally {
    Filesystem::remove($root);
}
