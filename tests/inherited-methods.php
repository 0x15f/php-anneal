<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\MethodCompiler;
use Elide\Generated\CallsServices;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;

interface InheritedPort {}
final class InheritedGlobal implements InheritedPort {}
final class InheritedParentPort implements InheritedPort {}
final class InheritedChildPort implements InheritedPort {}
#[Attribute(Attribute::TARGET_PARAMETER)]
final class InheritedCurrent implements ContextualAttribute
{
    public static function resolve(self $attribute, $container, $parameter = null): string
    {
        return ($parameter?->getDeclaringClass()->getName() ?? 'no-parameter').'|'.$container->make('tag');
    }
}
trait InheritedActions
{
    public function fromTrait(InheritedPort $port): array
    {
        return [self::class, static::class, $port::class];
    }
}
class InheritedParent
{
    use InheritedActions;

    private string $marker = 'parent-private';

    public function handle(InheritedPort $port, string $label = 'default'): array
    {
        return [self::class, static::class, $port::class, $this->marker, $label];
    }

    public static function factory(InheritedPort $port, ?self $optional = null): array
    {
        return [self::class, static::class, $port::class, $optional === null ? null : $optional::class];
    }

    public function attributed(#[InheritedCurrent] string $value): string
    {
        return $value;
    }

    public function __invoke(InheritedPort $port): string
    {
        return $port::class;
    }

    public function fail(InheritedPort $port): never
    {
        throw new RuntimeException($port::class);
    }

    public function &referenceReturn(): string
    {
        return $this->marker;
    }

    protected function hidden(): string
    {
        return $this->marker;
    }
}
final class InheritedChild extends InheritedParent {}
final class InheritedOverride extends InheritedParent
{
    public function handle(InheritedPort $port, string $label = 'override'): array
    {
        return [self::class, $port::class, $label];
    }
}
class InheritedNative extends Container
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

$root = sys_get_temp_dir().'/elide-inherited-methods-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/CallsServices.php', (new MethodCompiler)->compile([InheritedChild::class, InheritedOverride::class], null, true));
    require $root.'/CallsServices.php';
    $normal = new InheritedNative;
    $compiled = new class extends InheritedNative
    {
        use CallsServices;
    };
    foreach ([$normal, $compiled] as $container) {
        $container->bind(InheritedPort::class, InheritedGlobal::class);
        $container->when(InheritedParent::class)->needs(InheritedPort::class)->give(InheritedParentPort::class);
        $container->when(InheritedChild::class)->needs(InheritedPort::class)->give(InheritedChildPort::class);
        $container->when(InheritedOverride::class)->needs(InheritedPort::class)->give(InheritedChildPort::class);
        $container->bind('tag', fn () => 'global');
        $container->when(InheritedParent::class)->needs('tag')->give(fn () => 'parent');
        $container->when(InheritedChild::class)->needs('tag')->give(fn () => 'child');
        for ($iteration = 0; $iteration < 512; $iteration++) {
            $container->call([new InheritedChild, 'handle']);
            $container->call(InheritedChild::class.'::factory');
        }
    }
    $checks = [
        [[new InheritedChild, 'handle'], [], true],
        [[new InheritedChild, 'handle'], ['label' => 'named', InheritedPort::class => new InheritedGlobal], true],
        [[new InheritedOverride, 'handle'], [], true],
        [[new InheritedChild, 'fromTrait'], [], true],
        [[InheritedChild::class, 'factory'], [], true],
        [[new InheritedChild, 'factory'], [], true],
        [InheritedChild::class.'::factory', [], true],
        [[new InheritedChild, 'attributed'], [], true],
        [[new InheritedChild, '__invoke'], [], true],
        [new InheritedChild, [], true],
        [[new InheritedChild, 'referenceReturn'], [], true],
        [[new InheritedChild, 'hidden'], [], false],
    ];
    foreach ($checks as [$callback, $parameters, $fast]) {
        $results = [];
        foreach ([$normal, $compiled] as $container) {
            $before = $container->nativeCalls;
            try {
                $results[] = ['value', $container->call($callback, $parameters)];
            } catch (Throwable $error) {
                $results[] = ['error', $error::class, $error->getMessage()];
            }
            if ($container === $compiled && ($container->nativeCalls === $before) !== $fast) {
                throw new RuntimeException('Inherited method unexpectedly selected the wrong path.');
            }
        }
        if ($results[0] !== $results[1] || $normal->stack() !== $compiled->stack()) {
            throw new RuntimeException('Inherited method scope, parameter or stack policy changed: '.json_encode($results));
        }
    }
    foreach ([$normal, $compiled] as $container) {
        if ($container->call([new InheritedChild, 'handle'])[2] !== InheritedParentPort::class
            || $container->call([new InheritedOverride, 'handle'])[1] !== InheritedChildPort::class
            || ! in_array($container->call([new InheritedChild, 'attributed']), [InheritedParent::class.'|parent', 'no-parameter|parent'], true)) {
            throw new RuntimeException('Declaring-class contextual binding controls failed.');
        }
        $container->bindMethod(InheritedParent::class.'@handle', fn () => 'parent-binding');
        if (! is_array($container->call([new InheritedChild, 'handle']))) {
            throw new RuntimeException('Parent method binding intercepted a child receiver.');
        }
        $container->bindMethod(InheritedChild::class.'@handle', fn ($object) => $object::class.'|child-binding');
        if ($container->call([new InheritedChild, 'handle']) !== InheritedChild::class.'|child-binding') {
            throw new RuntimeException('Child method binding was ignored.');
        }
        $container->bindMethod(InheritedChild::class.'@handle', fn () => 'rebound');
        if ($container->call([new InheritedChild, 'handle']) !== 'rebound') {
            throw new RuntimeException('Child method rebinding was frozen.');
        }
        try {
            $container->call([new InheritedChild, 'fail']);
        } catch (RuntimeException) {
        }
    }
    if ($normal->stack() !== $compiled->stack()) {
        throw new RuntimeException('Inherited exception-stack cleanup changed.');
    }
    echo "PASS: inherited instance/static/trait methods, declaring context, late static binding, attributes, receiver bindings and native fallbacks.\n";
} finally {
    Filesystem::remove($root);
}
