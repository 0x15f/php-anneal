<?php

declare(strict_types=1);

namespace Anneal\Source;

use LogicException;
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

    public static function digest(string $file): string
    {
        self::file($file);

        return self::$files[$file]['hash'];
    }
}
