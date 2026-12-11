<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use ReflectionMethod;

/** A live bound() override is safe when the installed protocol calls it only for defaults. */
final class ClassResolutionPolicy
{
    public static function boundOnlyForDefaults(): bool
    {
        $reflection = new ReflectionMethod('Illuminate\\Container\\Container', 'resolveClass');
        $file = $reflection->getFileName();
        if ($file === false) {
            return false;
        }
        $matches = (new NodeFinder)->find(Syntax::file($file), static fn (Node $node) => $node instanceof Node\Stmt\ClassMethod
            && $node->name->toString() === 'resolveClass' && $node->getStartLine() === $reflection->getStartLine() && $node->getEndLine() === $reflection->getEndLine());
        if (count($matches) !== 1 || ! $matches[0] instanceof Node\Stmt\ClassMethod || $matches[0]->stmts === null) {
            return false;
        }
        $method = $matches[0];
        if (! $method->isProtected() || $method->isStatic() || $method->byRef || $method->attrGroups !== [] || $method->returnType !== null || ! in_array(count($method->params), [1, 2], true)) {
            return false;
        }
        foreach ($method->params as $position => $parameter) {
            if ($parameter->byRef || $parameter->variadic || $parameter->attrGroups !== [] || ! $parameter->var instanceof Node\Expr\Variable || $parameter->var->name !== ($position === 0 ? 'parameter' : 'className')) {
                return false;
            }
            if ($position === 0 && (! $parameter->type instanceof Node\Name\FullyQualified || $parameter->type->toString() !== 'ReflectionParameter' || $parameter->default !== null)) {
                return false;
            }
            if ($position === 1 && (! $parameter->type instanceof Node\NullableType || ! $parameter->type->type instanceof Node\Identifier || $parameter->type->type->toLowerString() !== 'string' || ! $parameter->default instanceof Node\Expr\ConstFetch || strtolower($parameter->default->name->toString()) !== 'null')) {
                return false;
            }
        }
        $template = <<<'SOURCE'
protected function resolveClass() {
    $className ??= \Illuminate\Container\Util::getParameterClassName($parameter);
    if ($parameter->isDefaultValueAvailable() && ! $this->bound($className) && $this->findInContextualBindings($className) === null) {
        return $parameter->getDefaultValue();
    }
    try { return $parameter->isVariadic() ? $this->resolveVariadicClass($parameter) : $this->make($className); }
    catch (\Illuminate\Contracts\Container\BindingResolutionException $e) {
        if ($parameter->isVariadic()) { array_pop($this->with); return []; }
        throw $e;
    }
}
SOURCE;
        $actual = self::canonical($matches[0]->stmts);
        foreach ([$template, str_replace('$className ??=', '$className =', $template)] as $source) {
            foreach ([$source, str_replace(' && $this->findInContextualBindings($className) === null', '', $source)] as $variant) {
                if ($actual === self::canonical(GeneratedSyntax::method($variant)->stmts ?? [])) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function canonical(array $nodes): string
    {
        $copy = (new NodeTraverser(new CloningVisitor, new class extends NodeVisitorAbstract
        {
            public function enterNode(Node $node): null
            {
                $node->setAttribute('comments', []);

                return null;
            }
        }))->traverse($nodes);

        return (new Standard)->prettyPrint($copy);
    }
}
