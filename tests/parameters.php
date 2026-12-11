<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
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
$root = sys_get_temp_dir().'/anneal-parameters-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    $manifest = (new Compiler)->run(new Configuration($root, classes: [RequiredParameters::class, ParameterEffect::class], passes: ['container', 'methods']));
    parameterCheck(count(array_filter($manifest['diagnostics'], fn ($d) => $d->status === 'compiled' && $d->symbol === RequiredParameters::class)) === 1, 'Required primitive/union/intersection constructor compiles');
    parameterCheck(count(array_filter($manifest['diagnostics'], fn ($d) => $d->status === 'compiled' && $d->symbol === RequiredParameters::class.'::action')) === 1, 'Required non-class method parameters compile');
    require $root.'/.anneal/autoload.php';
    $normal = new Container;
    $compiled = new Anneal\Generated\Container;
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
    echo "PASS: $checks parameter-policy checks.\n";
} finally {
    Filesystem::remove($root);
}
