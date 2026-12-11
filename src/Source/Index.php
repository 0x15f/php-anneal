<?php

declare(strict_types=1);

namespace Anneal\Source;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final class Index
{
    public array $nodes = [];

    public array $classes = [];

    public array $symbols = [];

    public array $conditional = [];

    public function __construct(public readonly array $files)
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        foreach ($files as $path => $source) {
            $traverser = new NodeTraverser(new NameResolver(null, ['preserveOriginalNames' => true]));
            $nodes = $traverser->traverse($parser->parse($source) ?? []);
            $this->nodes[$path] = $nodes;
            $stable = array_map(static fn ($node) => spl_object_id($node), StableClass::declarations($nodes));
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\Class_::class) as $class) {
                if (isset($class->namespacedName)) {
                    $this->classes[$class->namespacedName->toString()] = ['file' => $path, 'line' => $class->getStartLine()];
                }
            }
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassLike::class) as $class) {
                if (isset($class->namespacedName)) {
                    $this->symbols[$class->namespacedName->toString()] = ['file' => $path, 'line' => $class->getStartLine()];
                    if (! in_array(spl_object_id($class), $stable, true)) {
                        $this->conditional[] = ['symbol' => $class->namespacedName->toString(), 'file' => $path, 'line' => $class->getStartLine()];
                    }
                }
            }
        }
        ksort($this->classes);
    }
}
