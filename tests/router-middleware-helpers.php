<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\RouterMiddlewareCompiler;

if (($argv[1] ?? null) === 'child') {
    $namespace = $argv[2];
    $helper = $argv[3];
    eval('namespace '.$namespace.'; function '.$helper.'(...$arguments) { return \\'.$helper.'(...$arguments); }');
    $compiler = new RouterMiddlewareCompiler;
    $result = $compiler->compile(dirname(__DIR__), true);
    if ($result !== ['files' => [], 'map' => []]
        || ! str_contains($compiler->diagnostics[0]->reason, 'stock dependency-helper namespaces')) {
        throw new RuntimeException('Existing dependency helper was not rejected: '.$namespace.'\\'.$helper);
    }

    return;
}

foreach ([
    'Illuminate\\Support' => ['is_null', 'is_scalar', 'array_values', 'array_keys', 'array_map', 'array_combine', 'is_array'],
    'Illuminate\\Support\\Traits' => ['func_num_args'],
    'Illuminate\\Routing' => ['array_pad', 'explode', 'is_null'],
] as $namespace => $helpers) {
    foreach ($helpers as $helper) {
        $process = proc_open([PHP_BINARY, __FILE__, 'child', $namespace, $helper], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '' || $output !== '') {
            throw new RuntimeException('Router helper child failed: '.$output.$error);
        }
    }
}
echo "PASS: existing Collection, Arr, Conditionable and resolver helper substitutes reject flat middleware specialization.\n";
