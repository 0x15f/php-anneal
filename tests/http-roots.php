<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Compiler\GeneratedSyntax;
use Elide\Compiler\HttpRoots;
use Elide\Configuration;
use Elide\Generated\Container;
use Elide\Support\Filesystem;
use Fruitcake\Cors\CorsService;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustHosts;

$roots = HttpRoots::classes();
if (! in_array(HandleCors::class, $roots, true)
    || ! in_array(PreventRequestsDuringMaintenance::class, $roots, true)
    || count($roots) !== count(array_unique($roots))) {
    throw new RuntimeException('Installed SDK global middleware constructor roots were not discovered.');
}

$source = <<<'PHP'
public function getGlobalMiddleware() {
    $middleware = $this->global ?: array_values(array_filter([
        \Illuminate\Http\Middleware\HandleCors::class,
        $this->trustHosts ? \Illuminate\Http\Middleware\TrustHosts::class : null,
        \Illuminate\Http\Middleware\HandleCors::class,
    ]));
    return $middleware;
}
PHP;
$names = HttpRoots::fromGetter(GeneratedSyntax::method($source));
if ($names !== [HandleCors::class, TrustHosts::class]) {
    throw new RuntimeException('Literal and optional stock middleware roots were not retained once.');
}
foreach ([
    str_replace('array_values(', 'custom_values(', $source),
    str_replace('array_filter(', 'array_filter_custom(', $source),
    str_replace('$this->global ?:', '$this->global ??', $source),
    str_replace('$this->trustHosts', '$this->unknownPolicy', $source),
    str_replace(' : null', ' : false', $source),
    str_replace('\\Illuminate\\Http\\Middleware\\HandleCors::class', 'new \\stdClass', $source),
    str_replace('\\Illuminate\\Http\\Middleware\\HandleCors::class', '\\stdClass::class', $source),
    str_replace('\\Illuminate\\Http\\Middleware\\HandleCors::class', '\\Illuminate\\Http\\Middleware\\MissingSyntheticClass::class', $source),
    str_replace('public function', 'protected function', $source),
    str_replace('public function', 'public static function', $source),
    str_replace('getGlobalMiddleware()', 'getGlobalMiddleware($input)', $source),
    str_replace('array_filter([', 'array_filter([...', $source),
] as $unknown) {
    if (HttpRoots::fromGetter(GeneratedSyntax::method($unknown)) !== []) {
        throw new RuntimeException('Unknown SDK default middleware source did not decline discovery.');
    }
}
$root = sys_get_temp_dir().'/elide-http-roots-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    mkdir($root.'/app');
    Filesystem::write($root.'/composer.json', '{"name":"synthetic/http-roots"}');
    try {
        new Configuration($root, passes: [], intrinsics: ['http.middleware', 'framework.stock-helpers']);
        throw new RuntimeException('HTTP middleware intrinsic accepted without the container pass.');
    } catch (InvalidArgumentException $error) {
        if ($error->getMessage() !== 'http.middleware requires the container pass.') {
            throw $error;
        }
    }
    (new Compiler)->run(new Configuration($root, output: '.native-roots', passes: ['container']));
    $plain = file_get_contents($root.'/.native-roots/BuildsServices.php');
    if (str_contains($plain, 'case \\Illuminate\\Http\\Middleware\\HandleCors::class:')) {
        throw new RuntimeException('Default constructor roots unexpectedly expanded.');
    }
    (new Compiler)->run(new Configuration($root, passes: ['container'], intrinsics: ['http.middleware', 'framework.stock-helpers']));
    $compiled = file_get_contents($root.'/.elide/BuildsServices.php');
    foreach ($roots as $name) {
        if (! str_contains($compiled, 'case \\'.$name.'::class:')) {
            throw new RuntimeException('Opt-in HTTP constructor root was omitted: '.$name);
        }
    }
    require $root.'/.elide/autoload.php';
    $container = new Container;
    $container->instance(Illuminate\Contracts\Container\Container::class, $container);
    $cors = new CorsService([]);
    $container->instance(CorsService::class, $cors);
    $resolved = 0;
    $container->afterResolving(HandleCors::class, static function () use (&$resolved) {
        $resolved++;
    });
    for ($i = 0; $i < 3; $i++) {
        $middleware = $container->make(HandleCors::class);
        if ((new ReflectionProperty($middleware, 'container'))->getValue($middleware) !== $container
            || (new ReflectionProperty($middleware, 'cors'))->getValue($middleware) !== $cors) {
            throw new RuntimeException('HTTP middleware constructor did not retain live dependencies.');
        }
    }
    if ($resolved !== 3) {
        throw new RuntimeException('HTTP middleware construction dropped resolving callbacks.');
    }
} finally {
    Filesystem::remove($root);
}
echo "PASS: inert SDK HTTP constructor roots, source fallback, explicit opt-in and live constructor dependencies/callbacks.\n";
