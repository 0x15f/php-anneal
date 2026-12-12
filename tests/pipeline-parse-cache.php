<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\FrameworkClass;
use Elide\Compiler\GeneratedSyntax;
use Elide\Compiler\PipelineParseCache;
use Elide\Support\Filesystem;
use Illuminate\Pipeline\Pipeline;
use PhpParser\PrettyPrinter\Standard;

$framework = new FrameworkClass(Pipeline::class, dirname(__DIR__), 'unused.php', true);
$classes = array_fill_keys([Pipeline::class, Illuminate\Routing\Pipeline::class], []);
if (! PipelineParseCache::specialize($framework->declaration, $classes, true)) {
    echo "PASS: unsupported pipeline parser declined.\n";
    exit;
}
$changed = clone $framework->declaration;
$changed->stmts = [GeneratedSyntax::method('protected function parsePipeString($pipe) { return [$pipe, []]; }')];
if (PipelineParseCache::specialize($changed, $classes, true)
    || PipelineParseCache::specialize($framework->declaration, $classes, false)) {
    throw new RuntimeException('Unproved or non-contract pipeline parsing accepted.');
}
$root = sys_get_temp_dir().'/elide-pipeline-parses-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $reflection = new ReflectionMethod(Pipeline::class, 'parsePipeString');
    $source = file($reflection->getFileName());
    array_splice($source, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1,
        [(new Standard)->prettyPrint([$framework->declaration->getMethod('parsePipeString')])."\n"]);
    Filesystem::write($root.'/Pipeline.php', implode('', $source));
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[1] === 'compiled') { require __DIR__.'/Pipeline.php'; }
eval('namespace Elide\\Generated; final class PipelinePlans { public static array $accepted = ["Illuminate\\\\Pipeline\\\\Pipeline"=>true,"Illuminate\\\\Routing\\\\Pipeline"=>true]; public const PIPELINES=[]; }');
class CustomParser extends Illuminate\Pipeline\Pipeline {
    protected function parsePipeString($pipe) { $GLOBALS['parses'][] = $pipe; return parent::parsePipeString($pipe); }
}
$native = new Illuminate\Pipeline\Pipeline;
$routing = new Illuminate\Routing\Pipeline;
$custom = new CustomParser;
$method = new ReflectionMethod(Illuminate\Pipeline\Pipeline::class, 'parsePipeString');
$out = [];
$GLOBALS['parses'] = [];
foreach ([$native, $routing, $custom] as $pipeline) {
    $method = new ReflectionMethod($pipeline, 'parsePipeString');
    foreach (['Stage', 'Stage:2', 'Stage:', 'Stage:one,two', 'Stage:one:two,,three', ':', '', '0', '00', '\\Stage:2'] as $pipe) {
        $out[] = $method->invoke($pipeline, $pipe);
        $result = $method->invoke($pipeline, $pipe);
        $result[0] = 'changed';
        $result[1][0] = 'changed';
        $reference =& $result[1][0];
        $reference = 'referenced';
        unset($reference);
        $out[] = $method->invoke($pipeline, $pipe);
    }
}
$method = new ReflectionMethod(Illuminate\Pipeline\Pipeline::class, 'parsePipeString');
$events = [];
set_error_handler(static function ($severity, $message) use (&$events) { $events[] = [$severity, $message]; return true; });
foreach ([null, 7, false, new class { public function __toString() { $GLOBALS['stringifies'] = ($GLOBALS['stringifies'] ?? 0) + 1; return 'Object:1'; } }, []] as $pipe) {
    try { $out[] = $method->invoke($native, $pipe); }
    catch (Throwable $error) { $out[] = [$error::class, $error->getMessage()]; }
}
restore_error_handler();
foreach (range(1, 80) as $i) { $out[] = $method->invoke($native, 'Dynamic:'.$i); }
$out[] = $method->invoke($native, str_repeat('a', 5000).':2');
$out[] = $GLOBALS['parses'];
$out[] = $events;
$out[] = $GLOBALS['stringifies'];
if ($argv[1] === 'compiled') {
    $cache = $method->getStaticVariables()['__elideParses'] ?? [];
    if (count($cache) !== 64 || ($cache['Stage:2'] ?? null) !== ['Stage', ['2']]) { throw new RuntimeException('Bounded parser cache failed to activate or retained mutated results.'); }
    if (array_filter(array_keys($cache), static fn ($key) => strlen((string) $key) > 4096)) { throw new RuntimeException('Oversized strings retained.'); }
}
echo json_encode($out, JSON_THROW_ON_ERROR);
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '') {
            throw new RuntimeException($mode.': '.$error);
        }
    }
    if ($outputs['native'] !== $outputs['compiled']) {
        throw new RuntimeException('Bounded parsing changed native behavior.');
    }
    echo "PASS: bounded immutable pipeline parse cache, fresh result copies, coercions/errors, routing/custom pipelines and parameter separators.\n";
} finally {
    Filesystem::remove($root);
}
