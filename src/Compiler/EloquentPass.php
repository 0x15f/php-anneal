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
        $table = class_exists('Illuminate\\Database\\Eloquent\\Builder')
            ? (new \ReflectionClass('Illuminate\\Database\\Eloquent\\Builder'))->getDefaultProperties()['passthru'] : [];
        $php .= '    private static ?\\Closure $state = null;'."\n".
            '    private static array $scopeTypes = [];'."\n".
            '    private static function stockState($builder): bool'."\n    {\n".
            '        self::$state ??= \\Closure::bind(static fn ($builder) => is_array($builder->localMacros)'."\n".
            '            && is_array(\\Illuminate\\Database\\Eloquent\\Builder::$macros) && $builder->passthru === '.var_export($table, true).','."\n".
            '            null, \\Illuminate\\Database\\Eloquent\\Builder::class);'."\n".
            '        return self::$state !== null && (self::$state)($builder);'."\n    }\n".
            '    private static function stockScopeCheck($model): bool'."\n    {\n".
            '        if (! $model instanceof \\Illuminate\\Database\\Eloquent\\Model) { return false; }'."\n".
            '        $class = $model::class;'."\n".
            '        if (! array_key_exists($class, self::$scopeTypes)) {'."\n".
            '            if (count(self::$scopeTypes) >= 256) { array_shift(self::$scopeTypes); }'."\n".
            '            self::$scopeTypes[$class] = (new \\ReflectionMethod($class, \'hasNamedScope\'))->getDeclaringClass()->getName() === \\Illuminate\\Database\\Eloquent\\Model::class;'."\n        }\n".
            '        return self::$scopeTypes[$class];'."\n    }\n";
        foreach ($methods as $name => $entry) {
            $method = $entry['method'];
            $literal = var_export($method, true);
            $php .= '    public static function '.$name.'($builder, array $args)'."\n    {\n".
                '        if (! is_object($builder) || $builder::class !== \\Illuminate\\Database\\Eloquent\\Builder::class'."\n".
                '            || ! self::stockState($builder) || ! self::stockScopeCheck($builder->getModel())'."\n".
                '            || $builder->hasMacro('.$literal.') || $builder::hasGlobalMacro('.$literal.') || $builder->hasNamedScope('.$literal.')) {'."\n".
                '            return $builder->'.$method.'(...$args);'."\n        }\n";
            if ($entry['passthru']) {
                $php .= '        return $builder->toBase()->'.$method.'(...$args);'."\n";
            } else {
                $php .= '        $query = $builder->getQuery();'."\n".
                    '        if (! is_object($query) || $query::class !== \\Illuminate\\Database\\Query\\Builder::class) { return $builder->'.$method.'(...$args); }'."\n".
                    '        $query->'.$method.'(...$args);'."\n".
                    '        return $builder;'."\n";
            }
            $php .= "    }\n";
        }

        return $php."}\n";
    }
}
