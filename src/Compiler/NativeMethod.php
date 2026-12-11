<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use ReflectionMethod;

/** Exact installed SDK method recipes; comments and source coordinates are not protocol. */
final class NativeMethod
{
    public static function read(string $class, string $name): Node\Stmt\ClassMethod
    {
        $reflection = new ReflectionMethod($class, $name);
        $file = $reflection->getFileName();
        if ($file === false) {
            throw new LogicException('Native protocol requires source.');
        }
        $matches = (new NodeFinder)->find(Syntax::file($file), static fn (Node $node) => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === $reflection->getName() && $node->getStartLine() === $reflection->getStartLine() && $node->getEndLine() === $reflection->getEndLine());
        if (count($matches) !== 1 || ! $matches[0] instanceof Node\Stmt\ClassMethod) {
            throw new LogicException('Native method source is ambiguous.');
        }
        $node = (new NodeTraverser(new CloningVisitor))->traverse([$matches[0]])[0];
        if (! $node instanceof Node\Stmt\ClassMethod) {
            throw new LogicException('Native method source is invalid.');
        }

        return $node;
    }

    public static function matches(Node\Stmt\ClassMethod $method, string ...$templates): bool
    {
        foreach ($templates as $template) {
            if (self::canonical($method) === self::canonical(GeneratedSyntax::method($template))) {
                return true;
            }
        }

        return false;
    }

    private static function canonical(Node $node): string
    {
        $nodes = (new NodeTraverser(new CloningVisitor, new class extends NodeVisitorAbstract
        {
            public function enterNode(Node $node): null
            {
                $node->setAttribute('comments', []);

                return null;
            }
        }))->traverse([$node]);

        return (new Standard)->prettyPrint($nodes);
    }
}
