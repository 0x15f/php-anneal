<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

final class HelperPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public array $definitions = [];

    public function __construct(private readonly string $file, private readonly string $root) {}

    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof Node\Expr\FuncCall || ! $node->name instanceof Node\Name) {
            return null;
        }
        $name = strtolower($node->name->toString());
        if (! in_array($name, ['app', 'resolve'], true)) {
            return null;
        }
        try {
            $qualified = $node->name->getAttribute('namespacedName');
            if (! $node->name instanceof Node\Name\FullyQualified && $qualified instanceof Node\Name && strtolower($qualified->toString()) !== $name) {
                throw new \LogicException('Unqualified namespace fallback retains PHP call-site resolution caching. Use a canonical function name or function import for inlining.');
            }
            if ($node->getAttribute('elideReferenceSensitive', false)) {
                throw new \LogicException('Reference-sensitive helper use retains its original call syntax.');
            }
            if (! CallSyntax::ordinary($node)) {
                throw new \LogicException('Partial and first-class helper callables retain their original function identity.');
            }
            $abstract = new Node\Expr\ConstFetch(new Node\Name('null'));
            $parameters = new Node\Expr\Array_;
            $seen = [];
            foreach ($node->args as $index => $argument) {
                $key = $argument->name?->toString() ?? ($index === 0 ? ($name === 'app' ? 'abstract' : 'name') : 'parameters');
                $slot = $key === ($name === 'app' ? 'abstract' : 'name') ? 'abstract' : ($key === 'parameters' ? 'parameters' : null);
                if ($index > 1 || $slot === null || isset($seen[$slot]) || $argument->unpack || $argument->byRef || ! self::pure($argument->value)) {
                    throw new \LogicException('Dynamic or ambiguous helper arguments retain native evaluation order and validation.');
                }
                $seen[$slot] = true;
                if ($slot === 'abstract') {
                    $abstract = $argument->value;
                } else {
                    $parameters = $argument->value;
                }
            }
            if (($name === 'resolve' && ! isset($seen['abstract'])) || ! $parameters instanceof Node\Expr\Array_) {
                throw new \LogicException('Helper signature validation remains native.');
            }
            foreach ($name === 'resolve' ? ['app', 'resolve'] : ['app'] as $dependency) {
                $this->definitions[$dependency] ??= HelperRecipe::make($dependency, $this->root);
            }
            $container = new Node\Expr\StaticCall(new Node\Name\FullyQualified('Illuminate\\Container\\Container'), 'getInstance');
            $call = $abstract instanceof Node\Expr\ConstFetch && strtolower($abstract->name->toString()) === 'null'
                ? $container : new Node\Expr\MethodCall($container, 'make', [new Node\Arg($abstract), new Node\Arg($parameters)]);
            $guard = self::guard($name);
            if ($name === 'resolve') {
                $guard = new Node\Expr\BinaryOp\BooleanAnd(self::guard('app'), $guard);
            }
            $this->diagnostics[] = new Diagnostic('helpers', 'compiled', $name,
                'Stock helper body inlined with current-container, function-identity guards.', $this->file, $node->getStartLine());

            return new Node\Expr\Ternary($guard, $call, $node, $node->getAttributes());
        } catch (\LogicException $error) {
            $this->diagnostics[] = new Diagnostic('helpers', 'fallback', $name, $error->getMessage(), $this->file, $node->getStartLine());

            return null;
        }
    }

    private static function pure(Node\Expr $node): bool
    {
        if ($node instanceof Node\Scalar\String_ || $node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\Float_) {
            return true;
        }
        if ($node instanceof Node\Expr\ConstFetch) {
            return in_array(strtolower($node->name->toString()), ['null', 'true', 'false'], true);
        }
        if ($node instanceof Node\Expr\ClassConstFetch) {
            return $node->class instanceof Node\Name && ! $node->class->isSpecialClassName() && $node->name instanceof Node\Identifier && strtolower($node->name->toString()) === 'class';
        }
        if ($node instanceof Node\Expr\Array_) {
            $appendWouldOverflow = false;
            foreach ($node->items as $item) {
                if ($item->key === null && $appendWouldOverflow) {
                    return false;
                }
                if (($item->key instanceof Node\Scalar\Int_ && $item->key->value === PHP_INT_MAX)
                    || ($item->key instanceof Node\Scalar\String_ && $item->key->value === (string) PHP_INT_MAX)) {
                    $appendWouldOverflow = true;
                }
                if ($item->unpack || $item->byRef || ($item->key !== null && ! $item->key instanceof Node\Scalar\String_ && ! $item->key instanceof Node\Scalar\Int_) || ! self::pure($item->value)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    private static function guard(string $name): Node\Expr
    {
        return new Node\Expr\AssignOp\Coalesce(new Node\Expr\StaticPropertyFetch(new Node\Name\FullyQualified('Elide\\Generated\\HelperGuards'), $name),
            new Node\Expr\StaticCall(new Node\Name\FullyQualified('Elide\\Runtime\\FunctionPlan'), 'accepts', [new Node\Arg(new Node\Scalar\String_($name)),
                new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified('Elide\\Generated\\HelperGuards'), strtoupper($name)))]));
    }

    public static function generate(array $definitions): string
    {
        ksort($definitions);
        $php = "<?php\nnamespace Elide\\Generated;\nfinal class HelperGuards {\n";
        foreach ($definitions as $name => $definition) {
            $php .= 'public static ?bool $'.$name.' = null; public const '.strtoupper($name).' = '.var_export($definition, true).";\n";
        }

        return $php."}\n";
    }
}
