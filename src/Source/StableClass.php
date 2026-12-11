<?php

declare(strict_types=1);

namespace Anneal\Source;

use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionClass;

final class StableClass
{
    /** A boot observation is insufficient for conditional, ambiguous or evaluated declarations. */
    public static function supports(ReflectionClass $class): bool
    {
        if ($class->isInternal()) {
            return true;
        }
        $file = $class->getFileName();
        if ($class->isAnonymous() || $file === false || ! is_file($file)) {
            return false;
        }
        $found = false;
        $nodes = Syntax::file($file);
        $name = strtolower($class->getName());
        $sites = (new NodeFinder)->find($nodes, static fn (Node $node) => $node instanceof Node\Stmt\ClassLike
            && isset($node->namespacedName) && strtolower($node->namespacedName->toString()) === $name);
        if (count($sites) !== 1) {
            return false;
        }
        foreach (self::declarations($nodes) as $declaration) {
            if (isset($declaration->namespacedName) && $declaration->namespacedName->toString() === $class->getName()
                && $declaration->getStartLine() <= $class->getStartLine() && $declaration->name->getStartLine() >= $class->getStartLine()) {
                $declaredParent = $declaration instanceof Node\Stmt\Class_ ? $declaration->extends?->toString() : null;
                $parent = $class->getParentClass();
                if ($declaredParent !== ($parent === false ? null : $parent->getName())) {
                    return false;
                }
                $declaredTraits = [];
                foreach ($declaration->stmts as $statement) {
                    if ($statement instanceof Node\Stmt\TraitUse) {
                        foreach ($statement->traits as $trait) {
                            $declaredTraits[] = $trait->toString();
                        }
                    }
                }
                $actualTraits = $class->getTraitNames();
                sort($declaredTraits);
                sort($actualTraits);
                if ($declaredTraits !== $actualTraits) {
                    return false;
                }
                $found = true;
                break;
            }
        }
        if (! $found) {
            return false;
        }
        if (($parent = $class->getParentClass()) !== false && ! self::supports($parent)) {
            return false;
        }
        foreach ($class->getTraits() as $trait) {
            if (! self::supports($trait)) {
                return false;
            }
        }

        return true;
    }

    public static function declarations(array $nodes): array
    {
        $classes = [];
        foreach ($nodes as $node) {
            if ($node instanceof Node\Stmt\Namespace_) {
                $classes = [...$classes, ...self::declarations($node->stmts)];
            } elseif ($node instanceof Node\Stmt\ClassLike && $node->name !== null) {
                $classes[] = $node;
            }
        }

        return $classes;
    }
}
