<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

if (ini_get('opcache.enable_cli')) {
    $status = opcache_get_status(false);
    if (! ($status['opcache_enabled'] ?? false) || (ini_get('opcache.jit') === 'tracing' && ! ($status['jit']['on'] ?? false))) {
        throw new RuntimeException('Requested opcode cache/JIT was not active.');
    }
}

use Elide\Compiler\MethodCompiler;
use Elide\Generated\CallsServices;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;

#[Attribute(Attribute::TARGET_PARAMETER)]
final class FactoryCurrent implements ContextualAttribute
{
    public static function resolve(self $attribute, $container): string
    {
        return $container->make(FactoryPort::class)::class;
    }
}
final class FactoryDefault
{
    public static int $created = 0;

    public function __construct()
    {
        self::$created++;
    }
}
interface FactoryPort {}
final class FactoryGlobal implements FactoryPort {}
final class FactoryContext implements FactoryPort {}
final class FactoryOuterPort implements FactoryPort {}
class FactoryHandler
{
    public static int $constructions = 0;

    public function __construct(public FactoryPort $constructorPort)
    {
        self::$constructions++;
    }

    public function attributed(#[FactoryCurrent] string $value): string
    {
        return $value;
    }

    public function fresh(FactoryDefault $value = new FactoryDefault): int
    {
        return FactoryDefault::$created;
    }

    public function handle(FactoryPort $port, string $label = 'default'): array
    {
        return [static::class, $this->constructorPort::class, $port::class, $label];
    }

    public function __invoke(FactoryPort $port, string $label = 'invoke'): array
    {
        return $this->handle($port, $label);
    }

    public function fail(FactoryPort $port): never
    {
        throw new RuntimeException($port::class);
    }

    public function &referenceReturn(): string
    {
        static $value = 'reference';

        return $value;
    }
}
final class FactoryAlternate extends FactoryHandler {}
final class FactoryOuter
{
    public function handle(Container $container): mixed
    {
        return $container->call(FactoryHandler::class.'@handle');
    }
}
class FactoryNative extends Container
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

$root = sys_get_temp_dir().'/elide-factory-methods-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/CallsServices.php', (new MethodCompiler)->compile([FactoryHandler::class, FactoryAlternate::class, FactoryOuter::class], null, true));
    if (FactoryDefault::$created !== 0) {
        throw new RuntimeException('Factory default initialized during compilation.');
    }
    require $root.'/CallsServices.php';
    $normal = new FactoryNative;
    $compiled = new class extends FactoryNative
    {
        use CallsServices { __elideCallFallback as private nativeFallback; }

        public int $fallbacks = 0;

        private function __elideCallFallback($original, $callback, array $parameters, $defaultMethod, bool $factory)
        {
            $this->fallbacks++;

            return $this->nativeFallback($original, $callback, $parameters, $defaultMethod, $factory);
        }
    };
    foreach ([$normal, $compiled] as $container) {
        $container->bind(FactoryPort::class, FactoryGlobal::class);
        $container->when(FactoryHandler::class)->needs(FactoryPort::class)->give(FactoryContext::class);
        $container->when(FactoryAlternate::class)->needs(FactoryPort::class)->give(FactoryContext::class);
        $container->when(FactoryOuter::class)->needs(FactoryPort::class)->give(FactoryOuterPort::class);
    }
    $target = new FactoryHandler(new FactoryGlobal);
    foreach ([$normal, $compiled] as $container) {
        for ($iteration = 0; $iteration < 512; $iteration++) {
            $container->call(FactoryHandler::class.'@handle');
            $container->call($target);
        }
    }
    $cases = [
        [FactoryHandler::class.'@handle', null, 1, true],
        [FactoryHandler::class.'@attributed', null, 1, true],
        [FactoryHandler::class.'@fresh', null, 1, false],
        [FactoryHandler::class, 'handle', 1, true],
        [FactoryHandler::class.'@handle', '__invoke', 1, true],
        [FactoryHandler::class, null, 1, true],
        [$target, null, 0, true],
        [[$target, '__invoke'], null, 0, true],
        [FactoryHandler::class.'@missing', null, 1, false],
        [FactoryHandler::class.'@referenceReturn', null, 1, true],
        [FactoryHandler::class.'@handle@extra', null, 0, false],
        [FactoryHandler::class.'@handle@extra', 'handle', 1, false],
        [[new FactoryOuter, 'handle'], null, 1, true],
    ];
    foreach ($cases as [$callback, $default, $constructions, $fast]) {
        $results = [];
        foreach ([$normal, $compiled] as $container) {
            FactoryHandler::$constructions = 0;
            FactoryDefault::$created = 0;
            $before = $compiled->fallbacks;
            try {
                $results[] = ['value', $container->call($callback, is_array($callback) && $callback[0] instanceof FactoryOuter ? ['container' => $container] : [], $default)];
            } catch (Throwable $error) {
                $results[] = ['error', $error::class, $error->getMessage()];
            }
            if ($container === $compiled && ($compiled->fallbacks === $before) !== $fast) {
                throw new RuntimeException('Factory generated-path assertion failed.');
            }
            if (FactoryHandler::$constructions !== $constructions) {
                throw new RuntimeException('A factory was resolved twice or skipped: '.json_encode([$callback, FactoryHandler::$constructions, $constructions, $results]));
            }
        }
        if ($results[0] !== $results[1] || $normal->stack() !== $compiled->stack()) {
            throw new RuntimeException('Factory callback normalization changed context or behavior: '.json_encode([$callback, $results, $normal->stack(), $compiled->stack()]));
        }
    }
    foreach ([$normal, $compiled] as $container) {
        if ($container->call(FactoryHandler::class.'@attributed') !== FactoryGlobal::class
            || $container->call([$target, 'attributed']) !== FactoryContext::class) {
            throw new RuntimeException('Factory attributed parameters changed ambient context.');
        }
        $factory = $container->call(FactoryHandler::class.'@handle');
        $invokable = $container->call($target);
        $nested = $container->call([new FactoryOuter, 'handle'], ['container' => $container]);
        if ($factory[1] !== FactoryContext::class || $factory[2] !== FactoryGlobal::class
            || $invokable[2] !== FactoryContext::class || $nested[2] !== FactoryOuterPort::class) {
            throw new RuntimeException('Factory/ordinary/nested consumer-context controls failed.');
        }
        $container->bindMethod(FactoryHandler::class.'@handle', static fn ($object, $container) => [$object::class, $container->make(FactoryPort::class)::class]);
        $container->bindMethod(FactoryHandler::class.'@__invoke', static fn ($object, $container) => [$object::class, $container->make(FactoryPort::class)::class, 'bound-invoke']);
        if ($container->call(FactoryHandler::class.'@handle') !== [FactoryHandler::class, FactoryGlobal::class]
            || $container->call(FactoryHandler::class) !== [FactoryHandler::class, FactoryGlobal::class, 'bound-invoke']
            || $container->call($target)[2] !== FactoryContext::class
            || $container->call([$target, '__invoke']) !== [FactoryHandler::class, FactoryContext::class, 'bound-invoke']) {
            throw new RuntimeException('Factory/array method bindings or direct invokable bypass changed.');
        }
        $container->bind(FactoryHandler::class, FactoryAlternate::class);
        $alternate = $container->call(FactoryHandler::class.'@handle');
        if ($alternate[0] !== FactoryAlternate::class || $alternate[2] !== FactoryGlobal::class) {
            throw new RuntimeException('Factory class binding was frozen.');
        }
        $container->instance(FactoryHandler::class, $target);
        $container->alias(FactoryHandler::class, 'factory.target');
        if ($container->call('factory.target@handle') !== [FactoryHandler::class, FactoryGlobal::class]) {
            throw new RuntimeException('Factory service alias or method binding changed.');
        }
        FactoryHandler::$constructions = 0;
        $container->call(FactoryHandler::class.'@handle');
        if (FactoryHandler::$constructions !== 0) {
            throw new RuntimeException('Factory singleton instance binding was bypassed.');
        }
        try {
            $container->call(FactoryHandler::class.'@fail');
        } catch (RuntimeException) {
        }
    }
    if ($normal->stack() !== $compiled->stack()) {
        throw new RuntimeException('Factory exception-stack cleanup changed.');
    }
    echo "PASS: class-at-method/default/invokable factories, ambient context, direct invokable binding bypass, rebinding, singleton targets and single resolution.\n";
} finally {
    Filesystem::remove($root);
}
