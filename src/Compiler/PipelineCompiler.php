<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;

/** Specialize middleware calls in their existing SDK closure and exception frame. */
final class PipelineCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes, string $root, bool $stockHelpers = false): array
    {
        $pipes = [];
        foreach ($classes as $class) {
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isSubclassOf('Illuminate\\Pipeline\\Pipeline')) {
                $this->diagnostics[] = new Diagnostic('pipelines', 'fallback', $class, 'Custom pipeline subclasses retain native dispatch and their live property, parsing and hook policies.');
            }
            if (! $reflection->hasMethod('handle')) {
                continue;
            }
            if (! $reflection->getMethod('handle')->isPublic() || ! StableClass::supports($reflection)) {
                $this->diagnostics[] = new Diagnostic('pipelines', 'fallback', $class.'::handle', 'Non-public methods and unstable declarations retain native pipeline dispatch.');

                continue;
            }
            $pipes[$class] = Definition::of($reflection, $root);
            Metadata::useClass($reflection);
            $this->diagnostics[] = new Diagnostic('pipelines', 'compiled', $class.'::handle',
                'Literal middleware call in the native pipeline frame; container resolution, parameters, callables, hooks and exception policy remain live.');
        }
        if ($pipes === []) {
            return ['files' => [], 'map' => []];
        }
        ksort($pipes);
        $framework = new FrameworkClass('Illuminate\\Pipeline\\Pipeline', $root, 'framework/Pipeline.php', $stockHelpers);
        $pipelines = [];
        foreach (['Illuminate\\Pipeline\\Pipeline', 'Illuminate\\Routing\\Pipeline'] as $class) {
            $reflection = new ReflectionClass($class);
            if ($reflection->getProperty('method')->getDeclaringClass()->getName() !== 'Illuminate\\Pipeline\\Pipeline'
                || $reflection->hasMethod('__get') || $reflection->hasMethod('__isset')
                || (method_exists($reflection->getProperty('method'), 'getHooks') && $reflection->getProperty('method')->getHooks() !== [])) {
                throw new LogicException('Pipeline method selection requires a stock property without magic access.');
            }
            $pipelines[$class] = Definition::of($reflection, $root);
            Metadata::useClass($reflection);
        }
        $carry = $framework->declaration->getMethod('carry');
        if ($carry === null || $carry->stmts === null) {
            throw new LogicException('Installed pipeline carry method is unavailable.');
        }
        $proof = static fn (string $class, string $group): string => '(\\Elide\\Generated\\PipelinePlans::$accepted['.var_export($class, true).'] ??= \\Elide\\Runtime\\DefinitionPlan::accepts('.var_export($class, true).', \\Elide\\Generated\\PipelinePlans::'.$group.'['.var_export($class, true).']))';
        $native = '(method_exists($pipe, $this->method) ? $pipe->{$this->method}(...$parameters) : $pipe(...$parameters))';
        $arms = [];
        foreach ($pipes as $class => $_) {
            $arms[] = var_export($class, true).' => '.$proof($class, 'PIPES').' ? $pipe->handle(...$parameters) : '.$native;
        }
        $dispatch = 'match (\\get_debug_type($pipe)) {'.implode(',', $arms).', default => '.$native.'}';
        $arms = [];
        foreach ($pipelines as $class => $_) {
            $helperGuard = $stockHelpers ? '' : ' && ! \\function_exists(\'Illuminate\\\\Pipeline\\\\method_exists\')';
            $arms[] = var_export($class, true).' => '.$proof($class, 'PIPELINES').' && isset($this->method) && $this->method === \'handle\''.$helperGuard.' ? '.$dispatch.' : '.$native;
        }
        $statement = GeneratedSyntax::method('public function call() { return match ($this::class) {'.implode(',', $arms).', default => '.$native.'}; }')->stmts[0];
        if (! $statement instanceof Node\Stmt\Return_ || ! $statement->expr instanceof Node\Expr) {
            throw new LogicException('Pipeline dispatcher expression is invalid.');
        }
        $replacement = $statement->expr;
        $count = 0;
        $statements = (new NodeTraverser(new class($replacement, $count) extends NodeVisitorAbstract
        {
            public function __construct(private Node\Expr $replacement, private int &$count) {}

            private function variable(Node $node, string $name): bool
            {
                return $node instanceof Node\Expr\Variable && $node->name === $name;
            }

            private function methodName(Node $node): bool
            {
                return $node instanceof Node\Expr\PropertyFetch && $this->variable($node->var, 'this')
                    && $node->name instanceof Node\Identifier && $node->name->toString() === 'method';
            }

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\Ternary || ! $node->cond instanceof Node\Expr\FuncCall
                    || ! $node->cond->name instanceof Node\Name || $node->cond->name->toString() !== 'method_exists'
                    || count($node->cond->args) !== 2 || ! $node->cond->args[0] instanceof Node\Arg || ! $node->cond->args[1] instanceof Node\Arg
                    || $node->cond->args[0]->unpack || $node->cond->args[1]->unpack
                    || ($node->cond->args[0]->name !== null && $node->cond->args[0]->name->toString() !== 'object_or_class')
                    || ($node->cond->args[1]->name !== null && $node->cond->args[1]->name->toString() !== 'method')
                    || ! $this->variable($node->cond->args[0]->value, 'pipe')
                    || ! $this->methodName($node->cond->args[1]->value) || ! $node->if instanceof Node\Expr\MethodCall
                    || ! $this->variable($node->if->var, 'pipe') || ! $this->methodName($node->if->name)
                    || ! CallSyntax::ordinary($node->if) || count($node->if->args) !== 1 || ! $node->if->args[0]->unpack
                    || ! $this->variable($node->if->args[0]->value, 'parameters') || ! $node->else instanceof Node\Expr\FuncCall
                    || ! $this->variable($node->else->name, 'pipe') || ! CallSyntax::ordinary($node->else)
                    || count($node->else->args) !== 1 || ! $node->else->args[0]->unpack
                    || ! $this->variable($node->else->args[0]->value, 'parameters')) {
                    return null;
                }
                $this->count++;

                return $this->replacement;
            }
        }))->traverse($carry->stmts);
        if ($count !== 1) {
            throw new LogicException('Installed pipeline requires one recognized middleware invocation.');
        }
        $carry->stmts = [];
        foreach ($statements as $statement) {
            if (! $statement instanceof Node\Stmt) {
                throw new LogicException('Pipeline carry contains a non-statement.');
            }
            $carry->stmts[] = $statement;
        }
        $strings = PipelineStrings::specialize($framework->declaration, array_keys($pipes), $pipelines, $stockHelpers);
        $parseCache = PipelineParseCache::specialize($framework->declaration, $pipelines, $stockHelpers);
        $this->diagnostics[] = new Diagnostic('pipelines', $parseCache ? 'compiled' : 'fallback', 'bounded-pipe-parses',
            $parseCache ? 'Up to 64 immutable string parse results of at most 4096 bytes are reused under the explicit stock-helper contract; middleware resolution remains live.' : 'Bounded pipe parsing requires a supported SDK and the explicit stock-helper contract.');
        if ($stockHelpers) {
            PipelineArguments::specialize($framework->declaration);
        }
        $this->diagnostics[] = new Diagnostic('pipelines', $strings ? 'compiled' : 'fallback', 'literal-pipe-strings',
            $strings ? 'Bare middleware class names have compiled parse results; parameterized names and custom pipeline parsers remain live.' : 'Installed pipe-string parser policy is unsupported; native parsing remains live.');
        $result = $framework->generate();
        $result['files']['PipelinePlans.php'] = "<?php\nnamespace Elide\\Generated;\nfinal class PipelinePlans { public static array \$accepted = []; public const PIPELINES = ".var_export($pipelines, true).'; public const PIPES = '.var_export($pipes, true)."; }\n";

        return $result;
    }
}
