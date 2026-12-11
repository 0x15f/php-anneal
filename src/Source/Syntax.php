<?php

declare(strict_types=1);

namespace Anneal\Source;

use LogicException;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final class Syntax
{
    private static array $files = [];

    public static function file(string $file): array
    {
        $source = file_get_contents($file);
        if ($source === false) {
            throw new LogicException('Metadata source could not be read.');
        }
        $hash = hash('sha256', $source);
        if ((self::$files[$file]['hash'] ?? null) !== $hash) {
            $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
            self::$files[$file] = ['hash' => $hash, 'nodes' => (new NodeTraverser(new NameResolver))->traverse($nodes)];
        }

        return self::$files[$file]['nodes'];
    }

    public static function strictTypes(string|array $file): bool
    {
        foreach (is_array($file) ? $file : self::file($file) as $node) {
            if ($node instanceof Declare_) {
                foreach ($node->declares as $declare) {
                    if ($declare->key->toString() === 'strict_types') {
                        return $declare->value instanceof Int_ && $declare->value->value === 1;
                    }
                }
            }
        }

        return false;
    }

    public static function digest(string $file): string
    {
        self::file($file);

        return self::$files[$file]['hash'];
    }
}
