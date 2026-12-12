<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

final class MacroPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public function __construct(private readonly array $recipes, private readonly string $file) {}

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Node\Stmt\Class_ && isset($node->namespacedName)) {
            $class = $node->namespacedName->toString();
            foreach ($this->recipes[$class] ?? [] as $name => $recipes) {
                $node->setAttribute('elideStructural', true);
                $key = self::key($class, $name);
                $node->stmts[] = new Node\Stmt\ClassMethod('__elide_macro_'.$key, [
                    'flags' => Node\Stmt\Class_::MODIFIER_PUBLIC | Node\Stmt\Class_::MODIFIER_STATIC,
                    'stmts' => [new Node\Stmt\Return_(new Node\Expr\BinaryOp\Coalesce(
                        new Node\Expr\ArrayDimFetch(new Node\Expr\StaticPropertyFetch(new Node\Name('static'), 'macros'), new Node\Scalar\String_($name)),
                        new Node\Expr\ConstFetch(new Node\Name('null')),
                    ))],
                ]);
                foreach ($recipes as $id => $recipe) {
                    $node->stmts[] = $recipe['bodyTrait'] === null
                        ? self::bodyMethod($id, $recipe)
                        : new Node\Stmt\TraitUse([new Node\Name\FullyQualified($recipe['bodyTrait'])]);
                }
            }

            return $node;
        }
        if ($node instanceof Node\Expr\StaticCall && CallSyntax::ordinary($node) && ($recipe = $node->getAttribute('elideMacro')) !== null) {
            if ($node->getAttribute('elideReferenceSensitive', false)) {
                $this->diagnostics[] = new Diagnostic('macros', 'fallback', $recipe['class'].'::macro',
                    'Reference-sensitive registration retains its original static call syntax.', $this->file, $node->getStartLine());

                return null;
            }
            $call = new Node\Expr\StaticCall(new Node\Name\FullyQualified('Elide\\Runtime\\MacroRegistry'), 'register', [
                new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($recipe['class']), 'class')),
                new Node\Arg(new Node\Scalar\String_($recipe['name'])), $node->args[1], new Node\Arg(new Node\Scalar\String_($recipe['id'])),
            ], $node->getAttributes());

            return new Node\Expr\Ternary(
                GuardedCall::definition($recipe['class'], 'Elide\\Generated\\MacroDispatch', self::definitionKey($recipe['class']), false),
                $call, $node, $node->getAttributes(),
            );
        }
        if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable
            || ! is_string($node->var->name) || ! $node->name instanceof Node\Identifier || ! CallSyntax::ordinary($node)
            || $node->getAttribute('elideFallback', false)) {
            return null;
        }
        $name = $node->name->toString();
        $classes = array_values(array_filter($node->var->getAttribute('elideReceivers', []), fn ($class) => isset($this->recipes[$class][$name])));
        if ($classes === []) {
            return null;
        }
        if ($node->getAttribute('elideReferenceSensitive', false)) {
            $this->diagnostics[] = new Diagnostic('macros', 'fallback', $name,
                'Reference-sensitive expression retains its original call syntax.', $this->file, $node->getStartLine());

            return null;
        }
        $arguments = Arguments::pack($node->args);
        if ($arguments === null) {
            return null;
        }
        $paths = [];
        foreach ($classes as $class) {
            $this->diagnostics[] = new Diagnostic('macros', 'compiled', $class.'::'.$name,
                'Receiver candidate uses compiled macro body with exact-class, definition-identity and current-registration guards.', $this->file, $node->getStartLine());
            $paths[] = ['class' => $class, 'guard' => GuardedCall::definition($class, 'Elide\\Generated\\MacroDispatch', self::definitionKey($class)), 'call' => new Node\Expr\StaticCall(new Node\Name\FullyQualified('Elide\\Generated\\MacroDispatch'),
                'call_'.self::key($class, $name), [new Node\Arg($node->var), new Node\Arg($arguments)], $node->getAttributes())];
        }

        return GuardedCall::wrap($node, $paths);
    }

    private static function bodyMethod(string $id, array $recipe): Node\Stmt\ClassMethod
    {
        $copy = (new NodeTraverser(new CloningVisitor))->traverse([$recipe['closure']])[0];
        $copy = (new NodeTraverser(new SourceLocationPass($recipe['file'])))->traverse([$copy])[0];
        if (! $copy instanceof Node\Expr\Closure) {
            throw new \UnexpectedValueException('Compiler lost the macro closure while cloning its recipe.');
        }

        return new Node\Stmt\ClassMethod('__elide_body_'.$id, [
            'flags' => Node\Stmt\Class_::MODIFIER_PUBLIC,
            'params' => $copy->params, 'returnType' => $copy->returnType, 'stmts' => $copy->stmts,
        ]);
    }

    /** Pure traits preserve the recipe file's scalar-call and return coercion mode. */
    public static function bodies(array $classes): array
    {
        $files = $map = [];
        $printer = new Standard;
        foreach ($classes as $methods) {
            foreach ($methods as $recipes) {
                foreach ($recipes as $id => $recipe) {
                    if ($recipe['bodyTrait'] === null) {
                        continue;
                    }
                    $path = 'MacroBodies/'.$id.'.php';
                    $trait = new Node\Stmt\Trait_('Recipe_'.$id, ['stmts' => [self::bodyMethod($id, $recipe)]]);
                    $files[$path] = $printer->prettyPrintFile([
                        new Node\Stmt\Declare_([new Node\DeclareItem('strict_types', new Node\Scalar\Int_((int) $recipe['strict']))]),
                        new Node\Stmt\Namespace_(new Node\Name('Elide\\Generated\\MacroBodies'), [$trait]),
                    ])."\n";
                    $map[$recipe['bodyTrait']] = $path;
                }
            }
        }
        ksort($files);
        ksort($map);

        return ['files' => $files, 'map' => $map];
    }

    public static function key(string $class, string $name): string
    {
        return substr(hash('sha256', $class.'::'.$name), 0, 20);
    }

    private static function definitionKey(string $class): string
    {
        return 'DEFINITION_'.substr(hash('sha256', $class), 0, 20);
    }

    public static function generate(array $classes, ?string $root = null): string
    {
        ksort($classes);
        $php = "<?php\n\nnamespace Elide\\Generated;\n\nfinal class MacroDispatch\n{\n";
        foreach ($classes as $class => $methods) {
            $php .= '    public static ?bool $'.strtolower(self::definitionKey($class))." = null;\n";
            $php .= '    public const '.self::definitionKey($class).' = '.var_export(Definition::of(new \ReflectionClass($class), $root), true).";\n";
            ksort($methods);
            foreach ($methods as $name => $recipes) {
                $key = self::key($class, $name);
                ksort($recipes);
                $php .= '    public static function call_'.$key.'($receiver, array $args)'."\n    {\n".
                    '        if (is_object($receiver) && $receiver::class === \\'.$class.'::class && method_exists($receiver, \'__elide_macro_'.$key.'\')) {'."\n".
                    '            $macro = $receiver::__elide_macro_'.$key.'();'."\n".
                    '            switch (\\Elide\\Runtime\\MacroRegistry::recipe($macro)) {'."\n";
                foreach ($recipes as $id => $_) {
                    $php .= '                case '.var_export($id, true).': return $receiver->__elide_body_'.$id.'(...$args);'."\n";
                }
                $php .= "            }\n        }\n".'        return $receiver->'.$name.'(...$args);'."\n    }\n";
            }
        }

        return $php."}\n";
    }
}
