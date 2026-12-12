<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\BuildContext;
use Elide\Compiler\ReceiverHints;
use Elide\Support\Filesystem;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/** Model PHP 8.5's null-key diagnostic on older test runtimes as well. */
function emptyContextArrayKey(mixed $key): mixed
{
    if ($key === null) {
        throw new RuntimeException('An empty context produced a null array offset.');
    }

    return $key;
}

$root = sys_get_temp_dir().'/elide-empty-contexts-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$parser = (new ParserFactory)->createForNewestSupportedVersion();
$printer = new Standard;
try {
    // Exercise the production classes with null-key checks at actual array access,
    // rather than requiring a particular implementation of empty-stack handling.
    foreach (['src/Compiler/ReceiverHints.php', 'src/BuildContext.php'] as $source) {
        $nodes = $parser->parse(file_get_contents(dirname(__DIR__).'/'.$source));
        $nodes = (new NodeTraverser(new class extends NodeVisitorAbstract
        {
            public function leaveNode(Node $node): ?Node
            {
                if ($node instanceof Node\Expr\ArrayDimFetch && $node->dim !== null) {
                    $node->dim = new Node\Expr\FuncCall(new Node\Name\FullyQualified('emptyContextArrayKey'), [new Node\Arg($node->dim)]);
                }

                return null;
            }
        }))->traverse($nodes);
        $path = $root.'/'.basename($source);
        Filesystem::write($path, $printer->prettyPrintFile($nodes));
        require $path;
    }
    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, $message];

        return true;
    });
    try {
        $nodes = $parser->parse('<?php function globalReceiver($value) { return $value->run(); } $arrow = fn ($value) => $value->run(); $closure = function ($value) { return $value->run(); };');
        (new NodeTraverser(new ReceiverHints([$nodes])))->traverse($nodes);
        // A visitor can also receive a call directly, without a containing statement.
        $call = new Node\Expr\FuncCall(new Node\Name('unknownContextFunction'));
        (new NodeTraverser(new ReceiverHints([])))->traverse([$call]);

        if (BuildContext::mode() !== null) {
            throw new RuntimeException('An idle build context must have no mode.');
        }
        $modes = BuildContext::run(static fn () => [BuildContext::mode(), BuildContext::run(BuildContext::mode(...), 'profile'), BuildContext::mode()]);
        if ($modes !== ['compile', 'profile', 'compile'] || BuildContext::mode() !== null) {
            throw new RuntimeException('Nested build modes did not restore the empty context.');
        }
        try {
            BuildContext::run(static fn () => throw new LogicException('fixture'));
        } catch (LogicException $error) {
            if ($error->getMessage() !== 'fixture') {
                throw $error;
            }
        }
        if (BuildContext::mode() !== null || $warnings !== []) {
            throw new RuntimeException('Empty context recovery emitted diagnostics or retained a mode.');
        }
    } finally {
        restore_error_handler();
    }
    echo "PASS: global/root receiver analysis and nested/failed build contexts avoid null array keys.\n";
} finally {
    Filesystem::remove($root);
}
