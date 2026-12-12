<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\CallSyntax;
use Elide\Compiler\Compiler;
use Elide\Compiler\EloquentPass;
use Elide\Compiler\FacadePass;
use Elide\Compiler\HelperPass;
use Elide\Compiler\LiteralMethodCalls;
use Elide\Compiler\MacroCompiler;
use Elide\Compiler\MacroPass;
use Elide\Compiler\RawExpressionPass;
use Elide\Configuration;
use Elide\Support\Filesystem;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

$parser = (new ParserFactory)->createForNewestSupportedVersion();
$printer = new Standard;
$warnings = [];
set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
    $warnings[] = [$severity, $message];

    return true;
});
$root = sys_get_temp_dir().'/elide-partial-applications-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    // These node types exist even in the oldest allowed parser release.
    $normal = new Node\Expr\FuncCall(new Node\Name('app'), [new Node\Arg(new Node\Scalar\String_('service'))]);
    $firstClass = new Node\Expr\FuncCall(new Node\Name('app'), [new Node\VariadicPlaceholder]);
    $trailing = new Node\Expr\FuncCall(new Node\Name('app'), [new Node\Arg(new Node\Scalar\String_('service')), new Node\VariadicPlaceholder]);
    if (! CallSyntax::ordinary($normal) || CallSyntax::ordinary($firstClass) || CallSyntax::ordinary($trailing)) {
        throw new RuntimeException('Call syntax must distinguish invocations from callable construction.');
    }
    $ordinary = $parser->parse('<?php \\Illuminate\\Support\\Facades\\DB::raw("value");');
    $ordinary = (new NodeTraverser(new RawExpressionPass('ordinary.php', true)))->traverse($ordinary);
    if (! $ordinary[0]->expr instanceof Node\Expr\New_) {
        throw new RuntimeException('Ordinary raw-expression invocation must remain eligible.');
    }
    if (class_exists(Node\ArgPlaceholder::class)) {
        $cases = [
            [new RawExpressionPass('partial.php', true), '<?php \\Illuminate\\Support\\Facades\\DB::raw(?);'],
            [new RawExpressionPass('partial.php', true), '<?php \\Illuminate\\Support\\Facades\\DB::raw(value: ?);'],
            [new RawExpressionPass('partial.php', true), '<?php \\Illuminate\\Support\\Facades\\DB::raw("value", ...);'],
            [new HelperPass('partial.php', $root), '<?php \\app(?); \\resolve(parameters: [], name: ?); \\app("service", ...);'],
            [new FacadePass('partial.php'), '<?php \\Illuminate\\Support\\Facades\\Cache::get(?, "default");'],
            [new EloquentPass('partial.php'), '<?php $builder->selectRaw(?, []);'],
            [new MacroPass([], 'partial.php'), '<?php $macro->run(?);'],
        ];
        foreach ($cases as [$visitor, $source]) {
            $nodes = $parser->parse($source);
            $nodes = (new NodeTraverser(new class extends NodeVisitorAbstract
            {
                public function enterNode(Node $node): ?Node
                {
                    if ($node instanceof Node\Expr\Variable && $node->name === 'builder') {
                        $node->setAttribute('elideReceivers', ['Illuminate\\Database\\Eloquent\\Builder']);
                    }

                    return null;
                }
            }))->traverse($nodes);
            $before = $printer->prettyPrintFile($nodes);
            $nodes = (new NodeTraverser($visitor))->traverse($nodes);
            if ($printer->prettyPrintFile($nodes) !== $before) {
                throw new RuntimeException('Callable construction changed in '.$visitor::class);
            }
        }
        $method = $parser->parse('<?php class Dispatch { public function invoke($receiver, $method) { return $receiver->$method(?, ...); } }')[0]->getMethod('invoke');
        $before = $printer->prettyPrint([$method]);
        if (LiteralMethodCalls::specialize($method, 'receiver', ['run']) !== 0 || $printer->prettyPrint([$method]) !== $before) {
            throw new RuntimeException('Literal dispatch must not eagerly dispatch a partial application.');
        }
        $discovery = new MacroCompiler;
        $discovery->discover(['partial.php' => $parser->parse('<?php Probe::macro("run", ?); Probe::macro(?, function () {});')], [], true);
        if ($discovery->recipes !== [] || $discovery->diagnostics !== []) {
            throw new RuntimeException('Partial macro registration must not be discovered as an invocation.');
        }
        // Parsing and compiling do not require executing PHP 8.6 source on an older host.
        $source = <<<'PHP'
<?php
function partialFixture($builder, $macro) {
    return [
        \Illuminate\Support\Facades\DB::raw(?),
        \Illuminate\Support\Facades\Cache::get(?, 'default'),
        \app(?),
        \resolve(parameters: [], name: ?),
        $builder->selectRaw(?),
        $macro->run(?, ...),
    ];
}
PHP;
        Filesystem::write($root.'/app/partials.php', $source);
        (new Compiler)->run(new Configuration($root, passes: ['raw', 'facades', 'helpers', 'eloquent', 'macros'], intrinsics: ['db.raw', 'macros.static']));
        $generated = file_get_contents($root.'/.elide/source/app/partials.php');
        if ($printer->prettyPrintFile($parser->parse($generated)) !== $printer->prettyPrintFile($parser->parse($source))) {
            throw new RuntimeException('Compilation changed callable syntax under opted-in transformations.');
        }
    }
    if ($warnings !== []) {
        throw new RuntimeException('Partial applications emitted diagnostics: '.json_encode($warnings, JSON_THROW_ON_ERROR));
    }
    echo "PASS: ordinary invocations stay eligible; partial/first-class callable syntax remains native without argument warnings across source passes and compilation.\n";
} finally {
    restore_error_handler();
    Filesystem::remove($root);
}
