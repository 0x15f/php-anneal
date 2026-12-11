<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Metadata;
use Anneal\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;
use ReflectionMethod;

/** Specialize the installed dispatch body while retaining its lexical helper namespace and class scope. */
final class EloquentRecipe
{
    public static function make(string $target): array
    {
        $class = 'Illuminate\Database\Eloquent\Builder';
        $method = new ReflectionMethod($class, '__call');
        if ($method->getDeclaringClass()->getName() !== $class || $method->returnsReference() || $method->isGenerator() || $method->getAttributes() !== []) {
            throw new LogicException('Custom or reference/generator Eloquent dispatch retains its original implementation.');
        }
        $finder = new NodeFinder;
        $file = $method->getFileName();
        if ($file === false || ! is_file($file)) {
            throw new LogicException('Dispatch source is not a stable file.');
        }
        $source = Syntax::file($file);
        $strict = false;
        foreach ($source as $statement) {
            if ($statement instanceof Node\Stmt\Declare_) {
                foreach ($statement->declares as $declaration) {
                    if ($declaration->key->toString() === 'strict_types' && $declaration->value instanceof Node\Scalar\Int_) {
                        $strict = $declaration->value->value === 1;
                    }
                }
            }
        }
        $namespaces = $finder->find($source, static fn ($node) => $node instanceof Node\Stmt\Namespace_
            && $node->getStartLine() <= $method->getStartLine() && $node->getEndLine() >= $method->getEndLine());
        if (count($namespaces) !== 1 || ! $namespaces[0] instanceof Node\Stmt\Namespace_ || $namespaces[0]->name === null) {
            throw new LogicException('Dispatch helper namespace could not be proven.');
        }
        $matches = $finder->find($source, static fn ($node) => $node instanceof Node\Stmt\ClassMethod
            && $node->name->toLowerString() === '__call' && $node->getStartLine() === $method->getStartLine());
        if (count($matches) !== 1 || ! $matches[0] instanceof Node\Stmt\ClassMethod || count($matches[0]->params) !== 2 || $matches[0]->stmts === null) {
            throw new LogicException('Eloquent dispatch source could not be proven.');
        }
        $copy = (new NodeTraverser(new CloningVisitor))->traverse([$matches[0]])[0];
        if (! $copy instanceof Node\Stmt\ClassMethod || $copy->stmts === null || ! $copy->params[0]->var instanceof Node\Expr\Variable
            || ! is_string($copy->params[0]->var->name)) {
            throw new LogicException('Eloquent dispatch parameter shape is unsupported.');
        }
        foreach ($copy->params as $parameter) {
            if (! $parameter->var instanceof Node\Expr\Variable || ! is_string($parameter->var->name) || $parameter->byRef || $parameter->variadic
                || $parameter->default !== null || $parameter->attrGroups !== []) {
                throw new LogicException('Dispatch parameter policies retain their original implementation.');
            }
        }
        $unsupported = $finder->findFirst($copy->stmts, static fn ($node) => $node instanceof Node\FunctionLike
            || $node instanceof Node\Stmt\Static_ || $node instanceof Node\Scalar\MagicConst
            || $node instanceof Node\Expr\Include_ || $node instanceof Node\Expr\Eval_
            || ($node instanceof Node\Expr\Variable && ! is_string($node->name))
            || ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name
                && in_array(strtolower($node->name->getLast()), ['get_defined_vars', 'extract', 'compact', 'func_get_args', 'func_get_arg', 'func_num_args', 'debug_backtrace'], true)));
        if ($unsupported !== null) {
            throw new LogicException('Dispatch-local reflection, static state or nested execution retains original dispatch.');
        }
        if ($copy->returnType !== null && $finder->findFirst([$copy->returnType], static fn ($node) => $node instanceof Node\Name && $node->isSpecialClassName()) !== null) {
            throw new LogicException('Scope-relative dispatch return types retain original dispatch.');
        }
        $variables = [];
        foreach ($finder->findInstanceOf([$copy], Node\Expr\Variable::class) as $variable) {
            $variables[$variable->name] = true;
        }
        $receiver = '__anneal_receiver';
        while (isset($variables[$receiver])) {
            $receiver .= '_';
        }
        $body = (new NodeTraverser(new class($receiver) extends NodeVisitorAbstract
        {
            public function __construct(private readonly string $receiver) {}

            public function leaveNode(Node $node): ?Node
            {
                return $node instanceof Node\Expr\Variable && $node->name === 'this'
                    ? new Node\Expr\Variable($this->receiver, $node->getAttributes()) : null;
            }
        }))->traverse($copy->stmts);
        $statements = [];
        foreach ($body as $statement) {
            if (! $statement instanceof Node\Stmt) {
                throw new LogicException('Dispatch specialization produced a non-statement.');
            }
            $statements[] = $statement;
        }
        array_unshift($statements, new Node\Stmt\Expression(new Node\Expr\Assign(
            new Node\Expr\Variable($copy->params[0]->var->name), new Node\Scalar\String_($target),
        )));
        Metadata::useClass(new ReflectionClass($class));

        return ['namespace' => $namespaces[0]->name->toString(), 'strict' => $strict, 'closure' => new Node\Expr\Closure([
            'static' => true, 'params' => [new Node\Param(new Node\Expr\Variable($receiver)), $copy->params[1]],
            'returnType' => $copy->returnType, 'stmts' => $statements,
        ])];
    }
}
