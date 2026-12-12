<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;

/** Own a public SDK declaration so specialized private methods run in its native scope. */
final class ScopedSerializer
{
    public static function generate(array $plans, string $root, bool $stockHelpers = false): array
    {
        if ($plans === []) {
            return ['files' => [], 'map' => []];
        }
        ksort($plans);
        $framework = new FrameworkClass(NativeSerializerRecipe::RESOLVER, $root, 'framework/TransformedDataResolver.php', $stockHelpers);
        $target = $framework->declaration;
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
                if (! CallSyntax::ordinary($node) || ! isset($node->args[0])) {
                    throw new LogicException('Scoped serializer requires an ordinary field transform call.');
                }
                $this->calls++;
                $arms = [];
                foreach ($this->plans as $key => $recipe) {
                    $arms[] = new Node\MatchArm([new Node\Scalar\String_($recipe['class'])],
                        new Node\Expr\MethodCall(new Node\Expr\Variable('this'), '__elide_fields_'.$key, $node->args));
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
        if (! $stockHelpers) {
            array_unshift($execute->stmts, new Node\Stmt\Expression(new Node\Expr\StaticCall(new Node\Name\FullyQualified('Elide\\Runtime\\SerializerFields'), 'assertHelpers')));
        }
        foreach ($plans as $key => $recipe) {
            $method = clone $recipe['fields']['node'];
            $method->name = new Node\Identifier('__elide_fields_'.$key);
            $target->stmts[] = $method;
        }
        $result = $framework->generate();
        $shapes = [];
        foreach (['Illuminate\\Support\\Collection', 'Spatie\\LaravelData\\Support\\DataClass'] as $class) {
            $shapes[$class] = Definition::of(new ReflectionClass($class), $root);
        }
        $result['files']['SerializerPlans.php'] = "<?php\nnamespace Elide\\Generated;\nfinal class SerializerPlans { public static ?bool \$shapes = null; public const SHAPES = ".var_export($shapes, true)."; }\n";

        return $result;
    }
}
