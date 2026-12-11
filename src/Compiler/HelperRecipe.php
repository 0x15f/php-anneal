<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Metadata;
use Anneal\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

final class HelperRecipe
{
    public static function make(string $name, string $root): array
    {
        if (! function_exists($name)) {
            throw new \LogicException('Helper is not defined during application boot.');
        }
        $reflection = new \ReflectionFunction($name);
        $file = $reflection->getFileName();
        if ($file === false || ! is_file($file)) {
            throw new \LogicException('Helper requires a stable source declaration.');
        }
        $function = (new NodeFinder)->findFirst(Syntax::file($file), static fn (Node $node) => $node instanceof Node\Stmt\Function_
            && isset($node->namespacedName) && $node->namespacedName->toString() === $name
            && $node->getStartLine() === $reflection->getStartLine() && $node->getEndLine() === $reflection->getEndLine());
        $source = $name === 'app'
            ? 'function app($abstract = null, array $parameters = []) { if (is_null($abstract)) { return \Illuminate\Container\Container::getInstance(); } return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters); }'
            : 'function resolve($name, array $parameters = []) { return app($name, $parameters); }';
        $expected = (new NodeTraverser(new NameResolver))->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse('<?php '.$source))[0];
        if ($function === null || self::canonical($function) !== self::canonical($expected)) {
            throw new \LogicException('Custom helper policy retains the original function call.');
        }
        Metadata::useFile($file);

        return [...(str_starts_with($file, $root.'/') ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file]),
            'start' => $reflection->getStartLine(), 'end' => $reflection->getEndLine()];
    }

    private static function canonical(Node $node): string
    {
        $copy = (new NodeTraverser(new CloningVisitor, new class extends NodeVisitorAbstract
        {
            public function enterNode(Node $node): null
            {
                $node->setAttribute('comments', []);

                return null;
            }
        }))->traverse([$node]);

        return (new Standard)->prettyPrint($copy);
    }
}
