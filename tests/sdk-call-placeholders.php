<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\NativeSerializerRecipe;
use Elide\Compiler\PipelineCompiler;
use Elide\Compiler\ScopedSerializer;
use Elide\Source\Syntax;
use Elide\Support\Filesystem;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Collection;
use PhpParser\Node;
use PhpParser\NodeFinder;
use SdkPlaceholderFixture\Stage;
use Spatie\LaravelData\Data;

/** Substitute only cached SDK syntax: no PHP 8.6 execution or vendor mutation is required. */
function sdkPlaceholderSource(string $class, ?string $method = null): array
{
    (new ReflectionProperty(Syntax::class, 'files'))->setValue(null, []);

    return Syntax::file(($method === null ? new ReflectionClass($class) : new ReflectionMethod($class, $method))->getFileName());
}

function sdkPlaceholderMethod(array $nodes, string $name): Node\Stmt\ClassMethod
{
    $method = (new NodeFinder)->findFirst($nodes, static fn (Node $node) => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === $name);
    if (! $method instanceof Node\Stmt\ClassMethod) {
        throw new RuntimeException('SDK test method was not found.');
    }

    return $method;
}

function sdkPlaceholderTransform(Node\Stmt\ClassMethod $method): Node\Expr\MethodCall
{
    $call = (new NodeFinder)->findFirst($method->stmts, static fn (Node $node) => $node instanceof Node\Expr\MethodCall
        && $node->name instanceof Node\Identifier && $node->name->toString() === 'transform');
    if (! $call instanceof Node\Expr\MethodCall) {
        throw new RuntimeException('SDK test transform call was not found.');
    }

    return $call;
}

$root = sys_get_temp_dir().'/elide-sdk-call-placeholders-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
Filesystem::write($root.'/Stage.php', '<?php namespace SdkPlaceholderFixture; class Stage { public function handle($value, $next) { return $next($value); } }');
require $root.'/Stage.php';
$warnings = [];
set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
    $warnings[] = [$severity, $message];

    return true;
});
try {
    if ((new PipelineCompiler)->compile([Stage::class], $root)['files'] === []) {
        throw new RuntimeException('Ordinary middleware calls must remain eligible.');
    }
    $ordinary = NativeSerializerRecipe::make(['field'], 'ordinary');
    $ordinary['class'] = Stage::class;
    if (ScopedSerializer::generate(['ordinary' => $ordinary], $root)['files'] === []) {
        throw new RuntimeException('Ordinary serializer calls must remain eligible.');
    }
    $kinds = [Node\VariadicPlaceholder::class];
    if (class_exists(Node\ArgPlaceholder::class)) {
        $kinds[] = Node\ArgPlaceholder::class;
    }
    foreach ($kinds as $kind) {
        foreach (['pipeline-method', 'pipeline-fallback', 'iterator', 'serializer-fields', 'serializer-root', 'scoped-fields'] as $case) {
            $placeholder = new $kind;
            $operation = null;
            if (str_starts_with($case, 'pipeline-')) {
                $nodes = sdkPlaceholderSource(Pipeline::class);
                $carry = sdkPlaceholderMethod($nodes, 'carry');
                $conditional = (new NodeFinder)->findFirst($carry->stmts, static fn (Node $node) => $node instanceof Node\Expr\Ternary
                    && $node->if instanceof Node\Expr\MethodCall && $node->if->var instanceof Node\Expr\Variable && $node->if->var->name === 'pipe');
                if (! $conditional instanceof Node\Expr\Ternary) {
                    throw new RuntimeException('SDK test middleware conditional was not found.');
                }
                if ($case === 'pipeline-method') {
                    $conditional->if->args = [$placeholder];
                } else {
                    $conditional->else->args = [$placeholder];
                }
                $operation = static fn () => (new PipelineCompiler)->compile([Stage::class], $root);
            } elseif ($case === 'iterator') {
                $nodes = sdkPlaceholderSource(Collection::class);
                sdkPlaceholderMethod($nodes, 'getIterator')->stmts[0]->expr->args = [$placeholder];
                $operation = static fn () => NativeSerializerRecipe::make(['field'], 'placeholder');
            } elseif ($case === 'serializer-fields') {
                $nodes = sdkPlaceholderSource(NativeSerializerRecipe::RESOLVER);
                sdkPlaceholderTransform(sdkPlaceholderMethod($nodes, 'execute'))->args[0] = $placeholder;
                $operation = static fn () => NativeSerializerRecipe::make(['field'], 'placeholder');
            } elseif ($case === 'serializer-root') {
                $nodes = sdkPlaceholderSource(Data::class, 'transform');
                $rootCall = (new NodeFinder)->findFirst(sdkPlaceholderMethod($nodes, 'transform')->stmts, static fn (Node $node) => $node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toString() === 'execute');
                if (! $rootCall instanceof Node\Expr\MethodCall) {
                    throw new RuntimeException('SDK test root execute call was not found.');
                }
                $rootCall->args[0] = $placeholder;
                $operation = static fn () => NativeSerializerRecipe::make(['field'], 'placeholder');
            } else {
                $nodes = sdkPlaceholderSource(NativeSerializerRecipe::RESOLVER);
                sdkPlaceholderTransform(sdkPlaceholderMethod($nodes, 'execute'))->args[0] = $placeholder;
                $operation = static fn () => ScopedSerializer::generate(['ordinary' => $ordinary], $root);
            }
            $rejected = false;
            try {
                $operation();
            } catch (LogicException) {
                $rejected = true;
            }
            if (! $rejected || $warnings !== []) {
                throw new RuntimeException('SDK callable construction must decline without warnings: '.$case.' '.$kind.' '.json_encode($warnings));
            }
        }
    }
    echo "PASS: ordinary SDK calls remain eligible; partial and first-class middleware/serializer call layouts decline without warnings.\n";
} finally {
    restore_error_handler();
    (new ReflectionProperty(Syntax::class, 'files'))->setValue(null, []);
    Filesystem::remove($root);
}
