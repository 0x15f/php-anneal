<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Metadata;
use Elide\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;
use ReflectionMethod;

/** Specialize installed field loops while retaining native frames, source modes and value helpers. */
final class NativeSerializerRecipe
{
    public const RESOLVER = 'Spatie\\LaravelData\\Resolvers\\TransformedDataResolver';

    public static function make(array $fields, string $key): array
    {
        $all = self::method('Illuminate\\Support\\Collection', 'all')['node'];
        $iterator = self::method('Illuminate\\Support\\Collection', 'getIterator')['node'];
        $items = static fn ($node): bool => $node instanceof Node\Expr\PropertyFetch
            && $node->var instanceof Node\Expr\Variable && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier && $node->name->toString() === 'items';
        if (count($all->stmts) !== 1 || ! $all->stmts[0] instanceof Node\Stmt\Return_ || ! $items($all->stmts[0]->expr)
            || count($iterator->stmts) !== 1 || ! $iterator->stmts[0] instanceof Node\Stmt\Return_
            || ! $iterator->stmts[0]->expr instanceof Node\Expr\New_ || ! $iterator->stmts[0]->expr->class instanceof Node\Name
            || $iterator->stmts[0]->expr->class->toString() !== 'ArrayIterator' || ! CallSyntax::ordinary($iterator->stmts[0]->expr)
            || count($iterator->stmts[0]->expr->args) !== 1
            || ! $items($iterator->stmts[0]->expr->args[0]->value)) {
            throw new LogicException('Collection iteration requires stock direct-items accessors.');
        }
        $root = self::method('Spatie\\LaravelData\\Data', 'transform');
        $execute = self::method(self::RESOLVER, 'execute');
        $fieldPlan = self::method(self::RESOLVER, 'transform');
        if (count($root['node']->params) !== 1 || count($execute['node']->params) !== 2 || count($fieldPlan['node']->params) !== 3
            || ! $fieldPlan['node']->params[2]->type instanceof Node\Name
            || $fieldPlan['node']->params[2]->type->toString() !== 'Spatie\\LaravelData\\Support\\DataClass') {
            throw new LogicException('Installed serializer parameter layout is unsupported.');
        }
        $finder = new NodeFinder;
        $variables = [];
        foreach ($finder->findInstanceOf([$root['node'], $execute['node'], $fieldPlan['node']], Node\Expr\Variable::class) as $variable) {
            $variables[$variable->name] = true;
        }
        $fresh = static function (string $name) use (&$variables): string {
            while (isset($variables[$name])) {
                $name .= '_';
            }
            $variables[$name] = true;

            return $name;
        };
        $snapshot = $fresh('__elide_properties');
        $loopFound = false;
        foreach ($fieldPlan['node']->stmts as $index => $loop) {
            if (! $loop instanceof Node\Stmt\Foreach_) {
                continue;
            }
            if ($loopFound || $loop->byRef || $loop->keyVar !== null || ! $loop->valueVar instanceof Node\Expr\Variable
                || ! is_string($loop->valueVar->name) || ! $loop->expr instanceof Node\Expr\PropertyFetch
                || ! $loop->expr->var instanceof Node\Expr\Variable || $loop->expr->var->name !== $fieldPlan['node']->params[2]->var->name
                || ! $loop->expr->name instanceof Node\Identifier || $loop->expr->name->toString() !== 'properties') {
                throw new LogicException('Private serializer field iteration is unsupported.');
            }
            if ($finder->findFirst($loop->stmts, static fn (Node $node) => $node instanceof Node\Stmt\Foreach_ || $node instanceof Node\Stmt\For_
                || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_ || $node instanceof Node\Stmt\Switch_
                || $node instanceof Node\Stmt\Break_ || ($node instanceof Node\Stmt\Continue_ && $node->num !== null)) !== null) {
                throw new LogicException('Nested field-loop control retains native serialization.');
            }
            $blocks = [];
            foreach ($fields as $field) {
                $copy = (new NodeTraverser(new CloningVisitor, new class extends NodeVisitorAbstract
                {
                    public function leaveNode(Node $node): ?Node
                    {
                        return $node instanceof Node\Stmt\Continue_ ? new Node\Stmt\Break_ : null;
                    }
                }))->traverse($loop->stmts);
                $blocks[] = new Node\Stmt\Expression(new Node\Expr\Assign($loop->valueVar,
                    new Node\Expr\ArrayDimFetch(new Node\Expr\Variable($snapshot), new Node\Scalar\String_($field))));
                $statements = [];
                foreach ($copy as $statement) {
                    if (! $statement instanceof Node\Stmt) {
                        throw new LogicException('Field body contains a non-statement.');
                    }
                    $statements[] = $statement;
                }
                $blocks[] = new Node\Stmt\Do_(new Node\Expr\ConstFetch(new Node\Name('false')), $statements);
            }
            $proof = new Node\Expr\AssignOp\Coalesce(
                new Node\Expr\StaticPropertyFetch(new Node\Name\FullyQualified('Elide\\Generated\\SerializerPlans'), 'shapes'),
                new Node\Expr\StaticCall(new Node\Name\FullyQualified('Elide\\Runtime\\SerializerFields'), 'accepts', [
                    new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified('Elide\\Generated\\SerializerPlans'), 'SHAPES'))]),
            );
            $capture = new Node\Expr\StaticCall(new Node\Name\FullyQualified('Elide\\Runtime\\SerializerFields'), 'capture', [
                new Node\Arg($loop->expr->var),
                new Node\Arg(new Node\Expr\Array_(array_map(static fn (string $field) => new Node\ArrayItem(new Node\Scalar\String_($field)), $fields))),
            ]);
            $check = new Node\Expr\Assign(new Node\Expr\Variable($snapshot),
                new Node\Expr\Ternary($proof, $capture, new Node\Expr\ConstFetch(new Node\Name('null'))));
            $choice = new Node\Stmt\If_(new Node\Expr\BinaryOp\NotIdentical($check, new Node\Expr\ConstFetch(new Node\Name('null'))),
                ['stmts' => $blocks, 'else' => new Node\Stmt\Else_([$loop])]);
            // Release the iterator snapshot before field-frame locals and execute's append/wrap callbacks.
            $fieldPlan['node']->stmts[$index] = new Node\Stmt\TryCatch([$choice], [],
                new Node\Stmt\Finally_([new Node\Stmt\Unset_([new Node\Expr\Variable($snapshot)])]));
            $loopFound = true;
        }
        if (! $loopFound) {
            throw new LogicException('Private serializer field loop was not found.');
        }
        $calls = $finder->find($execute['node']->stmts, static fn (Node $node) => $node instanceof Node\Expr\MethodCall
            && $node->var instanceof Node\Expr\Variable && $node->var->name === 'this' && $node->name instanceof Node\Identifier && $node->name->toString() === 'transform');
        if (count($calls) !== 1 || ! $calls[0] instanceof Node\Expr\MethodCall || ! CallSyntax::ordinary($calls[0])) {
            throw new LogicException('Native execute field call is unsupported.');
        }
        $target = $calls[0];
        (new NodeTraverser(new class($target, $key) extends NodeVisitorAbstract
        {
            public function __construct(private readonly Node $target, private readonly string $key) {}

            public function leaveNode(Node $node): ?Node
            {
                return $node === $this->target && $node instanceof Node\Expr\MethodCall
                    ? new Node\Expr\FuncCall(new Node\Expr\StaticCall(new Node\Name\FullyQualified('Closure'), 'bind', [
                        new Node\Arg(new Node\Expr\StaticPropertyFetch(new Node\Name\FullyQualified('Elide\\Generated\\SerializerPlans'), 'fields_'.$this->key)),
                        new Node\Arg(new Node\Expr\Variable('this')), new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified(NativeSerializerRecipe::RESOLVER), 'class'))]), $node->args) : null;
            }
        }))->traverse([$execute['node']]);
        $returns = $finder->find($root['node']->stmts, static fn (Node $node) => $node instanceof Node\Stmt\Return_
            && $node->expr instanceof Node\Expr\MethodCall && $node->expr->name instanceof Node\Identifier && $node->expr->name->toString() === 'execute');
        if (count($returns) !== 1 || ! $returns[0] instanceof Node\Stmt\Return_ || ! $returns[0]->expr instanceof Node\Expr\MethodCall
            || ! CallSyntax::ordinary($returns[0]->expr)) {
            throw new LogicException('Native transform resolver call is unsupported.');
        }
        $call = $returns[0]->expr;
        $returns[0]->expr = new Node\Expr\Ternary(new Node\Expr\BinaryOp\BooleanAnd(
            new Node\Expr\BinaryOp\Identical(new Node\Expr\ClassConstFetch($call->var, 'class'), new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified(self::RESOLVER), 'class')),
            GuardedCall::definition(self::RESOLVER, 'Elide\\Generated\\SerializerPlans', 'DEFINITION')),
            new Node\Expr\FuncCall(new Node\Expr\StaticCall(new Node\Name\FullyQualified('Closure'), 'bind', [
                new Node\Arg(new Node\Expr\StaticPropertyFetch(new Node\Name\FullyQualified('Elide\\Generated\\SerializerPlans'), 'execute_'.$key)),
                new Node\Arg($call->var), new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified(self::RESOLVER), 'class'))]), $call->args), $call);

        return ['root' => $root, 'execute' => $execute, 'fields' => $fieldPlan];
    }

    private static function method(string $class, string $name): array
    {
        $method = new ReflectionMethod($class, $name);
        $file = $method->getFileName();
        if ($file === false || ! is_file($file) || $method->isStatic() || $method->returnsReference() || $method->isGenerator() || $method->isFinal() || $method->getAttributes() !== []) {
            throw new LogicException('Installed serializer method requires native execution.');
        }
        $finder = new NodeFinder;
        $source = Syntax::file($file);
        $node = $finder->findFirst($source, static fn (Node $node) => $node instanceof Node\Stmt\ClassMethod
            && $node->name->toString() === $name && $node->getStartLine() === $method->getStartLine() && $node->getEndLine() === $method->getEndLine());
        $namespace = $finder->findFirst($source, static fn (Node $node) => $node instanceof Node\Stmt\Namespace_
            && $node->getStartLine() <= $method->getStartLine() && $node->getEndLine() >= $method->getEndLine());
        if (! $node instanceof Node\Stmt\ClassMethod || $node->stmts === null || ! $namespace instanceof Node\Stmt\Namespace_ || $namespace->name === null) {
            throw new LogicException('Installed serializer method source is unsupported.');
        }
        foreach ($node->params as $parameter) {
            if (! $parameter->var instanceof Node\Expr\Variable || ! is_string($parameter->var->name) || $parameter->byRef || $parameter->variadic || $parameter->attrGroups !== []) {
                throw new LogicException('Serializer parameter policy requires native execution.');
            }
        }
        if ($finder->findFirst([...$node->stmts, ...$node->params, ...($node->returnType === null ? [] : [$node->returnType])], static fn (Node $node) => $node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike
            || $node instanceof Node\Stmt\Static_ || $node instanceof Node\Stmt\Global_ || $node instanceof Node\Scalar\MagicConst
            || $node instanceof Node\Expr\Include_ || $node instanceof Node\Expr\Eval_ || $node instanceof Node\Expr\Yield_ || $node instanceof Node\Expr\YieldFrom
            || ($node instanceof Node\Expr\Variable && ! is_string($node->name))
            || ($node instanceof Node\Expr\FuncCall && (! $node->name instanceof Node\Name || in_array(strtolower($node->name->getLast()),
                ['get_defined_vars', 'extract', 'compact', 'func_get_args', 'func_get_arg', 'func_num_args', 'debug_backtrace', 'get_called_class'], true)))
            || ($node instanceof Node\Name && $node->isSpecialClassName())) !== null) {
            throw new LogicException('Serializer lexical/local state requires native execution.');
        }
        Metadata::useClass(new ReflectionClass($class));

        return ['node' => (new NodeTraverser(new CloningVisitor))->traverse([$node])[0], 'namespace' => $namespace->name->toString(), 'strict' => Syntax::strictTypes($file)];
    }
}
