<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;

final class MacroPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    private array $scopes = [];

    public function __construct(private readonly array $recipes, private readonly string $file) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\FunctionLike) {
            $types = [];
            foreach ($node->getParams() as $parameter) {
                if ($parameter->type instanceof Node\Name && isset($this->recipes[$parameter->type->toString()])
                    && $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                    $types[$parameter->var->name] = $parameter->type->toString();
                }
            }
            $this->scopes[] = $types;
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Node\FunctionLike) {
            array_pop($this->scopes);

            return null;
        }
        if ($node instanceof Node\Stmt\Class_ && isset($node->namespacedName)) {
            $class = $node->namespacedName->toString();
            foreach ($this->recipes[$class] ?? [] as $name => $recipes) {
                $key = self::key($class, $name);
                $node->stmts[] = new Node\Stmt\ClassMethod('__anneal_macro_'.$key, [
                    'flags' => Node\Stmt\Class_::MODIFIER_PUBLIC | Node\Stmt\Class_::MODIFIER_STATIC,
                    'stmts' => [new Node\Stmt\Return_(new Node\Expr\BinaryOp\Coalesce(
                        new Node\Expr\ArrayDimFetch(new Node\Expr\StaticPropertyFetch(new Node\Name('static'), 'macros'), new Node\Scalar\String_($name)),
                        new Node\Expr\ConstFetch(new Node\Name('null')),
                    ))],
                ]);
                foreach ($recipes as $id => $recipe) {
                    $copy = (new NodeTraverser(new CloningVisitor))->traverse([$recipe['closure']])[0];
                    $copy = (new NodeTraverser(new SourceLocationPass($recipe['file'])))->traverse([$copy])[0];
                    if (! $copy instanceof Node\Expr\Closure) {
                        throw new \UnexpectedValueException('Compiler lost the macro closure while cloning its recipe.');
                    }
                    $node->stmts[] = new Node\Stmt\ClassMethod('__anneal_body_'.$id, [
                        'flags' => Node\Stmt\Class_::MODIFIER_PUBLIC,
                        'params' => $copy->params, 'returnType' => $copy->returnType, 'stmts' => $copy->stmts,
                    ]);
                }
            }

            return $node;
        }
        if ($node instanceof Node\Expr\StaticCall && ($recipe = $node->getAttribute('annealMacro')) !== null) {
            return new Node\Expr\StaticCall(new Node\Name\FullyQualified('Anneal\\Runtime\\MacroRegistry'), 'register', [
                new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($recipe['class']), 'class')),
                new Node\Arg(new Node\Scalar\String_($recipe['name'])), $node->args[1], new Node\Arg(new Node\Scalar\String_($recipe['id'])),
            ], $node->getAttributes());
        }
        if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable
            || ! is_string($node->var->name) || ! $node->name instanceof Node\Identifier || $node->isFirstClassCallable()) {
            return null;
        }
        $class = $this->scopes[array_key_last($this->scopes)][$node->var->name] ?? null;
        $name = $node->name->toString();
        if ($class === null || ! isset($this->recipes[$class][$name])) {
            return null;
        }
        $arguments = Arguments::pack($node->args);
        if ($arguments === null) {
            return null;
        }
        $this->diagnostics[] = new Diagnostic('macros', 'compiled', $class.'::'.$name,
            'Typed call uses compiled macro body with current-registration and exact-class fallback.', $this->file, $node->getStartLine());

        return new Node\Expr\StaticCall(new Node\Name\FullyQualified('Anneal\\Generated\\MacroDispatch'),
            'call_'.self::key($class, $name), [new Node\Arg($node->var), new Node\Arg($arguments)], $node->getAttributes());
    }

    public static function key(string $class, string $name): string
    {
        return substr(hash('sha256', $class.'::'.$name), 0, 20);
    }

    public static function generate(array $classes): string
    {
        ksort($classes);
        $php = "<?php\n\nnamespace Anneal\\Generated;\n\nfinal class MacroDispatch\n{\n";
        foreach ($classes as $class => $methods) {
            ksort($methods);
            foreach ($methods as $name => $recipes) {
                $key = self::key($class, $name);
                ksort($recipes);
                $php .= '    public static function call_'.$key.'($receiver, array $args)'."\n    {\n".
                    '        if (is_object($receiver) && $receiver::class === \\'.$class.'::class && method_exists($receiver, \'__anneal_macro_'.$key.'\')) {'."\n".
                    '            $macro = $receiver::__anneal_macro_'.$key.'();'."\n".
                    '            switch (\\Anneal\\Runtime\\MacroRegistry::recipe($macro)) {'."\n";
                foreach ($recipes as $id => $_) {
                    $php .= '                case '.var_export($id, true).': return $receiver->__anneal_body_'.$id.'(...$args);'."\n";
                }
                $php .= "            }\n        }\n".'        return $receiver->'.$name.'(...$args);'."\n    }\n";
            }
        }

        return $php."}\n";
    }
}
