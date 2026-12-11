<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Metadata;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;
use ReflectionMethod;

/** Literal rule calls in the native validator frame; no data or extension snapshots. */
final class ValidatorCompiler
{
    public array $diagnostics = [];

    public function compile(string $root, bool $stockHelpers = false): array
    {
        $class = new ReflectionClass('Illuminate\\Validation\\Validator');
        $names = [];
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isStatic() && preg_match('/^validate[A-Z]/', $method->getName())) {
                $names[] = $method->getName();
            }
        }
        sort($names);
        $framework = new FrameworkClass($class->getName(), $root, 'framework/Validator.php', $stockHelpers);
        $method = $framework->declaration->getMethod('validateAttribute');
        if ($method === null || $method->stmts === null || $names === []) {
            $this->diagnostics[] = new Diagnostic('validators', 'fallback', 'validateAttribute', 'Installed rule-dispatch protocol is unsupported.');

            return ['files' => [], 'map' => []];
        }
        $count = 0;
        $nodes = (new NodeTraverser(new class($names, $count) extends NodeVisitorAbstract
        {
            public function __construct(private array $names, private int &$count) {}

            private function variableArguments(array $arguments): bool
            {
                foreach ($arguments as $argument) {
                    if (! $argument instanceof Node\Arg) {
                        return false;
                    }
                    if ($argument->value instanceof Node\Expr\Variable && is_string($argument->value->name)) {
                        continue;
                    }
                    if (! $argument->unpack || ! $argument->value instanceof Node\Expr\Array_) {
                        return false;
                    }
                    foreach ($argument->value->items as $item) {
                        if ($item === null || $item->key !== null || $item->unpack || $item->byRef || ! $item->value instanceof Node\Expr\Variable || ! is_string($item->value->name)) {
                            return false;
                        }
                    }
                }

                return true;
            }

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable || $node->var->name !== 'this'
                    || ! $node->name instanceof Node\Expr\Variable || $node->name->name !== 'method' || $node->isFirstClassCallable() || ! $this->variableArguments($node->args)) {
                    return null;
                }
                $arms = [];
                foreach ($this->names as $name) {
                    $call = (new NodeTraverser(new CloningVisitor))->traverse([$node])[0];
                    if (! $call instanceof Node\Expr\MethodCall) {
                        throw new LogicException('Validator rule call clone is invalid.');
                    }
                    $call->name = new Node\Identifier($name);
                    $arms[] = new Node\MatchArm([new Node\Scalar\String_($name)], $call);
                }
                $arms[] = new Node\MatchArm(null, $node);
                $this->count++;

                return new Node\Expr\Match_(clone $node->name, $arms);
            }
        }))->traverse($method->stmts);
        if ($count !== 1) {
            $this->diagnostics[] = new Diagnostic('validators', 'fallback', 'validateAttribute', 'Installed validator requires one recognized dynamic rule call with variable arguments.');

            return ['files' => [], 'map' => []];
        }
        $method->stmts = [];
        foreach ($nodes as $node) {
            if (! $node instanceof Node\Stmt) {
                throw new LogicException('Validator dispatch contains a non-statement.');
            }
            $method->stmts[] = $node;
        }
        Metadata::useClass($class);
        $this->diagnostics[] = new Diagnostic('validators', 'compiled', 'validateAttribute', count($names).' literal public rule targets preserve live data, virtual overrides, custom extensions and native argument evaluation in the validator frame.');

        return $framework->generate();
    }
}
