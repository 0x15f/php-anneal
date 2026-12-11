<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/** Observe literal calls; runtime lowering stays inside the native SDK facade frame. */
final class FacadePass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public array $proxies = [];

    public function __construct(private readonly string $file) {}

    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof Node\Expr\StaticCall || ! $node->class instanceof Node\Name
            || ! $node->name instanceof Node\Identifier || $node->isFirstClassCallable()) {
            return null;
        }
        $class = $node->class->toString();
        $method = $node->name->toString();
        if (! is_subclass_of($class, 'Illuminate\\Support\\Facades\\Facade')) {
            return null;
        }
        if (! StableClass::supports(new \ReflectionClass($class))) {
            $this->diagnostics[] = new Diagnostic('facades', 'fallback', $class.'::'.$method,
                'Conditional facade declarations or ancestors retain their original dispatch.', $this->file, $node->getStartLine());

            return null;
        }
        if (method_exists($class, $method)) {
            $this->diagnostics[] = new Diagnostic('facades', 'unchanged', $class.'::'.$method,
                'Declared facade methods retain their original implementation.', $this->file, $node->getStartLine());

            return null;
        }
        if ((new \ReflectionMethod($class, '__callStatic'))->getDeclaringClass()->getName()
            !== 'Illuminate\\Support\\Facades\\Facade') {
            $this->diagnostics[] = new Diagnostic('facades', 'fallback', $class.'::'.$method,
                'Custom static dispatch is not replaced.', $this->file, $node->getStartLine());

            return null;
        }
        $proxy = 'F'.substr(hash('sha256', $class), 0, 20);
        Metadata::useClass(new \ReflectionClass($class));
        $this->proxies[$proxy]['class'] = $class;
        $this->proxies[$proxy]['methods'][$method] = true;
        $this->diagnostics[] = new Diagnostic('facades', 'compiled', $class.'::'.$method,
            'Literal target selected in the native facade frame when early SDK activation is available; source calls remain unchanged.', $this->file, $node->getStartLine());

        return null;
    }
}
