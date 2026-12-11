<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Definition;
use Anneal\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Pure parentless SDK declarations, with dependencies checked at their native loading point. */
final class FrameworkClass
{
    private array $nodes;

    private Node\Stmt\Namespace_ $namespace;

    public readonly Node\Stmt\Class_ $declaration;

    private ReflectionClass $reflection;

    private array $traits;

    public function __construct(private readonly string $class, private readonly string $root, private readonly string $path, private readonly bool $stockHelpers = false)
    {
        $reflection = new ReflectionClass($class);
        $file = $reflection->getFileName();
        $nodes = (new NodeTraverser(new CloningVisitor))->traverse(Syntax::file($file));
        $namespace = null;
        foreach ($nodes as $node) {
            if ($node instanceof Node\Stmt\Namespace_ && $namespace === null) {
                $namespace = $node;
            } elseif ($node instanceof Node\Stmt\Declare_) {
                if ($node->stmts !== null || count($node->declares) !== 1 || $node->declares[0]->key->toString() !== 'strict_types'
                    || ! $node->declares[0]->value instanceof Node\Scalar\Int_ || ! in_array($node->declares[0]->value->value, [0, 1], true)) {
                    throw new LogicException('Framework overlay requires a stock strict-types declaration.');
                }
            } else {
                throw new LogicException('Framework overlay requires one pure namespace declaration.');
            }
        }
        if ($namespace === null) {
            throw new LogicException('Framework overlay namespace is missing.');
        }
        $target = null;
        foreach ($namespace->stmts as $node) {
            if ($node instanceof Node\Stmt\Class_ && $target === null && isset($node->namespacedName)
                && $node->namespacedName->toString() === $class) {
                $target = $node;
            } elseif (! $node instanceof Node\Stmt\Use_ && ! $node instanceof Node\Stmt\GroupUse) {
                throw new LogicException('Framework overlay requires a pure single-class SDK file.');
            }
        }
        if ($target === null || $target->extends !== null) {
            throw new LogicException('Framework overlay requires a parentless SDK class.');
        }
        foreach ($reflection->getMethods() as $method) {
            if (str_starts_with(strtolower($method->getName()), '__anneal_')) {
                throw new LogicException('Framework overlay method prefix conflicts with installed SDK.');
            }
        }
        $traits = [];
        foreach ($target->stmts as $statement) {
            if ($statement instanceof Node\Stmt\TraitUse) {
                foreach ($statement->traits as $trait) {
                    $traits[] = $trait->toString();
                }
            }
        }
        $this->nodes = $nodes;
        $this->namespace = $namespace;
        $this->declaration = $target;
        $this->reflection = $reflection;
        $this->traits = $traits;
    }

    public function generate(): array
    {
        $file = $this->reflection->getFileName();
        $root = $this->root;
        $reflection = $this->reflection;
        $nodes = $this->nodes;
        $namespace = $this->namespace;
        $target = $this->declaration;
        $traits = $this->traits;
        $interfaces = array_map(static fn (Node\Name $interface) => $interface->toString(), $target->implements);
        // Preserve public SDK source constants before introducing owned-file machinery.
        $nodes = (new NodeTraverser(new class($file) extends NodeVisitorAbstract
        {
            public function __construct(private string $file) {}

            public function leaveNode(Node $node): ?Node
            {
                return match (true) {
                    $node instanceof Node\Scalar\MagicConst\File => new Node\Scalar\String_($this->file),
                    $node instanceof Node\Scalar\MagicConst\Dir => new Node\Scalar\String_(dirname($this->file)),
                    $node instanceof Node\Scalar\MagicConst\Line => new Node\Scalar\Int_($node->getStartLine()),
                    default => null,
                };
            }
        }))->traverse($nodes);
        $namespaceName = $namespace->name->toString();
        $nodes = (new NodeTraverser(new class($namespaceName, $this->stockHelpers) extends NodeVisitorAbstract
        {
            public function __construct(private string $namespace, private bool $stock) {}

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\FuncCall || ! $node->name instanceof Node\Name
                    || $node->name instanceof Node\Name\FullyQualified || $node->name instanceof Node\Name\Relative || count($node->name->getParts()) !== 1) {
                    return null;
                }
                $name = $this->namespace.'\\'.$node->name->toString();
                if (function_exists($name)) {
                    throw new LogicException('Framework overlays require stock helper namespaces.');
                }

                if ($this->stock) {
                    if (! function_exists($node->name->toString())) {
                        throw new LogicException('Stock helper qualification requires an available global function.');
                    }
                    $node->name = new Node\Name\FullyQualified($node->name->toString());

                    return $node;
                }

                return new Node\Expr\Ternary(new Node\Expr\FuncCall(new Node\Name\FullyQualified('function_exists'), [new Node\Arg(new Node\Scalar\String_($name))]),
                    new Node\Expr\Throw_(new Node\Expr\New_(new Node\Name\FullyQualified('LogicException'), [new Node\Arg(new Node\Scalar\String_('Framework overlays require stock helper namespaces.'))])), $node);
            }
        }))->traverse($nodes);
        $original = str_starts_with($file, $root.'/') ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file];
        $expected = Definition::of($reflection, $root);
        $guard = GeneratedSyntax::method('public function guard() { if (\\Anneal\\Runtime\\FrameworkOverlay::prepare('.var_export($this->class, true).', '.var_export($original, true).', '.var_export($traits, true).', '.var_export($expected, true).', '.var_export($interfaces, true).')) {} }')->stmts[0];
        if (! $guard instanceof Node\Stmt\If_) {
            throw new LogicException('Framework overlay guard is invalid.');
        }
        foreach ($namespace->stmts as $index => $statement) {
            if ($statement === $target) {
                $guard->stmts = [$target];
                $namespace->stmts[$index] = $guard;
            }
        }

        return ['files' => [$this->path => (new Standard)->prettyPrintFile($nodes)."\n"],
            'map' => [$this->class => ['file' => $this->path, 'original' => $original]]];
    }
}
