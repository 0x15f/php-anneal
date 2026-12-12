<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Container\Util;

$root = sys_get_temp_dir().'/elide-dependency-protocol-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    foreach (['resolveDependencies', 'getParameterClassName', 'getContextualAttributeFromDependency', 'file-hooks'] as $method) {
        $directory = $root.'/'.$method;
        mkdir($directory, 0700);
        // Container has standalone helper calls that remain tickable across PHP
        // versions; Util's assignment/return-only path has no ticks on PHP 8.6.
        $owner = in_array($method, ['resolveDependencies', 'file-hooks'], true) ? Container::class : Util::class;
        $reflection = new ReflectionMethod($owner, $method === 'file-hooks' ? 'build' : $method);
        $source = file_get_contents($reflection->getFileName());
        $signature = $method === 'resolveDependencies' ? 'protected function resolveDependencies(array $dependencies)' : 'public static function '.$method.'('.($method === 'getParameterClassName' ? '$parameter' : '$dependency').')';
        $count = 0;
        $source = preg_replace('/('.preg_quote($signature, '/').'\s*\{)/', '$1'."\n".'        $GLOBALS[\'protocolCalls\'] = ($GLOBALS[\'protocolCalls\'] ?? 0) + 1;', $source, 1, $count);
        if ($method === 'file-hooks') {
            $source = str_replace('<?php', '<?php declare(ticks=1);', file_get_contents($reflection->getFileName()), $count);
        }
        if ($count !== 1) {
            throw new RuntimeException('Synthetic SDK mutation did not match its target.');
        }
        Filesystem::write($directory.'/Sdk.php', $source);
        Filesystem::write($directory.'/app/Classes.php', '<?php class ProtocolLeaf { public function __construct() {} } class ProtocolRoot { public function __construct(public ProtocolLeaf $leaf) {} }');
        Filesystem::write($directory.'/run.php', <<<'SOURCE'
<?php
require $argv[1];
require __DIR__.'/Sdk.php';
require __DIR__.'/app/Classes.php';
$config = new Elide\Configuration(__DIR__, sources: [], classes: [ProtocolRoot::class, ProtocolLeaf::class], passes: ['container', 'graphs'], intrinsics: ['framework.stock-helpers', 'graphs.stages', 'graphs.pure']);
$manifest = (new Elide\Compiler\Compiler)->run($config);
if (isset($GLOBALS['protocolCalls'])) { throw new RuntimeException('Compilation invoked dependency resolution.'); }
require __DIR__.'/.elide/autoload.php';
if ((new ReflectionMethod(Elide\Generated\Container::class, 'build'))->getDeclaringClass()->getName() !== Illuminate\Container\Container::class) {
    throw new RuntimeException('Changed SDK dependency protocol still specialized constructors.');
}
if ($argv[2] === 'file-hooks') {
    if ((new ReflectionClass(Illuminate\Container\Container::class))->getFileName() !== __DIR__.'/Sdk.php') { throw new RuntimeException('File-hook SDK fixture was not loaded.'); }
    register_tick_function(static function () { $GLOBALS['protocolCalls'] = ($GLOBALS['protocolCalls'] ?? 0) + 1; });
}
$rows = [];
foreach ([Illuminate\Container\Container::class, Elide\Generated\Container::class] as $type) {
    $before = $GLOBALS['protocolCalls'] ?? 0;
    $object = (new $type)->make(ProtocolRoot::class);
    $rows[] = [$object->leaf::class, ($GLOBALS['protocolCalls'] ?? 0) - $before];
}
if ($rows[0] !== $rows[1] || $rows[0][1] < 1) { throw new RuntimeException('Changed SDK protocol effects were not preserved: '.json_encode($rows, JSON_THROW_ON_ERROR)); }
$protocolFallback = array_filter($manifest['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'container' && $diagnostic->status === 'fallback' && str_contains($diagnostic->reason, 'protocol'));
if ($protocolFallback === []) { throw new RuntimeException('Missing dependency protocol fallback diagnostic.'); }
echo "PASS changed SDK dependency protocol retains native construction\n";
SOURCE);
        $flags = [];
        foreach (['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size'] as $setting) {
            $flags[] = '-d';
            $flags[] = $setting.'='.ini_get($setting);
        }
        $pipes = [];
        $process = proc_open([PHP_BINARY, ...$flags, $directory.'/run.php', dirname(__DIR__).'/vendor/autoload.php', $method], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException($method.': '.$output.$error);
        }
    }
    echo "PASS SDK dependency loop and parameter/attribute helper body substitutions retain native effects without compilation-time resolution\n";
} finally {
    Filesystem::remove($root);
}
