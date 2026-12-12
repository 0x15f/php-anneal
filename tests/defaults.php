<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixtures/Services.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Generated\ControllerDispatcher;
use Elide\Support\Filesystem;
use Elide\Tests\Fixtures\Leaf;
use Elide\Tests\Fixtures\OtherLeaf;
use Elide\Tests\Fixtures\Port;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

enum Choice
{
    case First;
    case Second;
}
final class Defaults
{
    public function __construct(public ?string $name = 'default', public array $options = ['a' => [1, false]], public Choice $choice = Choice::First) {}
}
final class OptionalPort
{
    public function __construct(public ?Port $port = null) {}
}
final class LiveDefault
{
    public function __construct(public string $value = \ELIDE_LIVE_DEFAULT, public int $expression = 3 * 7) {}
}
final class ConditionalExpressionDefault
{
    public function __construct(public string $value = \ELIDE_DEFAULT_BRANCH ? 'selected' : 'other', public string $short = \ELIDE_DEFAULT_TEXT ?: 'empty') {}

    public function action(string $value = \ELIDE_DEFAULT_BRANCH ? 'selected' : 'other'): string
    {
        return $value;
    }
}
final class ArrayExpressionDefault
{
    public function __construct(public array $values = ['key' => 'before', ...\ELIDE_DEFAULT_ITEMS, 'tail'], public int $selected = \ELIDE_DEFAULT_ITEMS['nested'][1]) {}

    public function action(array $values = [...\ELIDE_DEFAULT_ITEMS, 'tail']): array
    {
        return $values;
    }
}
final class DefaultObject
{
    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }
}
final class ObjectDefault
{
    public function __construct(public DefaultObject $object = new DefaultObject) {}

    public function action(DefaultObject $object = new DefaultObject): void {}
}
final class PrivateDefault
{
    private const VALUE = 'declaration-scope';

    public function __construct(public string $value = self::VALUE) {}
}
if (true) {
    final class ConditionalDefault
    {
        public function __construct(public Port $port) {}
    }
}
$root = sys_get_temp_dir().'/elide-defaults-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
$count = 0;
function expectDefault(bool $ok, string $message): void
{
    global $count;
    $count++;
    if (! $ok) {
        throw new RuntimeException($message);
    }
}
try {
    (new Compiler)->run(new Configuration($root, classes: [Defaults::class, OptionalPort::class, Leaf::class, OtherLeaf::class,
        ArrayExpressionDefault::class, ConditionalExpressionDefault::class, LiveDefault::class, ObjectDefault::class, PrivateDefault::class, ConditionalDefault::class], passes: ['container', 'methods', 'controllers'], intrinsics: ['framework.stock-helpers']));
    expectDefault(DefaultObject::$constructed === 0, 'Compilation does not execute object default initializers');
    expectDefault(! str_contains(file_get_contents($root.'/.elide/BuildsServices.php'), 'case \\ConditionalDefault::class'), 'Observed conditional declarations do not become fixed constructor recipes');
    expectDefault(str_contains(file_get_contents($root.'/.elide/BuildsServices.php'), 'case \\ConditionalExpressionDefault::class'), 'Conditional expressions have generated constructor plans');
    expectDefault(str_contains(file_get_contents($root.'/.elide/BuildsServices.php'), 'case \\ArrayExpressionDefault::class'), 'Array expressions have generated constructor plans');
    define('ELIDE_DEFAULT_ITEMS', ['key' => 'replacement', 8 => 'numeric', 'nested' => [1, 7]]);
    define('ELIDE_DEFAULT_BRANCH', true);
    define('ELIDE_DEFAULT_TEXT', '');
    define('ELIDE_LIVE_DEFAULT', 'defined-after-compilation');
    require $root.'/.elide/autoload.php';
    foreach ([new Container, new Elide\Generated\Container] as $container) {
        $array = $container->make(ArrayExpressionDefault::class);
        $expected = ['key' => 'replacement', 0 => 'numeric', 'nested' => [1, 7], 1 => 'tail'];
        expectDefault($array->values === $expected && $array->selected === 7, 'Array spread preserves key replacement, numeric reindexing and nested constant lookup');
        expectDefault($container->call([$array, 'action']) === $expected, 'Array spread method defaults retain runtime evaluation');
        $arrayRoute = (new Route(['GET'], '/', []))->bind(Request::create('/'));
        $arrayDispatcher = $container instanceof Elide\Generated\Container ? new ControllerDispatcher($container) : new Illuminate\Routing\ControllerDispatcher($container);
        expectDefault($arrayDispatcher->dispatch($arrayRoute, $array, 'action') === $expected, 'Array spread controller defaults retain runtime evaluation');
        $conditional = $container->make(ConditionalExpressionDefault::class);
        expectDefault($conditional->value === 'selected' && $conditional->short === 'empty', 'Conditional defaults evaluate constants defined after compilation');
        expectDefault($container->call([$conditional, 'action']) === 'selected', 'Conditional method defaults retain runtime evaluation');
        $route = (new Route(['GET'], '/', []))->bind(Request::create('/'));
        $dispatcher = $container instanceof Elide\Generated\Container
            ? new ControllerDispatcher($container)
            : new Illuminate\Routing\ControllerDispatcher($container);
        expectDefault($dispatcher->dispatch($route, $conditional, 'action') === 'selected', 'Conditional controller defaults retain runtime evaluation');
        $live = $container->make(LiveDefault::class);
        expectDefault($live->value === 'defined-after-compilation' && $live->expression === 21, 'Constant/default expressions remain runtime expressions');
        $container->when(LiveDefault::class)->needs('$expression')->give('12');
        expectDefault($container->make(LiveDefault::class)->expression === 12, 'Reflected construction retains weak scalar coercion');
        expectDefault($container->make(PrivateDefault::class)->value === 'declaration-scope', 'Private constant scope retains fallback');
        $defaults = $container->make(Defaults::class);
        expectDefault($defaults->name === 'default' && $defaults->options === ['a' => [1, false]] && $defaults->choice === Choice::First, 'Literal/array/enum defaults');
        $container->when(Defaults::class)->needs('$name')->give(static fn () => null);
        expectDefault($container->make(Defaults::class)->name === null, 'Contextual null does not fall through to default');
        expectDefault($container->make(OptionalPort::class)->port === null, 'Unbound optional class default');
        $container->when(OptionalPort::class)->needs(Port::class)->give(OtherLeaf::class);
        $stock = new Container;
        $stock->when(OptionalPort::class)->needs(Port::class)->give(OtherLeaf::class);
        expectDefault(get_debug_type($container->make(OptionalPort::class)->port) === get_debug_type($stock->make(OptionalPort::class)->port), 'Version-specific contextual default policy');
        $container->bind(Port::class, Leaf::class);
        expectDefault($container->make(OptionalPort::class)->port instanceof OtherLeaf, 'Contextual class binding beats global class binding');
    }
    echo "PASS: $count default-policy checks.\n";
} finally {
    Filesystem::remove($root);
}
