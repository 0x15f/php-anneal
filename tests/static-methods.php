<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\MethodCompiler;
use Elide\Generated\CallsServices;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;

interface StaticPort {}
final class StaticLeaf implements StaticPort {}
final class StaticOther implements StaticPort {}
#[Attribute(Attribute::TARGET_PARAMETER)]
final class StaticCurrent implements ContextualAttribute
{
    public static function resolve(self $attribute, $container): string
    {
        return $container->make('current');
    }
}
trait StaticActions
{
    public static function fromTrait(StaticPort $port): string
    {
        return $port::class;
    }
}
abstract class AbstractStaticWork
{
    public static function handle(StaticPort $port): string
    {
        return $port::class;
    }
}
class StaticWork
{
    use StaticActions;

    public static function handle(StaticPort $port, string $label = 'default', int $limit = 2): array
    {
        return [static::class, $port::class, $label, $limit, array_slice(func_get_args(), 3)];
    }

    public static function attributed(#[StaticCurrent] string $value): string
    {
        return $value;
    }

    public static function variadic(string $label = 'default', int ...$numbers): array
    {
        return [$label, $numbers];
    }

    public static function reference(string &$value): string
    {
        $value = 'changed';

        return $value;
    }

    public static function fail(StaticPort $port): never
    {
        throw new RuntimeException($port::class);
    }

    public static function &referenceReturn(): string
    {
        static $value = 'reference';

        return $value;
    }

    public function instanceOnly(int $value = 5): int
    {
        return $value;
    }

    protected static function hidden(): string
    {
        return 'hidden';
    }
}
final class StaticChild extends StaticWork {}
class StaticNative extends Container
{
    public int $nativeCalls = 0;

    public function call($callback, array $parameters = [], $defaultMethod = null)
    {
        $this->nativeCalls++;

        return parent::call($callback, $parameters, $defaultMethod);
    }

    public function stack(): array
    {
        return $this->buildStack;
    }
}

$root = sys_get_temp_dir().'/elide-static-methods-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$count = 0;
try {
    Filesystem::write($root.'/CallsServices.php', (new MethodCompiler)->compile([StaticWork::class, AbstractStaticWork::class], null, true));
    require $root.'/CallsServices.php';
    $normal = new StaticNative;
    $compiled = new class extends StaticNative
    {
        use CallsServices;
    };
    foreach ([$normal, $compiled] as $container) {
        $container->bind(StaticPort::class, StaticLeaf::class);
        $container->when(StaticWork::class)->needs(StaticPort::class)->give(StaticOther::class);
        $container->bind('current', fn () => 'first');
    }
    foreach ([$normal, $compiled] as $container) {
        for ($iteration = 0; $iteration < 512; $iteration++) {
            $container->call([StaticWork::class, 'handle']);
            $container->call(StaticWork::class.'::handle');
        }
    }
    $cases = [
        [[StaticWork::class, 'handle'], [], null, true],
        [[StaticWork::class, 'fromTrait'], [], null, true],
        [[AbstractStaticWork::class, 'handle'], [], null, true],
        [[new StaticWork, 'handle'], ['label' => 12, 'limit' => '9'], null, true],
        [StaticWork::class.'::handle', [StaticPort::class => new StaticLeaf, 'label' => 'override', 'tail'], null, true],
        [[StaticWork::class, 'attributed'], [], null, true],
        [StaticWork::class.'::attributed', ['value' => 'explicit'], null, true],
        [[StaticWork::class, 'variadic'], ['label' => 'numbers', 4, 5], null, true],
        [StaticWork::class.'::variadic', ['label' => 'numbers', 'numbers' => 8, 9], null, true],
        [[StaticWork::class, 'reference'], ['value' => 'initial'], null, true],
        [[StaticWork::class, 'instanceOnly'], [], null, false],
        [StaticWork::class.'::instanceOnly', [], null, false],
        [[StaticWork::class, 'hidden'], [], null, false],
        [[StaticWork::class, 'missing'], [], null, false],
        [[StaticWork::class, 'referenceReturn'], [], null, true],
        [[StaticChild::class, 'handle'], [], null, false],
        ['\\'.StaticWork::class.'::handle', [], null, false],
        [strtolower(StaticWork::class).'::handle', [], null, false],
        [StaticWork::class.'::HANDLE', [], null, false],
        [StaticWork::class.'::handle', [], '', false],
        [StaticWork::class.'::handle', [], 'handle', false],
        [StaticWork::class.'@handle', [], null, true],
    ];
    foreach ($cases as [$callback, $parameters, $default, $fast]) {
        $results = [];
        foreach ([$normal, $compiled] as $container) {
            $before = $container->nativeCalls;
            try {
                $results[] = ['value', $container->call($callback, $parameters, $default)];
            } catch (Throwable $error) {
                $results[] = ['error', $error::class, $error->getMessage()];
            }
            if ($container === $compiled && ($container->nativeCalls === $before) !== $fast) {
                throw new RuntimeException('Unexpected static method fallback: '.json_encode($callback));
            }
        }
        if ($results[0] !== $results[1] || $normal->stack() !== $compiled->stack()) {
            throw new RuntimeException('Static callback parity failed: '.json_encode([$callback, $results, $normal->stack(), $compiled->stack()]));
        }
        $count++;
    }
    foreach ([$normal, $compiled] as $container) {
        $container->bind('current', fn () => 'second');
        if ($container->call([StaticWork::class, 'attributed']) !== 'second') {
            throw new RuntimeException('Static parameter attribute retained stale state.');
        }
        $container->bindMethod(StaticWork::class.'@handle', static fn ($target) => is_string($target) ? 'bound-class' : 'bound-object');
    }
    foreach ([[StaticWork::class, 'handle'], [new StaticWork, 'handle'], StaticWork::class.'::handle'] as $callback) {
        if ($normal->call($callback) !== $compiled->call($callback)) {
            throw new RuntimeException('Static callback method-binding policy changed.');
        }
        $count++;
    }
    foreach ([$normal, $compiled] as $container) {
        $container->bindMethod(StaticWork::class.'@handle', static fn () => 'rebound');
        if ($container->call([StaticWork::class, 'handle']) !== 'rebound'
            || ! is_array($container->call(StaticWork::class.'::handle'))) {
            throw new RuntimeException('Static binding rebinding or string bypass changed.');
        }
        try {
            $container->call([StaticWork::class, 'fail']);
        } catch (RuntimeException) {
        }
    }
    if ($normal->stack() !== $compiled->stack()) {
        throw new RuntimeException('Static exception stack cleanup changed.');
    }
    echo "PASS: $count static callback checks, generated-path evidence, attributes, method rebinding and exception-stack parity.\n";
} finally {
    Filesystem::remove($root);
}
