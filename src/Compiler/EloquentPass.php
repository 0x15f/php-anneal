<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Definition;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

/** Specialize receiver candidates with the installed framework dispatch body. */
final class EloquentPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public array $methods = [];

    public function __construct(private readonly string $file) {}

    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable
            || ! is_string($node->var->name) || ! $node->name instanceof Node\Identifier
            || $node->getAttribute('annealFallback', false)
            || ! array_filter($node->var->getAttribute('annealReceivers', []), static fn ($type) => is_a($type, 'Illuminate\\Database\\Eloquent\\Builder', true))
            || $node->isFirstClassCallable()) {
            return null;
        }
        $method = $node->name->toString();
        $arguments = Arguments::pack($node->args);
        if ($arguments === null) {
            return null;
        }
        $eloquent = 'Illuminate\\Database\\Eloquent\\Builder';
        $query = 'Illuminate\\Database\\Query\\Builder';
        if (method_exists($eloquent, $method) || ! method_exists($query, $method)) {
            return null;
        }
        if ($node->getAttribute('annealReferenceSensitive', false)) {
            $this->diagnostics[] = new Diagnostic('eloquent', 'fallback', $method,
                'Reference-sensitive expression retains its original call syntax.', $this->file, $node->getStartLine());

            return null;
        }
        $reflection = new \ReflectionMethod($query, $method);
        if (! $reflection->isPublic() || $reflection->isStatic() || $reflection->returnsReference()) {
            return null;
        }
        try {
            $recipe = EloquentRecipe::make($method);
        } catch (\LogicException|\ReflectionException $error) {
            $this->diagnostics[] = new Diagnostic('eloquent', 'fallback', $method, $error->getMessage(), $this->file, $node->getStartLine());

            return null;
        }
        $name = 'call_'.substr(hash('sha256', $method), 0, 16);
        $this->methods[$name] = $recipe;
        $this->diagnostics[] = new Diagnostic('eloquent', 'compiled', $method,
            'Installed dispatch body specialized for this method; subclasses and substituted definitions retain their original lexical call.', $this->file, $node->getStartLine());

        return GuardedCall::wrap($node, [['class' => $eloquent, 'guard' => GuardedCall::definition($eloquent, 'Anneal\\Generated\\EloquentDispatch', 'DEFINITION'), 'call' => new Node\Expr\FuncCall(
            new Node\Expr\StaticPropertyFetch(new Node\Name\FullyQualified('Anneal\\Generated\\EloquentDispatch'), $name),
            [new Node\Arg($node->var), new Node\Arg($arguments)], $node->getAttributes(),
        )]]);
    }

    public static function generate(array $methods, ?string $root = null): string
    {
        ksort($methods);
        $strict = $methods !== [] && reset($methods)['strict'];
        $php = "<?php\n\n".($strict ? "declare(strict_types=1);\n\n" : '')."namespace Anneal\\Generated;\n\nfinal class EloquentDispatch\n{\n";
        if ($methods !== []) {
            $php .= "    public static ?bool \$definition = null;\n";
            $php .= '    public const DEFINITION = '.var_export(Definition::of(new \ReflectionClass('Illuminate\\Database\\Eloquent\\Builder'), $root), true).";\n";
        }
        foreach ($methods as $name => $_) {
            $php .= '    public static \\Closure $'.$name.';'."\n";
        }
        $php .= "}\n";
        $printer = new Standard;
        foreach ($methods as $name => $recipe) {
            $php .= "\nnamespace ".$recipe['namespace'].";\n\n";
            $php .= '\\Anneal\\Generated\\EloquentDispatch::$'.$name.' = \\Closure::bind('.
                $printer->prettyPrintExpr($recipe['closure']).', null, \\Illuminate\\Database\\Eloquent\\Builder::class);'."\n";
        }

        return $php;
    }
}
