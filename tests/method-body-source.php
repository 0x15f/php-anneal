<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\MethodBodySource;
use Elide\Source\Syntax;
use Elide\Support\Filesystem;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;

$root = sys_get_temp_dir().'/elide-method-body-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $source = <<<'SOURCE'
<?php
declare(strict_types=1);
namespace BodySourceFixture;
/**
 * Native declaration documentation.
 */
class Sample {
    public function prefix() {
        return [__FILE__, __DIR__, __LINE__];
    }
    public function replacement() {
        return [
            \count([]),
            __FILE__,
            __DIR__,
            __LINE__,
        ];
    }
    public function closure() {
        return function () { return [__FILE__, __DIR__, __LINE__]; };
    }
}
SOURCE;
    Filesystem::write($root.'/native.php', $source);
    $finder = new NodeFinder;
    $method = $finder->findFirst(Syntax::file($root.'/native.php'), static fn (Node $node) => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === 'replacement');
    if (! $method instanceof Node\Stmt\ClassMethod) {
        throw new RuntimeException('Missing body fixture method.');
    }
    $body = (new NodeTraverser(new CloningVisitor, new class extends NodeVisitorAbstract
    {
        public function leaveNode(Node $node): ?Node
        {
            return $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && $node->name->toString() === 'count'
                ? new Node\Scalar\Int_(0) : null;
        }
    }))->traverse($method->stmts);
    $generated = MethodBodySource::render($root.'/native.php', 'BodySourceFixture\\Sample',
        ['replacement' => $body], ['prefix' => 'if (false) { return []; }'], 'true');
    if (substr_count($generated, "\n") !== substr_count($source, "\n")) {
        throw new RuntimeException('Native source line count changed.');
    }
    Filesystem::write($root.'/owned.php', $generated);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require $argv[1];
$object = new BodySourceFixture\Sample;
$class = new ReflectionClass($object);
$closure = $object->closure();
$function = new ReflectionFunction($closure);
echo json_encode([$class->getDocComment(), $class->getStartLine(), $class->getEndLine(), $object->prefix(), $object->replacement(), $closure(), $function->getStartLine(), $function->getEndLine()], JSON_THROW_ON_ERROR);
SOURCE);
    $results = [];
    foreach (['native', 'owned'] as $mode) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, $root.'/run.php', $root.'/'.$mode.'.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '') {
            throw new RuntimeException('Body source child failed: '.$output.$error);
        }
        $results[$mode] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
    if ($results['native'] !== $results['owned']) {
        throw new RuntimeException('Method source coordinates, magic values, or declaration documentation changed: '.json_encode($results));
    }
    foreach ([
        'ticks' => str_replace('declare(strict_types=1);', 'declare(strict_types=1); declare(ticks=1);', $source),
        'namespace-ticks' => str_replace('namespace BodySourceFixture;', 'namespace BodySourceFixture; declare(ticks=1);', $source),
        'method-ticks' => str_replace('return [__FILE__, __DIR__, __LINE__];', 'declare(ticks=1); return [__FILE__, __DIR__, __LINE__];', $source),
        'include' => str_replace('return [__FILE__, __DIR__, __LINE__];', 'include "relative.php"; return [];', $source),
        'eval' => str_replace('return [__FILE__, __DIR__, __LINE__];', 'eval("return 1;"); return [];', $source),
        'anonymous' => str_replace('return [__FILE__, __DIR__, __LINE__];', 'return new class {};', $source),
    ] as $case => $unsupported) {
        $path = $root.'/'.$case.'.php';
        Filesystem::write($path, $unsupported);
        try {
            MethodBodySource::render($path, 'BodySourceFixture\\Sample', prefixes: ['prefix' => 'if (false) { return []; }']);
            throw new RuntimeException('Unsafe SDK source remained eligible: '.$case);
        } catch (LogicException) {
            // Native execution hooks and identity-sensitive files are not moved.
        }
    }
    try {
        MethodBodySource::render($root.'/native.php', 'BodySourceFixture\\Sample', prefixes: ['prefix' => "\$x = 'literal\nnewline';"]);
        throw new RuntimeException('Literal newline prefix remained eligible.');
    } catch (LogicException) {
        // Metadata prefixes cannot move unaffected native declarations.
    }
    echo "PASS: SDK body replacement preserves file/dir/line values, doc comments, closure ranges and rejects lexical hooks/unsafe identity.\n";
} finally {
    Filesystem::remove($root);
}
