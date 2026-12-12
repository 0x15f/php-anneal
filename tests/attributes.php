<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Support\Filesystem;
use Illuminate\Config\Repository;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;

final class AttributeLog
{
    public static array $events = [];

    public static array $parameters = [];

    public static function live(): int
    {
        return count(array_filter(self::$parameters, static fn ($weak) => $weak->get() !== null));
    }
}
#[Attribute(Attribute::TARGET_PARAMETER)]
final class ProbeAttribute implements ContextualAttribute
{
    public static int $constructed = 0;

    public function __construct(public string $label)
    {
        self::$constructed++;
    }

    public static function resolve(self $attribute, $container, ?ReflectionParameter $parameter = null): string
    {
        AttributeLog::$events[] = ['resolve', $attribute->label, $parameter?->getName(), AttributeLog::live()];
        if ($parameter !== null) {
            AttributeLog::$parameters[] = WeakReference::create($parameter);
        }

        return $container->make('config')->get('demo.prefix').':'.$attribute->label;
    }

    public static function after(self $attribute, $value): void
    {
        AttributeLog::$events[] = ['after', $attribute->label, $value, AttributeLog::live()];
    }
}
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PARAMETER)]
final class NoteAttribute
{
    public static int $constructed = 0;

    public function __construct(public string $label)
    {
        self::$constructed++;
    }
}
final class AttributeLeaf {}
#[NoteAttribute('service')]
final class AttributedService
{
    public function __construct(
        #[Config('demo.name')] public string $name,
        #[ProbeAttribute('first')] public string $first,
        #[ProbeAttribute('second')] public string $second,
        public AttributeLeaf $leaf,
    ) {
        AttributeLog::$events[] = ['constructor', $name, AttributeLog::live()];
    }
}
final class AttributeAction
{
    public function handle(
        #[Config('demo.name')] string $name,
        #[ProbeAttribute('first')] string $first,
        #[ProbeAttribute('second')] string $second,
        AttributeLeaf $leaf,
        #[NoteAttribute('tag')] string $tag = 'default',
    ): array {
        AttributeLog::$events[] = ['method', $name, AttributeLog::live()];

        return [$name, $first, $second, $leaf::class, $tag];
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class MaybeAttribute implements ContextualAttribute
{
    public static function resolve(self $attribute, $container): mixed
    {
        return null;
    }
}
#[Attribute(Attribute::TARGET_PARAMETER)]
final class ManyAttribute implements ContextualAttribute
{
    public static function resolve(self $attribute, $container): array
    {
        return ['a', 'b'];
    }
}
final class MaybeService
{
    public function __construct(#[MaybeAttribute] public string $value = 'fallback') {}

    public function nullable(#[MaybeAttribute] ?string $value = 'fallback'): ?string
    {
        return $value;
    }
}
final class ManyService
{
    public array $values;

    public function __construct(#[ManyAttribute] string ...$values)
    {
        $this->values = $values;
    }

    public function groups(#[ManyAttribute] array ...$groups): array
    {
        return $groups;
    }
}

$root = sys_get_temp_dir().'/elide-attributes-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    $manifest = (new Compiler)->run(new Configuration($root, classes: [AttributedService::class, AttributeAction::class, AttributeLeaf::class, MaybeService::class, ManyService::class], passes: ['container', 'methods'], intrinsics: ['framework.stock-helpers']));
    foreach (['container' => AttributedService::class, 'methods' => AttributeAction::class.'::handle'] as $pass => $symbol) {
        if (count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === $pass && $d->status === 'compiled' && $d->symbol === $symbol)) !== 1) {
            throw new RuntimeException('Attribute wiring was not compiled: '.$symbol);
        }
    }
    if (ProbeAttribute::$constructed !== 0 || NoteAttribute::$constructed !== 0) {
        throw new RuntimeException('Compilation instantiated application attributes.');
    }
    require $root.'/.elide/autoload.php';
    $results = [];
    $containers = [];
    foreach ([new Container, new Elide\Generated\Container] as $container) {
        $containers[] = WeakReference::create($container);
        AttributeLog::$events = AttributeLog::$parameters = [];
        ProbeAttribute::$constructed = NoteAttribute::$constructed = 0;
        $config = new Repository(['demo' => ['name' => 'first', 'prefix' => 'one']]);
        $container->instance('config', $config);
        $container->afterResolvingAttribute(ProbeAttribute::class, static function ($attribute, $value) {
            AttributeLog::$events[] = ['callback', $attribute->label, $value, AttributeLog::live()];
        });
        $container->afterResolvingAttribute(NoteAttribute::class, static function ($attribute, $value) {
            AttributeLog::$events[] = ['note', $attribute->label, is_object($value) ? $value::class : $value, AttributeLog::live()];
        });
        $first = $container->make(AttributedService::class);
        $values = [[$first->name, $first->first, $first->second], AttributeLog::live()];
        $values[] = $container->call([new AttributeAction, 'handle']);
        $values[] = AttributeLog::live();
        $values[] = $container->call([new AttributeAction, 'handle'], ['name' => 'manual', 'first' => 'provided', 'tag' => 'override']);
        $config->set('demo.name', 'second');
        $config->set('demo.prefix', 'two');
        $container->whenHasAttribute(ProbeAttribute::class, static fn ($attribute) => 'replacement:'.$attribute->label);
        $second = $container->make(AttributedService::class);
        $values[] = [$second->name, $second->first, $second->second];
        $values[] = $container->call([new AttributeAction, 'handle']);
        $container->bindMethod(AttributeAction::class.'@handle', static fn () => ['bound']);
        $values[] = $container->call([new AttributeAction, 'handle']);
        $values[] = $container->make(MaybeService::class)->value;
        $values[] = $container->call([new MaybeService, 'nullable']);
        $values[] = $container->make(ManyService::class)->values;
        $values[] = $container->call([new ManyService, 'groups']);
        $results[] = [$values, AttributeLog::$events, ProbeAttribute::$constructed, NoteAttribute::$constructed];
    }
    unset($container, $first, $second, $config);
    gc_collect_cycles();
    foreach ($containers as $weak) {
        if ($weak->get() !== null) {
            throw new RuntimeException('Attribute resolution retained a container after its scope ended.');
        }
    }
    if ($results[0] !== $results[1]) {
        throw new RuntimeException('Attribute values, callbacks, reflection lifetimes or handler mutation differ.');
    }
    $values = $results[0][0];
    if ($values[0] !== ['first', 'one:first', 'one:second'] || $values[1] !== 0 || $values[3] !== 0
        || $values[4] !== ['manual', 'provided', 'one:second', AttributeLeaf::class, 'override']
        || $values[5] !== ['second', 'replacement:first', 'replacement:second'] || $values[7] !== ['bound']
        || $values[8] !== 'fallback' || $values[9] !== null || $values[10] !== ['a', 'b'] || $values[11] !== [['a', 'b']]) {
        throw new RuntimeException('Attribute control did not exercise live configuration and handler/method rebinding.');
    }
    echo "PASS: constructor/method attributes, callbacks, live config, handler rebinding and fresh reflection lifetimes.\n";
} finally {
    Filesystem::remove($root);
}
