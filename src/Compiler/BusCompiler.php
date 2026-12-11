<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Definition;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;

/** Replace repeated trait walks with verified declaration metadata, never job instances. */
final class BusCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes, string $root, bool $stockHelpers = false): array
    {
        try {
            $helpers = [];
            foreach (['class_uses_recursive', 'trait_uses_recursive'] as $helper) {
                $helpers[$helper] = HelperRecipe::make($helper, $root);
            }
        } catch (LogicException $error) {
            $this->diagnostics[] = new Diagnostic('jobs', 'fallback', 'trait-helpers', $error->getMessage());

            return ['files' => [], 'map' => []];
        }
        $definitions = $traits = [];
        foreach ($classes as $class) {
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isInternal() || ! StableClass::supports($reflection)) {
                $this->diagnostics[] = new Diagnostic('jobs', 'fallback', $class, 'Unstable or internal declarations retain native trait lookup.');

                continue;
            }
            $traits[$class] = \class_uses_recursive($class);
            $definitions[$class] = Definition::of($reflection, $root);
            Metadata::useClass($reflection);
        }
        if ($traits === []) {
            return ['files' => [], 'map' => []];
        }
        ksort($traits);
        ksort($definitions);
        $framework = new FrameworkClass('Illuminate\\Bus\\Dispatcher', $root, 'framework/BusDispatcher.php', $stockHelpers);
        $dispatch = $framework->declaration->getMethod('dispatchNow');
        if ($dispatch === null || $dispatch->stmts === null || ! isset($dispatch->params[0])
            || ! $dispatch->params[0]->var instanceof Node\Expr\Variable || $dispatch->params[0]->var->name !== 'command') {
            throw new LogicException('Installed bus dispatch protocol is unsupported.');
        }
        $native = 'class_uses_recursive($command)';
        $helperProofs = [];
        foreach ($helpers as $name => $_) {
            $key = var_export($name, true);
            $helperProofs[] = '\\Anneal\\Runtime\\FunctionPlan::accepts('.$key.', \\Anneal\\Generated\\BusPlans::HELPERS['.$key.'])';
        }
        $helperProof = '(\\Anneal\\Generated\\BusPlans::$helpers ??= ('.implode(' && ', $helperProofs).'))';
        $namespace = $stockHelpers ? '' : ' && ! \\function_exists(\'Illuminate\\\\Bus\\\\class_uses_recursive\')';
        $arms = [];
        foreach ($traits as $class => $_) {
            $key = var_export($class, true);
            $proof = '(\\Anneal\\Generated\\BusPlans::$accepted['.$key.'] ??= \\Anneal\\Runtime\\DefinitionPlan::accepts('.$key.', \\Anneal\\Generated\\BusPlans::CLASSES['.$key.']))';
            $arms[] = $key.' => '.$proof.' ? \\Anneal\\Generated\\BusPlans::TRAITS['.$key.'] : '.$native;
        }
        $statement = GeneratedSyntax::method('public function uses() { return \\is_object($command)'.$namespace.' && '.$helperProof.' ? match (\\get_debug_type($command)) {'.implode(',', $arms).', default => '.$native.'} : '.$native.'; }')->stmts[0];
        if (! $statement instanceof Node\Stmt\Return_ || ! $statement->expr instanceof Node\Expr) {
            throw new LogicException('Bus trait expression is invalid.');
        }
        $count = 0;
        $nodes = (new NodeTraverser(new class($statement->expr, $count) extends NodeVisitorAbstract
        {
            public function __construct(private Node\Expr $replacement, private int &$count) {}

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\FuncCall || ! $node->name instanceof Node\Name || $node->name->toString() !== 'class_uses_recursive'
                    || count($node->args) !== 1 || ! $node->args[0] instanceof Node\Arg || $node->args[0]->unpack
                    || ($node->args[0]->name !== null && $node->args[0]->name->toString() !== 'class')
                    || ! $node->args[0]->value instanceof Node\Expr\Variable || $node->args[0]->value->name !== 'command') {
                    return null;
                }
                $this->count++;

                return $this->replacement;
            }
        }))->traverse($dispatch->stmts);
        if ($count !== 1) {
            throw new LogicException('Installed bus requires one recognized trait lookup.');
        }
        $dispatch->stmts = [];
        foreach ($nodes as $node) {
            if (! $node instanceof Node\Stmt) {
                throw new LogicException('Bus dispatch contains a non-statement.');
            }
            $dispatch->stmts[] = $node;
        }
        Metadata::useClass(new ReflectionClass('Illuminate\\Bus\\Dispatcher'));
        $result = $framework->generate();
        $result['files']['BusPlans.php'] = "<?php\nnamespace Anneal\\Generated;\nfinal class BusPlans { public static ?bool \$helpers = null; public static array \$accepted = []; public const HELPERS = ".var_export($helpers, true).'; public const CLASSES = '.var_export($definitions, true).'; public const TRAITS = '.var_export($traits, true)."; }\n";
        foreach ($traits as $class => $_) {
            $this->diagnostics[] = new Diagnostic('jobs', 'compiled', $class, 'Verified trait metadata replaces recursive job trait discovery; job state, handler resolution, pipelines and queue behavior remain live.');
        }

        return $result;
    }
}
