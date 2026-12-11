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
        $functions = (new NodeFinder)->find(Syntax::file($file), static fn (Node $node) => $node instanceof Node\Stmt\Function_
            && isset($node->namespacedName) && $node->namespacedName->toString() === $name
            && $node->getStartLine() === $reflection->getStartLine() && $node->getEndLine() === $reflection->getEndLine());
        if (count($functions) !== 1 || ! $functions[0] instanceof Node\Stmt\Function_) {
            throw new \LogicException('Helper declaration identity is ambiguous.');
        }
        $function = clone $functions[0];
        $source = match ($name) {
            'app' => 'function app($abstract = null, array $parameters = []) { if (is_null($abstract)) { return \Illuminate\Container\Container::getInstance(); } return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters); }',
            'resolve' => 'function resolve($name, array $parameters = []) { return app($name, $parameters); }',
            'class_uses_recursive' => 'function class_uses_recursive($class) { if (is_object($class)) { $class = $class::class; } $results = []; foreach (array_reverse(class_parents($class) ?: []) + [$class => $class] as $class) { $results += trait_uses_recursive($class); } return array_unique($results); }',
            'trait_uses_recursive' => 'function trait_uses_recursive($trait) { $traits = class_uses($trait) ?: []; foreach ($traits as $trait) { $traits += trait_uses_recursive($trait); } return $traits; }',
            default => throw new \LogicException('Unsupported helper policy.'),
        };
        $sources = [$source];
        if (in_array($name, ['class_uses_recursive', 'trait_uses_recursive'], true)) {
            if ($function->returnType !== null && (! $function->returnType instanceof Node\Identifier || $function->returnType->toLowerString() !== 'array')) {
                throw new \LogicException('Custom trait helper return policy retains native lookup.');
            }
            $function->returnType = null;
            if ($name === 'class_uses_recursive') {
                $sources[] = str_replace('$class::class', 'get_class($class)', $source);
                foreach ($sources as $variant) {
                    $sources[] = str_replace('class_parents($class) ?: []', 'class_parents($class)', $variant);
                }
            }
        }
        $matches = false;
        foreach ($sources as $source) {
            $expected = (new NodeTraverser(new NameResolver))->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse('<?php '.$source))[0];
            $matches = $matches || self::canonical($function) === self::canonical($expected);
        }
        if (! $matches) {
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
