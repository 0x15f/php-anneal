<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\RouterMiddlewareCompiler;
use Elide\Runtime\FrameworkOverlay;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;

if (PHP_VERSION_ID < 80400) {
    echo "SKIP: router property hooks require PHP 8.4.\n";

    return;
}

if (($argv[1] ?? null) === 'child') {
    $directory = $argv[2];
    $mode = $argv[3];
    spl_autoload_register(static function ($class) use ($directory) {
        if ($class === 'Illuminate\\Routing\\Router') {
            require $directory.'/Router.php';
        }
    }, true, true);
    if ($mode === 'build') {
        $compiler = new RouterMiddlewareCompiler;
        $result = $compiler->compile($directory.'/unrelated', true);
        foreach ($result['files'] as $file => $source) {
            Filesystem::write($directory.'/'.$file, $source);
        }
        Filesystem::write($directory.'/map.php', '<?php return '.var_export($result['map'], true).';');
        echo json_encode(['compiled' => $result['files'] !== [], 'diagnostics' => $compiler->diagnostics], JSON_THROW_ON_ERROR);

        return;
    }
    if ($mode === 'compiled') {
        FrameworkOverlay::install(require $directory.'/map.php', $directory);
    }
    $router = new Router(new Dispatcher(new Container));
    $GLOBALS['routerHookReads'] = [];
    if (file_exists($directory.'/magic')) {
        Closure::bind(function () {
            unset($this->middleware, $this->middlewareGroups);
        }, $router, $router)();
        echo json_encode([$router->resolveMiddleware([]), $GLOBALS['routerHookReads']], JSON_THROW_ON_ERROR);

        return;
    }
    $results = [];
    foreach (range(1, 3) as $_) {
        $results[] = $router->resolveMiddleware(['stdClass:2']);
    }
    echo json_encode([$results, $GLOBALS['routerHookReads']], JSON_THROW_ON_ERROR);

    return;
}

$directory = sys_get_temp_dir().'/elide-router-hooks-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
$child = static function (string $mode) use ($directory): string {
    $process = proc_open([PHP_BINARY, __FILE__, 'child', $directory, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $error !== '') {
        throw new RuntimeException('Router hook child failed: '.$output.$error);
    }

    return $output;
};
try {
    $native = file_get_contents((new ReflectionClass(Router::class))->getFileName());
    $legacy = str_starts_with(Application::VERSION, '12.')
        && ! method_exists(Collection::class, 'newInstance');
    foreach (['middleware', 'middlewareGroups', 'middlewarePriority'] as $property) {
        $visibility = $property === 'middlewarePriority' ? 'public' : 'protected';
        $declaration = $visibility.' $'.$property.' = [];';
        $hooked = $visibility.' array $'.$property.' = [] { get { $GLOBALS[\'routerHookReads\'][] = '.var_export($property, true).'; return $this->'.$property.'; } }';
        $source = str_replace($declaration, $hooked, $native, $count);
        if ($count !== 1) {
            throw new RuntimeException('Router hook fixture declaration is unsupported: '.$property);
        }
        Filesystem::write($directory.'/Router.php', $source);
        $build = json_decode($child('build'), true, flags: JSON_THROW_ON_ERROR);
        $expected = $child('native');
        $actual = $child('compiled');
        if ($expected !== $actual) {
            throw new RuntimeException('Router property-hook differential mismatch for '.$property.': '.json_encode([$expected, $actual]));
        }
        $reason = $legacy ? 'newInstance is unavailable' : 'ordinary mapping and priority properties';
        if ($build['compiled'] || ! str_contains($build['diagnostics'][0]['reason'], $reason)) {
            throw new RuntimeException('Hooked Router storage was incorrectly specialized: '.$property);
        }
    }
    Filesystem::write($directory.'/magic', '');
    foreach (['__get' => 'return [];', '__isset' => 'return false;'] as $accessor => $return) {
        $lines = explode("\n", $native);
        array_splice($lines, (new ReflectionClass(Router::class))->getEndLine() - 1, 0, [
            'public function '.$accessor.'($name) { $GLOBALS[\'routerHookReads\'][] = $name; '.$return.' }',
        ]);
        Filesystem::write($directory.'/Router.php', implode("\n", $lines));
        $build = json_decode($child('build'), true, flags: JSON_THROW_ON_ERROR);
        $reason = $legacy ? 'newInstance is unavailable' : 'storage without magic accessors';
        if ($build['compiled'] || ! str_contains($build['diagnostics'][0]['reason'], $reason) || $child('native') !== $child('compiled')) {
            throw new RuntimeException('Magic Router storage was incorrectly specialized: '.$accessor);
        }
    }
    echo "PASS: hooked and magic Router storage retains native property reads, including unset maps.\n";
} finally {
    Filesystem::remove($directory);
}
