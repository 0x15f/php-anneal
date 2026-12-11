<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/** Specialize typed Eloquent parameters, retaining mutable macro/scope guards. */
final class EloquentPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public array $methods = [];

    private array $scopes = [];

    public function __construct(private readonly string $file) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\FunctionLike) {
            $types = [];
            foreach ($node->getParams() as $parameter) {
                if ($parameter->type instanceof Node\Name
                    && is_a($parameter->type->toString(), 'Illuminate\\Database\\Eloquent\\Builder', true)
                    && $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                    $types[$parameter->var->name] = true;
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
        if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable
            || ! is_string($node->var->name) || ! $node->name instanceof Node\Identifier
            || ! isset($this->scopes[array_key_last($this->scopes)][$node->var->name])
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
        $reflection = new \ReflectionMethod($query, $method);
        if (! $reflection->isPublic() || $reflection->isStatic() || $reflection->returnsReference()) {
            return null;
        }
        $passthru = (new \ReflectionClass($eloquent))->getDefaultProperties()['passthru'];
        $name = 'call_'.substr(hash('sha256', $method), 0, 16);
        $this->methods[$name] = ['method' => $method, 'passthru' => in_array(strtolower($method), $passthru, true)];
        $this->diagnostics[] = new Diagnostic('eloquent', 'compiled', $method,
            'Stock builder fast path with subclass, macro and named-scope fallback.', $this->file, $node->getStartLine());

        return new Node\Expr\StaticCall(new Node\Name\FullyQualified('Anneal\\Generated\\EloquentDispatch'), $name,
            [new Node\Arg($node->var), new Node\Arg($arguments)], $node->getAttributes());
    }

    public static function generate(array $methods): string
    {
        ksort($methods);
        $php = "<?php\n\nnamespace Anneal\\Generated;\n\nfinal class EloquentDispatch\n{\n";
        foreach ($methods as $name => $entry) {
            $method = $entry['method'];
            $literal = var_export($method, true);
            $php .= '    public static function '.$name.'($builder, array $args)'."\n    {\n".
                '        if (! is_object($builder) || $builder::class !== \\Illuminate\\Database\\Eloquent\\Builder::class'."\n".
                '            || $builder->hasMacro('.$literal.') || $builder::hasGlobalMacro('.$literal.') || $builder->hasNamedScope('.$literal.')) {'."\n".
                '            return $builder->'.$method.'(...$args);'."\n        }\n";
            if ($entry['passthru']) {
                $php .= '        return $builder->toBase()->'.$method.'(...$args);'."\n";
            } else {
                $php .= '        $builder->getQuery()->'.$method.'(...$args);'."\n".
                    '        return $builder;'."\n";
            }
            $php .= "    }\n";
        }

        return $php."}\n";
    }
}
