<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

/** Replace method bodies without moving unaffected SDK declarations or closure ranges. */
final class MethodBodySource
{
    /** @param array<string, list<Node\Stmt>> $bodies @param array<string, string> $prefixes */
    public static function render(string $file, string $class, array $bodies = [], array $prefixes = [], ?string $guard = null): string
    {
        $file = realpath($file) ?: $file;
        $source = file_get_contents($file);
        if ($source === false) {
            throw new LogicException('SDK method source is unavailable.');
        }
        $finder = new NodeFinder;
        $nodes = Syntax::file($file);
        if ($finder->findFirst($nodes, static fn (Node $node) => $node instanceof Node\Expr\Include_ || $node instanceof Node\Expr\Eval_
            || $node instanceof Node\Stmt\HaltCompiler || ($node instanceof Node\Stmt\Class_ && $node->isAnonymous())) !== null) {
            throw new LogicException('SDK file identity requires native source for includes, eval or anonymous classes.');
        }
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\Declare_::class) as $declaration) {
            $entry = $declaration->declares[0] ?? null;
            if ($declaration->stmts !== null || count($declaration->declares) !== 1 || $entry === null
                || $entry->key->toString() !== 'strict_types' || ! $entry->value instanceof Node\Scalar\Int_
                || ! in_array($entry->value->value, [0, 1], true)) {
                throw new LogicException('SDK body overlays require a stock strict-types declaration without execution hooks.');
            }
        }
        $classes = $finder->find($nodes, static fn (Node $node) => $node instanceof Node\Stmt\Class_
            && isset($node->namespacedName) && $node->namespacedName->toString() === $class);
        if (count($classes) !== 1 || ! $classes[0] instanceof Node\Stmt\Class_) {
            throw new LogicException('SDK method declaration is ambiguous.');
        }
        $declaration = $classes[0];
        $edits = $replaced = [];
        foreach (array_unique([...array_keys($bodies), ...array_keys($prefixes)]) as $name) {
            $method = $declaration->getMethod($name);
            $first = $method?->stmts[0] ?? null;
            if ($method === null || $method->stmts === null || $first === null || $first->getStartFilePos() < 0) {
                throw new LogicException('SDK method body insertion point is unavailable.');
            }
            $prefix = isset($prefixes[$name]) ? self::singleLine($prefixes[$name]) : '';
            if (! isset($bodies[$name])) {
                $edits[] = [$first->getStartFilePos(), 0, $prefix];

                continue;
            }
            $last = $method->stmts[array_key_last($method->stmts)];
            $length = $last->getEndFilePos() - $first->getStartFilePos() + 1;
            if ($length < 1) {
                throw new LogicException('SDK method source span is invalid.');
            }
            $statements = (new NodeTraverser(new CloningVisitor, new class($file) extends NodeVisitorAbstract
            {
                public function __construct(private string $file) {}

                public function leaveNode(Node $node): ?Node
                {
                    if ($node instanceof Node\Scalar\MagicConst\Line && $node->getStartLine() < 1) {
                        throw new LogicException('Generated SDK line magic has no native coordinate.');
                    }

                    return match (true) {
                        $node instanceof Node\Scalar\MagicConst\File => new Node\Scalar\String_($this->file),
                        $node instanceof Node\Scalar\MagicConst\Dir => new Node\Scalar\String_(dirname($this->file)),
                        $node instanceof Node\Scalar\MagicConst\Line => new Node\Scalar\Int_($node->getStartLine()),
                        default => null,
                    };
                }
            }))->traverse($bodies[$name]);
            $replacement = $prefix.self::compact((new Standard)->prettyPrint($statements));
            $budget = self::breaks(substr($source, $first->getStartFilePos(), $length));
            $used = self::breaks($replacement);
            if ($used > $budget) {
                throw new LogicException('SDK replacement exceeds its native source line budget.');
            }
            $replacement .= str_repeat("\n", $budget - $used);
            $edits[] = [$first->getStartFilePos(), $length, $replacement];
            $replaced[] = [$first->getStartFilePos(), $last->getEndFilePos()];
        }
        foreach ($finder->find($nodes, static fn (Node $node) => $node instanceof Node\Scalar\MagicConst\File || $node instanceof Node\Scalar\MagicConst\Dir) as $magic) {
            foreach ($replaced as [$start, $end]) {
                if ($magic->getStartFilePos() >= $start && $magic->getEndFilePos() <= $end) {
                    continue 2;
                }
            }
            $literal = var_export($magic instanceof Node\Scalar\MagicConst\File ? $file : dirname($file), true);
            if (strpbrk($literal, "\r\n") !== false) {
                throw new LogicException('SDK overlay requires line-preserving source paths.');
            }
            $edits[] = [$magic->getStartFilePos(), $magic->getEndFilePos() - $magic->getStartFilePos() + 1, $literal];
        }
        if ($guard !== null) {
            $position = $declaration->getStartFilePos();
            $comment = $declaration->getDocComment();
            if ($comment !== null && $comment->getStartFilePos() >= 0) {
                $position = min($position, $comment->getStartFilePos());
            }
            $edits[] = [$position, 0, 'if ('.self::singleLine($guard).') { '];
            $edits[] = [$declaration->getEndFilePos() + 1, 0, ' }'];
        }
        usort($edits, static fn ($left, $right) => $right[0] <=> $left[0]);
        $originalLines = self::breaks($source);
        foreach ($edits as [$position, $length, $replacement]) {
            $source = substr_replace($source, $replacement, $position, $length);
        }
        if (self::breaks($source) !== $originalLines) {
            throw new LogicException('SDK overlay changed native source line ranges.');
        }

        return $source;
    }

    public static function singleLine(string $source): string
    {
        $result = self::compact($source);
        if (strpbrk($result, "\r\n") !== false) {
            throw new LogicException('SDK metadata cannot preserve native source line ranges.');
        }

        return $result.' ';
    }

    private static function compact(string $source): string
    {
        $result = '';
        foreach (token_get_all('<?php '.$source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_OPEN_TAG) {
                    continue;
                }
                $result .= in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1];
            } else {
                $result .= $token;
            }
        }

        return $result;
    }

    private static function breaks(string $source): int
    {
        return substr_count(str_replace(["\r\n", "\r"], "\n", $source), "\n");
    }
}
