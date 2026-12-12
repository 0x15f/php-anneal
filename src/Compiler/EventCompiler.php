<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Metadata;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;
use ReflectionMethod;

/** Lower queue reflection to a loaded-type intrinsic without freezing listener facts. */
final class EventCompiler
{
    public array $diagnostics = [];

    public function compile(string $root, bool $stockHelpers = false): array
    {
        $framework = new FrameworkClass('Illuminate\\Events\\Dispatcher', $root, 'framework/Dispatcher.php', $stockHelpers);
        $interfaces = $framework->declaration->getMethod('addInterfaceListeners');
        $interfaceMetadata = $interfaces !== null && EventInterfacesRecipe::apply($interfaces, $stockHelpers);
        if ($interfaceMetadata && ! $stockHelpers) {
            $interfaces->stmts = [...GeneratedSyntax::method('protected function helpers() { if (\\function_exists(\'Illuminate\\\\Events\\\\class_implements\')) { throw new \\LogicException(\'Framework overlays require stock helper namespaces.\'); } }')->stmts, ...$interfaces->stmts];
        }
        $this->diagnostics[] = new Diagnostic('events', $interfaceMetadata ? 'compiled' : 'fallback', 'addInterfaceListeners',
            $interfaceMetadata ? 'Loaded class interface metadata is memoized; listener arrays, ordering, preparation hooks and native helper binding remain live.' : 'Installed interface listener protocol is unsupported; native interface lookup retained.');
        $method = $framework->declaration->getMethod('handlerShouldBeQueued');
        if ($method === null || $method->stmts === null || count($method->params) !== 1
            || ! $method->params[0]->var instanceof Node\Expr\Variable || $method->params[0]->var->name !== 'class') {
            $this->diagnostics[] = new Diagnostic('events', 'fallback', 'handlerShouldBeQueued', 'Installed queue-reflection protocol is unsupported.');

            return ['files' => [], 'map' => []];
        }
        $native = '(new \\ReflectionClass($class))->implementsInterface(\\Illuminate\\Contracts\\Queue\\ShouldQueue::class)';
        $statement = GeneratedSyntax::method('public function queuePolicy() { return \\is_string($class) && \\class_exists($class, false) && \\interface_exists(\\Illuminate\\Contracts\\Queue\\ShouldQueue::class, false) ? \\is_subclass_of($class, \\Illuminate\\Contracts\\Queue\\ShouldQueue::class, true) : '.$native.'; }')->stmts[0];
        if (! $statement instanceof Node\Stmt\Return_ || ! $statement->expr instanceof Node\Expr) {
            throw new LogicException('Event queue expression is invalid.');
        }
        $constructorName = (new ReflectionMethod(ReflectionClass::class, '__construct'))->getParameters()[0]->getName();
        $interfaceName = (new ReflectionMethod(ReflectionClass::class, 'implementsInterface'))->getParameters()[0]->getName();
        $count = 0;
        $nodes = (new NodeTraverser(new class($statement->expr, $count, $constructorName, $interfaceName) extends NodeVisitorAbstract
        {
            public function __construct(private Node\Expr $replacement, private int &$count, private string $constructorName, private string $interfaceName) {}

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\MethodCall || ! $node->name instanceof Node\Identifier || $node->name->toString() !== 'implementsInterface'
                    || ! $node->var instanceof Node\Expr\New_ || ! $node->var->class instanceof Node\Name\FullyQualified || $node->var->class->toString() !== 'ReflectionClass'
                    || count($node->var->args) !== 1 || ! $node->var->args[0] instanceof Node\Arg || $node->var->args[0]->unpack
                    || ($node->var->args[0]->name !== null && $node->var->args[0]->name->toString() !== $this->constructorName)
                    || ! $node->var->args[0]->value instanceof Node\Expr\Variable || $node->var->args[0]->value->name !== 'class'
                    || count($node->args) !== 1 || ! $node->args[0] instanceof Node\Arg || $node->args[0]->unpack
                    || ($node->args[0]->name !== null && $node->args[0]->name->toString() !== $this->interfaceName)
                    || ! $node->args[0]->value instanceof Node\Expr\ClassConstFetch || ! $node->args[0]->value->class instanceof Node\Name\FullyQualified
                    || $node->args[0]->value->class->toString() !== 'Illuminate\\Contracts\\Queue\\ShouldQueue'
                    || ! $node->args[0]->value->name instanceof Node\Identifier || strtolower($node->args[0]->value->name->toString()) !== 'class') {
                    return null;
                }
                $this->count++;

                return $this->replacement;
            }
        }))->traverse($method->stmts);
        if ($count !== 1) {
            $this->diagnostics[] = new Diagnostic('events', 'fallback', 'handlerShouldBeQueued', 'Installed queue-reflection call shape is unsupported.');

            return ['files' => [], 'map' => []];
        }
        $method->stmts = [];
        foreach ($nodes as $node) {
            if (! $node instanceof Node\Stmt) {
                throw new LogicException('Event method contains a non-statement.');
            }
            $method->stmts[] = $node;
        }
        Metadata::useClass(new ReflectionClass('Illuminate\\Events\\Dispatcher'));
        $this->diagnostics[] = new Diagnostic('events', 'compiled', 'handlerShouldBeQueued', 'Loaded class/interface queries use the native relationship predicate; cold symbols, non-class inputs and reflection failures retain the original path. Queue preferences, bindings and delivery remain native.');

        return $framework->generate();
    }
}
