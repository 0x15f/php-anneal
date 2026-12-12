<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use Elide\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

final class MacroCompiler
{
    public array $diagnostics = [];

    public array $recipes = [];

    public function discover(array $files, array $classes, bool $enabled): void
    {
        $finder = new NodeFinder;
        $printer = new Standard;
        foreach ($files as $file => $nodes) {
            foreach ($finder->findInstanceOf($nodes, Node\Expr\StaticCall::class) as $call) {
                if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier
                    || $call->name->toString() !== 'macro' || ! CallSyntax::ordinary($call) || count($call->args) !== 2
                    || $call->args[0]->name !== null || $call->args[1]->name !== null || $call->args[0]->unpack || $call->args[1]->unpack
                    || ! $call->args[0]->value instanceof Node\Scalar\String_
                    || ! $call->args[1]->value instanceof Node\Expr\Closure) {
                    continue;
                }
                $class = $call->class->toString();
                $name = $call->args[0]->value->value;
                $closure = $call->args[1]->value;
                if (! isset($classes[$class])) {
                    continue;
                }
                try {
                    if (! $enabled) {
                        throw new \LogicException('Requires the macros.static source-method contract.');
                    }
                    if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) || $closure->static || $closure->byRef || $closure->uses !== [] || $closure->attrGroups !== []) {
                        throw new \LogicException('Macro requires a non-static, capture-free closure with an ordinary method name.');
                    }
                    $reflection = new \ReflectionClass($class);
                    if (! StableClass::supports($reflection)) {
                        throw new \LogicException('Conditional macro classes or ancestors retain dynamic dispatch.');
                    }
                    $trait = new \ReflectionClass('Illuminate\\Support\\Traits\\Macroable');
                    foreach (['__call', 'macro', 'hasMacro'] as $method) {
                        if ($reflection->getMethod($method)->getFileName() !== $trait->getFileName()) {
                            throw new \LogicException('Only stock Macroable instance dispatch is specialized.');
                        }
                    }
                    if ($reflection->hasMethod($name)) {
                        throw new \LogicException('Declared methods keep precedence over macros.');
                    }
                    foreach ($reflection->getMethods() as $method) {
                        if (str_starts_with($method->getName(), '__elide_')) {
                            throw new \LogicException('Reserved generated-method prefix is already in use.');
                        }
                    }
                    $unsafe = $finder->findFirst($closure->stmts, static fn (Node $n) => $n instanceof Node\Stmt\Static_ || $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassLike
                        || ($n instanceof Node\Scalar\MagicConst && ! $n instanceof Node\Scalar\MagicConst\File
                            && ! $n instanceof Node\Scalar\MagicConst\Dir && ! $n instanceof Node\Scalar\MagicConst\Line)
                        || ($n instanceof Node\Expr\FuncCall && (! $n->name instanceof Node\Name\FullyQualified))
                        || ($n instanceof Node\Name && in_array($n->toString(), ['self', 'parent', 'static'], true)));
                    if ($unsafe !== null) {
                        throw new \LogicException('Macro lexical/static behavior requires the original closure.');
                    }
                    foreach ($closure->params as $parameter) {
                        if ($parameter->byRef || $parameter->attrGroups !== []
                            || ($parameter->type instanceof Node\Name && ! $parameter->type instanceof Node\Name\FullyQualified)
                            || ($parameter->default !== null && ! $parameter->default instanceof Node\Scalar && ! $parameter->default instanceof Node\Expr\ConstFetch)) {
                            throw new \LogicException('Macro parameter metadata requires runtime closure semantics.');
                        }
                        if ($parameter->default instanceof Node\Expr\ConstFetch
                            && ! $parameter->default->name instanceof Node\Name\FullyQualified
                            && ! in_array(strtolower($parameter->default->name->toString()), ['null', 'true', 'false'], true)) {
                            throw new \LogicException('Lexical constant defaults remain in the original closure.');
                        }
                    }
                    if ($finder->findFirst([...$closure->params, ...($closure->returnType === null ? [] : [$closure->returnType])],
                        static fn (Node $n) => $n instanceof Node\Name && in_array($n->toString(), ['self', 'parent', 'static'], true)) !== null) {
                        throw new \LogicException('Relative closure signature types require the original scope.');
                    }
                    $id = substr(hash('sha256', $class.'::'.$name.'@'.$file.':'.$call->getStartLine().$printer->prettyPrintExpr($closure)), 0, 24);
                    Metadata::useClass($reflection);
                    $this->recipes[$class][$name][$id] = ['closure' => $closure, 'file' => $file, 'line' => $call->getStartLine(), 'strict' => Syntax::strictTypes($nodes),
                        'bodyTrait' => Syntax::strictTypes($nodes) !== Syntax::strictTypes($reflection->getFileName()) ? 'Elide\\Generated\\MacroBodies\\Recipe_'.$id : null];
                    $call->setAttribute('elideMacro', ['class' => $class, 'name' => $name, 'id' => $id]);
                    $this->diagnostics[] = new Diagnostic('macros', 'compiled', $class.'::'.$name,
                        'Capture-free macro recipe compiled; current closure identity guards replacement and flush.', $file, $call->getStartLine());
                } catch (\ReflectionException|\LogicException $error) {
                    $this->diagnostics[] = new Diagnostic('macros', 'fallback', $class.'::'.$name, $error->getMessage(), $file, $call->getStartLine());
                }
            }
        }
    }
}
