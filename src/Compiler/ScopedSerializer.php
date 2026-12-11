<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Definition;
use Anneal\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Own a public SDK declaration so specialized private methods run in its native scope. */
final class ScopedSerializer
{
    public static function generate(array $plans, string $root): array
    {
        if ($plans === []) {
            return ['files' => [], 'map' => []];
        }
        ksort($plans);
        $reflection = new ReflectionClass(NativeSerializerRecipe::RESOLVER);
        $file = $reflection->getFileName();
        $nodes = (new NodeTraverser(new CloningVisitor))->traverse(Syntax::file($file));
        $namespace = null;
        foreach ($nodes as $node) {
            if ($node instanceof Node\Stmt\Namespace_ && $namespace === null) {
                $namespace = $node;
            } elseif ($node instanceof Node\Stmt\Declare_) {
                if ($node->stmts !== null || count($node->declares) !== 1 || $node->declares[0]->key->toString() !== 'strict_types'
                    || ! $node->declares[0]->value instanceof Node\Scalar\Int_ || ! in_array($node->declares[0]->value->value, [0, 1], true)) {
                    throw new LogicException('Scoped serializer requires a stock strict-types declaration.');
                }
            } else {
                throw new LogicException('Scoped serializer requires one pure namespace declaration.');
            }
        }
        if ($namespace === null) {
            throw new LogicException('Scoped serializer namespace is missing.');
        }
        $target = null;
        foreach ($namespace->stmts as $node) {
            if ($node instanceof Node\Stmt\Class_ && $target === null && isset($node->namespacedName)
                && $node->namespacedName->toString() === NativeSerializerRecipe::RESOLVER) {
                $target = $node;
            } elseif (! $node instanceof Node\Stmt\Use_ && ! $node instanceof Node\Stmt\GroupUse) {
                throw new LogicException('Scoped serializer requires a pure single-class SDK file.');
            }
        }
        if ($target === null || $target->extends !== null || $target->implements !== []) {
            throw new LogicException('Scoped serializer requires a parentless SDK class without interfaces.');
        }
        foreach ($reflection->getMethods() as $method) {
            if (str_starts_with(strtolower($method->getName()), '__anneal_')) {
                throw new LogicException('Scoped serializer method prefix conflicts with installed SDK.');
            }
        }
        $traits = [];
        foreach ($target->stmts as $statement) {
            if ($statement instanceof Node\Stmt\TraitUse) {
                foreach ($statement->traits as $trait) {
                    $traits[] = $trait->toString();
                }
            }
        }
        $execute = $target->getMethod('execute');
        if ($execute === null) {
            throw new LogicException('Scoped serializer execute method is missing.');
        }
        $calls = 0;
        $visitor = new class($plans, $calls) extends NodeVisitorAbstract
        {
            public function __construct(private array $plans, private int &$calls) {}

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable
                    || $node->var->name !== 'this' || ! $node->name instanceof Node\Identifier || $node->name->toString() !== 'transform') {
                    return null;
                }
                $this->calls++;
                $arms = [];
                foreach ($this->plans as $key => $recipe) {
                    $arms[] = new Node\MatchArm([new Node\Scalar\String_($recipe['class'])],
                        new Node\Expr\MethodCall(new Node\Expr\Variable('this'), '__anneal_fields_'.$key, $node->args));
                }
                $arms[] = new Node\MatchArm(null, $node);

                return new Node\Expr\Ternary(new Node\Expr\BinaryOp\Identical(
                    new Node\Expr\ClassConstFetch(new Node\Expr\Variable('this'), 'class'),
                    new Node\Scalar\String_(NativeSerializerRecipe::RESOLVER)),
                    new Node\Expr\Match_(new Node\Expr\ClassConstFetch($node->args[0]->value, 'class'), $arms), $node);
            }
        };
        $statements = (new NodeTraverser($visitor))->traverse($execute->stmts ?? []);
        $execute->stmts = [];
        foreach ($statements as $statement) {
            if (! $statement instanceof Node\Stmt) {
                throw new LogicException('Scoped execute contains a non-statement.');
            }
            $execute->stmts[] = $statement;
        }
        if ($calls !== 1) {
            throw new LogicException('Scoped serializer requires one native private transform call.');
        }
        array_unshift($execute->stmts, new Node\Stmt\Expression(new Node\Expr\StaticCall(new Node\Name\FullyQualified('Anneal\\Runtime\\SerializerFields'), 'assertHelpers')));
        foreach ($plans as $key => $recipe) {
            $method = clone $recipe['fields']['node'];
            $method->name = new Node\Identifier('__anneal_fields_'.$key);
            $target->stmts[] = $method;
        }
        // Preserve public SDK source constants before introducing owned-file machinery.
        $nodes = (new NodeTraverser(new class($file) extends NodeVisitorAbstract
        {
            public function __construct(private string $file) {}

            public function leaveNode(Node $node): ?Node
            {
                return match (true) {
                    $node instanceof Node\Scalar\MagicConst\File => new Node\Scalar\String_($this->file),
                    $node instanceof Node\Scalar\MagicConst\Dir => new Node\Scalar\String_(dirname($this->file)),
                    $node instanceof Node\Scalar\MagicConst\Line => new Node\Scalar\Int_($node->getStartLine()),
                    default => null,
                };
            }
        }))->traverse($nodes);
        $original = str_starts_with($file, $root.'/') ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file];
        $expected = Definition::of($reflection, $root);
        $guard = GeneratedSyntax::method('public function guard() { if (\\Anneal\\Runtime\\FrameworkOverlay::prepare('.var_export(NativeSerializerRecipe::RESOLVER, true).', '.var_export($original, true).', '.var_export($traits, true).', '.var_export($expected, true).')) {} }')->stmts[0];
        if (! $guard instanceof Node\Stmt\If_) {
            throw new LogicException('Scoped serializer guard is invalid.');
        }
        foreach ($namespace->stmts as $index => $statement) {
            if ($statement === $target) {
                $guard->stmts = [$target];
                $namespace->stmts[$index] = $guard;
            }
        }
        $shapes = [];
        foreach (['Illuminate\\Support\\Collection', 'Spatie\\LaravelData\\Support\\DataClass', 'Spatie\\LaravelData\\Support\\DataProperty'] as $class) {
            $shapes[$class] = Definition::of(new ReflectionClass($class), $root);
        }
        $path = 'framework/TransformedDataResolver.php';

        return ['files' => [$path => (new Standard)->prettyPrintFile($nodes)."\n",
            'SerializerPlans.php' => "<?php\nnamespace Anneal\\Generated;\nfinal class SerializerPlans { public const SHAPES = ".var_export($shapes, true)."; }\n"],
            'map' => [NativeSerializerRecipe::RESOLVER => ['file' => $path, 'original' => $original]]];
    }
}
