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
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;

final class ReturnLeaf {}
class ReturnAction
{
    public int $number = 1;

    public int $linked = 5;

    public array $values = [];

    public object $object;

    public static int $staticNumber = 7;

    public function __construct()
    {
        $this->values = ['plain' => 1, 'linked' => &$this->linked];
        $this->object = (object) ['value' => 1];
    }

    public function &number(ReturnLeaf $leaf): int
    {
        return $this->number;
    }

    public function &stream(): Generator
    {
        foreach ($this->values as &$value) {
            yield $value;
        }
    }

    public function &values(): array
    {
        return $this->values;
    }

    public function &object(): object
    {
        return $this->object;
    }

    public function &__invoke(): int
    {
        return $this->number;
    }

    public static function &shared(): int
    {
        return self::$staticNumber;
    }
}
final class ReturnChild extends ReturnAction {}

$root = sys_get_temp_dir().'/elide-reference-returns-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    $manifest = (new Compiler)->run(new Configuration($root, classes: [ReturnAction::class, ReturnChild::class], passes: ['container', 'methods', 'controllers'], intrinsics: ['framework.stock-helpers']));
    foreach (['methods', 'controllers'] as $pass) {
        foreach (['number', 'values', 'object', '__invoke', 'stream'] as $method) {
            if (! array_filter($manifest['diagnostics'], static fn ($d) => $d->pass === $pass && $d->status === 'compiled' && $d->symbol === ReturnChild::class.'::'.$method)) {
                throw new RuntimeException('Reference-return plan did not compile: '.$pass.' '.$method);
            }
        }
    }
    require $root.'/.elide/autoload.php';
    $containers = [new Container, new Elide\Generated\Container];
    $rows = [];
    foreach ($containers as $container) {
        $target = new ReturnChild;
        for ($warm = 0; $warm < 512; $warm++) {
            $container->call([$target, 'number']);
        }
        $container->instance(ReturnAction::class, $target);
        $number = $container->call([$target, 'number']);
        $number = 20;
        $array = $container->call([$target, 'values']);
        $array['plain'] = 20;
        $array['linked'] = 30;
        $object = $container->call([$target, 'object']);
        $object->value = 40;
        $object = (object) ['value' => 90];
        ReturnAction::$staticNumber = 7;
        $static = $container->call(ReturnAction::class.'::shared');
        $static = 90;
        $factory = $container->call(ReturnAction::class.'@number');
        $factory = 100;
        $invoked = $container->call($target);
        $invoked = 100;
        $warnings = [];
        set_error_handler(static function ($number, $message) use (&$warnings): bool {
            $warnings[] = [$number, $message];

            return true;
        });
        try {
            $reference = &$container->call([$target, 'number']);
            $reference = 200;
        } finally {
            restore_error_handler();
        }
        $streamTarget = new ReturnChild;
        foreach ($container->call([$streamTarget, 'stream']) as &$cell) {
            $cell += 10;
        }
        unset($cell);
        if ($streamTarget->values !== ['plain' => 11, 'linked' => 15] || $streamTarget->linked !== 15) {
            throw new RuntimeException('Reference-yielding container generator was detached.');
        }
        $rows[] = [$target->number, $target->values, $target->linked, $target->object->value, ReturnAction::$staticNumber, $warnings];
    }
    if ($rows[0] !== $rows[1] || array_slice($rows[0], 0, 5) !== [1, ['plain' => 1, 'linked' => 30], 30, 40, 7]) {
        throw new RuntimeException('Container wrapper leaked a reference or detached an existing nested/object reference.');
    }
    $rows = [];
    foreach ([new ControllerDispatcher($containers[0]), new Elide\Generated\ControllerDispatcher($containers[1])] as $dispatcher) {
        $target = new ReturnChild;
        $route = new Route(['GET'], '/', []);
        $route->bind(Request::create('/'));
        $number = $dispatcher->dispatch($route, $target, 'number');
        $number = 20;
        $array = $dispatcher->dispatch($route, $target, 'values');
        $array['plain'] = 20;
        $array['linked'] = 30;
        $object = $dispatcher->dispatch($route, $target, 'object');
        $object->value = 40;
        $object = new stdClass;
        $streamTarget = new ReturnChild;
        foreach ($dispatcher->dispatch($route, $streamTarget, 'stream') as &$cell) {
            $cell += 10;
        }
        unset($cell);
        if ($streamTarget->values !== ['plain' => 11, 'linked' => 15] || $streamTarget->linked !== 15) {
            throw new RuntimeException('Reference-yielding route generator was detached.');
        }
        $rows[] = [$target->number, $target->values, $target->object->value];
    }
    if ($rows[0] !== $rows[1] || $rows[0] !== [1, ['plain' => 1, 'linked' => 30], 40]) {
        throw new RuntimeException('Controller wrapper reference policy changed.');
    }
    echo "PASS: reference-return instance/static/inherited/factory/invokable/controller plans, detached wrapper results and preserved nested/object identity.\n";
} finally {
    Filesystem::remove($root);
}
