<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\RouterMiddlewareCompiler;
use Elide\Support\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Collection;

$root = sys_get_temp_dir().'/elide-router-middleware-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $compiler = new RouterMiddlewareCompiler;
    $overlay = $compiler->compile($root, true);
    $legacy = str_starts_with(Application::VERSION, '12.')
        && ! method_exists(Collection::class, 'newInstance');
    $specialized = isset($overlay['files']['framework/Router.php']);
    if ($legacy && ($specialized || ! str_contains($compiler->diagnostics[0]->reason, 'newInstance is unavailable'))) {
        throw new RuntimeException('Legacy Collection protocol must explicitly retain native Router middleware.');
    }
    if (! $legacy && ! $specialized) {
        throw new RuntimeException('Router middleware shortcut did not compile: '.json_encode($compiler->diagnostics));
    }
    if ((new RouterMiddlewareCompiler)->compile($root, false) !== ['files' => [], 'map' => []]) {
        throw new RuntimeException('Dynamic-helper mode unexpectedly specialized middleware resolution.');
    }
    foreach ($overlay['files'] as $file => $contents) {
        Filesystem::write($root.'/'.$file, $contents);
    }
    Filesystem::write($root.'/map.php', '<?php return '.var_export($overlay['map'], true).';');
    Filesystem::write($root.'/child.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; $specialized = '.var_export($specialized, true).';'.<<<'PHP'

$compiled = str_starts_with($argv[1], 'compiled');
$substitute = str_ends_with($argv[1], '-substitute');
if ($substitute) { eval('namespace Illuminate\\Routing; class MiddlewareNameResolver { public static array $calls = []; public static function resolve($name, $map, $groups) { self::$calls[] = is_string($name) ? $name : \'closure\'; return $name; } }'); }
if ($compiled) { \Elide\Runtime\FrameworkOverlay::install(require __DIR__.'/map.php', __DIR__); }
$loads = [];
spl_autoload_register(static function ($class) use (&$loads) {
    if (in_array($class, ['Illuminate\\Support\\Collection', 'Illuminate\\Support\\Arr', 'Illuminate\\Routing\\MiddlewareNameResolver', 'Illuminate\\Routing\\SortedMiddleware', 'RouterMissing'], true)) { $loads[] = $class; }
}, true, true);
interface RouterPriority {}
class RouterFirst implements RouterPriority {}
class RouterSecond extends RouterFirst {}
class RouterThird {}
$router = new \Illuminate\Routing\Router(new \Illuminate\Events\Dispatcher(new \Illuminate\Container\Container));
$results = [];
$normalize = static fn ($values) => array_map(static fn ($value) => $value instanceof Closure ? 'closure' : $value, $values);
$check = static function ($middleware, $excluded = []) use ($router, &$results, $normalize) {
    $results[] = $normalize($router->resolveMiddleware($middleware, $excluded));
};
$check([RouterFirst::class.':2']); // Cold dependencies must preserve native load order.
$check([RouterFirst::class.':2']); // Warm shortcut.
$check([]);
$check(['key' => RouterFirst::class, 9 => RouterThird::class, 10 => RouterFirst::class]);
$check([RouterFirst::class.':', RouterFirst::class.':1,2', '\\'.RouterFirst::class]);
$router->middlewarePriority = [RouterThird::class, RouterPriority::class];
$check([RouterSecond::class, RouterThird::class]);
$router->middlewarePriority = [RouterPriority::class, RouterThird::class];
$check([RouterThird::class, RouterSecond::class]);
$router->aliasMiddleware(RouterFirst::class, RouterThird::class);
$check([RouterFirst::class.':2']);
$router->aliasMiddleware(RouterFirst::class, RouterSecond::class);
$check([RouterFirst::class]);
$router->aliasMiddleware(RouterFirst::class, null);
$check([RouterFirst::class]);
$closure = static fn ($request, $next) => $next($request);
$router->aliasMiddleware('inline', $closure);
$check(['inline', $closure]);
$router->middlewareGroup('inner', [RouterThird::class]);
$router->middlewareGroup('outer', ['inner', RouterFirst::class.':3']);
$check(['outer']);
$router->middlewareGroup('outer', [RouterSecond::class]);
$check(['outer']);
$check([RouterSecond::class, RouterThird::class], [RouterFirst::class]);
$check([RouterSecond::class, RouterThird::class], [RouterThird::class]);
$check(['RouterMissing']);
$name = RouterThird::class;
$input = [&$name];
$output = $router->resolveMiddleware($input);
$name = RouterSecond::class;
$results[] = $output; // Native map/flatten detaches input references.
class RouterMappings extends ArrayObject {
    public static array $reads = [];
    public function offsetExists(mixed $key): bool { self::$reads[] = ['exists', $key]; return parent::offsetExists($key); }
    public function offsetGet(mixed $key): mixed { self::$reads[] = ['get', $key]; return parent::offsetGet($key); }
}
$aliases = new ReflectionProperty($router, 'middleware');
$groups = new ReflectionProperty($router, 'middlewareGroups');
$aliases->setValue($router, new RouterMappings([RouterFirst::class => RouterThird::class]));
$groups->setValue($router, new RouterMappings([]));
$check([RouterFirst::class]);
$results[] = RouterMappings::$reads;
$aliases->setValue($router, []);
$groups->setValue($router, []);
class RouterCustom extends \Illuminate\Routing\Router {
    public array $calls = [];
    protected function sortMiddleware(\Illuminate\Support\Collection $middlewares) { $this->calls[] = $middlewares->all(); return parent::sortMiddleware($middlewares); }
}
$custom = new RouterCustom(new \Illuminate\Events\Dispatcher(new \Illuminate\Container\Container));
$results[] = $custom->resolveMiddleware([RouterFirst::class]);
$results[] = $custom->calls;
if ($compiled && $specialized) {
    $accepted = new ReflectionProperty(\Illuminate\Routing\Router::class, '__elideMiddlewareDependencies');
    if ($accepted->getValue() !== ! $substitute) { throw new RuntimeException('Warm shortcut dependency guard never accepted.'); }
    if ((new ReflectionClass(\Illuminate\Routing\Router::class))->getFileName() !== __DIR__.'/framework/Router.php') { throw new RuntimeException('Router overlay was not active.'); }
}
echo json_encode([$results, $loads, $substitute ? \Illuminate\Routing\MiddlewareNameResolver::$calls : []], JSON_THROW_ON_ERROR);
PHP);
    $outputs = [];
    foreach (['native', 'compiled', 'native-substitute', 'compiled-substitute'] as $mode) {
        $process = proc_open([PHP_BINARY, $root.'/child.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '') {
            throw new RuntimeException('Router middleware child failed: '.$output.$error);
        }
        $outputs[] = $output;
    }
    if ($outputs[0] !== $outputs[1] || $outputs[2] !== $outputs[3]) {
        throw new RuntimeException('Router middleware differential mismatch: '.json_encode($outputs));
    }
    echo "PASS: router middleware aliases, groups, exclusions, closures, priorities, duplicates, references, subclasses and cold autoload order.\n";
} finally {
    Filesystem::remove($root);
}
