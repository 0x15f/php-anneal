<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Compiler\MethodPolicyProtocol;
use Elide\Configuration;
use Elide\Generated\MethodDefinitions;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;

trait MethodProtocolAttributeBehavior
{
    public static array $events = [];

    public function __construct()
    {
        self::$events[] = 'new';
    }

    public static function resolve(self $attribute, $container, ?ReflectionParameter $parameter = null): string
    {
        self::$events[] = ['resolve', $parameter?->getName()];

        return 'attribute';
    }
}
#[Attribute(Attribute::TARGET_PARAMETER)]
class MethodProtocolAttribute implements ContextualAttribute
{
    use MethodProtocolAttributeBehavior;
}
class MethodProtocolLeaf {}
class MethodProtocolTarget
{
    public function success(#[MethodProtocolAttribute] string $text, ?MethodProtocolLeaf $leaf = null, string $label = 'default'): array
    {
        return [$text, $leaf === null ? null : $leaf::class, $label];
    }

    public function failure(#[MethodProtocolAttribute] string $text): void
    {
        throw new RuntimeException('method failure');
    }

    public function missing(string $value): void {}
}

$root = sys_get_temp_dir().'/elide-method-protocol-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
try {
    (new Compiler)->run(new Configuration($root, classes: [MethodProtocolTarget::class], passes: ['container', 'methods'], intrinsics: ['framework.stock-helpers']));
    if (MethodProtocolAttribute::$events !== []) {
        throw new RuntimeException('Method planning instantiated an attribute.');
    }
    require $root.'/.elide/autoload.php';
    if (! isset(MethodDefinitions::TYPES[MethodProtocolTarget::class])) {
        throw new RuntimeException('Installed method cases were not compiled.');
    }
    $rows = [];
    foreach ([Container::class, Elide\Generated\Container::class] as $type) {
        $row = [];
        foreach (['success', 'override', 'factory', 'failure', 'missing'] as $scenario) {
            $container = new $type;
            MethodProtocolAttribute::$events = [];
            $container->afterResolvingAttribute(MethodProtocolAttribute::class, static function ($attribute, $value) {
                MethodProtocolAttribute::$events[] = ['after', $value];
            });
            $method = match ($scenario) {
                'failure' => 'failure', 'missing' => 'missing', default => 'success'
            };
            $callback = $scenario === 'factory' ? MethodProtocolTarget::class.'@'.$method : [new MethodProtocolTarget, $method];
            try {
                $result = $container->call($callback, $scenario === 'override' ? ['text' => 'explicit', 'label' => 'changed'] : []);
                $error = null;
            } catch (Throwable $exception) {
                $result = null;
                $error = [$exception::class, $exception->getMessage()];
            }
            $stack = (new ReflectionProperty(Container::class, 'buildStack'))->getValue($container);
            $row[$scenario] = [$result, $error, MethodProtocolAttribute::$events, $stack];
        }
        $rows[] = $row;
    }
    if ($rows[0] !== $rows[1]) {
        throw new RuntimeException('Compiled method values, attributes, errors or failed-call cleanup differ: '.json_encode($rows, JSON_THROW_ON_ERROR));
    }
    $policy = MethodPolicyProtocol::capture();
    $stack = $rows[1]['failure'][3];
    if (($policy['cleanup_on_failure'] && $stack !== []) || (! $policy['cleanup_on_failure'] && $stack !== [MethodProtocolTarget::class])) {
        throw new RuntimeException('The installed failed-call stack protocol was not exercised.');
    }
    echo "PASS installed method attributes, one/two-argument resolution, overrides, defaults, errors and failure cleanup\n";
} finally {
    Filesystem::remove($root);
}
