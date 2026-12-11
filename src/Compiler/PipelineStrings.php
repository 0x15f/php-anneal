<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Parse only proven literal names; do not resolve or retain middleware objects. */
final class PipelineStrings
{
    public static function specialize(Node\Stmt\Class_ $pipeline, array $classes, array $pipelines, bool $stockHelpers): bool
    {
        $parser = $pipeline->getMethod('parsePipeString');
        $expected = GeneratedSyntax::method(<<<'PHP'
protected function parsePipeString($pipe) {
    [$name, $parameters] = array_pad(explode(':', $pipe, 2), 2, null);
    if (! is_null($parameters)) { $parameters = explode(',', $parameters); }
    else { $parameters = []; }
    return [$name, $parameters];
}
PHP);
        $printer = new Standard;
        if ($parser === null || $parser->stmts === null || $parser->byRef || $parser->isStatic() || count($parser->params) !== 1
            || $parser->params[0]->byRef || $parser->params[0]->variadic || ! $parser->params[0]->var instanceof Node\Expr\Variable
            || $parser->params[0]->var->name !== 'pipe' || $parser->params[0]->attrGroups !== [] || $parser->attrGroups !== []
            || ($parser->params[0]->type !== null && (! $parser->params[0]->type instanceof Node\Identifier || ! in_array(strtolower($parser->params[0]->type->toString()), ['string', 'mixed'], true)))
            || ($parser->returnType !== null && (! $parser->returnType instanceof Node\Identifier || strtolower($parser->returnType->toString()) !== 'array'))
            || $printer->prettyPrint($parser->stmts) !== $printer->prettyPrint($expected->stmts)) {
            return false;
        }
        $carry = $pipeline->getMethod('carry');
        if ($carry === null || $carry->stmts === null) {
            throw new LogicException('Pipeline string specialization requires its native carry method.');
        }
        $names = [];
        foreach ($classes as $class) {
            if (str_contains($class, ':')) {
                continue;
            }
            foreach ([$class, '\\'.$class] as $name) {
                $names[$name] = var_export($name, true);
            }
        }
        if ($names === []) {
            return false;
        }
        ksort($names);
        $native = '$this->parsePipeString($pipe)';
        $guard = '';
        if (! $stockHelpers) {
            foreach (['array_pad', 'explode', 'is_null'] as $function) {
                $guard .= ' && ! \\function_exists('.var_export('Illuminate\\Pipeline\\'.$function, true).')';
            }
        }
        $arms = [];
        foreach (array_keys($pipelines) as $class) {
            if ((new ReflectionClass($class))->getMethod('parsePipeString')->getDeclaringClass()->getName() !== 'Illuminate\\Pipeline\\Pipeline') {
                continue;
            }
            $key = var_export($class, true);
            $proof = '(\\Anneal\\Generated\\PipelinePlans::$accepted['.$key.'] ??= \\Anneal\\Runtime\\DefinitionPlan::accepts('.$key.', \\Anneal\\Generated\\PipelinePlans::PIPELINES['.$key.']))';
            $arms[] = $key.' => '.$proof.$guard.' ? [$pipe, []] : '.$native;
        }
        if ($arms === []) {
            return false;
        }
        $selection = 'match ($this::class) {'.implode(',', $arms).', default => '.$native.'}';
        $statement = GeneratedSyntax::method('public function parse() { return match ($pipe) {'.implode(',', $names).' => '.$selection.', default => '.$native.'}; }')->stmts[0];
        if (! $statement instanceof Node\Stmt\Return_ || ! $statement->expr instanceof Node\Expr) {
            throw new LogicException('Pipeline parser expression is invalid.');
        }
        $count = 0;
        $nodes = (new NodeTraverser(new class($statement->expr, $count) extends NodeVisitorAbstract
        {
            public function __construct(private Node\Expr $replacement, private int &$count) {}

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable || $node->var->name !== 'this'
                    || ! $node->name instanceof Node\Identifier || $node->name->toString() !== 'parsePipeString'
                    || count($node->args) !== 1 || ! $node->args[0] instanceof Node\Arg || $node->args[0]->unpack
                    || ($node->args[0]->name !== null && $node->args[0]->name->toString() !== 'pipe')
                    || ! $node->args[0]->value instanceof Node\Expr\Variable || $node->args[0]->value->name !== 'pipe') {
                    return null;
                }
                $this->count++;

                return $this->replacement;
            }
        }))->traverse($carry->stmts);
        if ($count !== 1) {
            throw new LogicException('Pipeline string specialization requires one native parser call.');
        }
        $carry->stmts = [];
        foreach ($nodes as $node) {
            if (! $node instanceof Node\Stmt) {
                throw new LogicException('Pipeline parser contains a non-statement.');
            }
            $carry->stmts[] = $node;
        }

        return true;
    }
}
