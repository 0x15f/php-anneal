<?php

declare(strict_types=1);

namespace Elide\Compiler;

use PhpParser\Node;

/** Bounded immutable string parsing, never middleware instances or request state. */
final class PipelineParseCache
{
    public static function specialize(Node\Stmt\Class_ $pipeline, array $pipelines, bool $stockHelpers): bool
    {
        $method = $pipeline->getMethod('parsePipeString');
        if (! $stockHelpers || $method === null || ! NativeMethod::matches($method, <<<'SOURCE'
protected function parsePipeString($pipe)
{
    [$name, $parameters] = array_pad(explode(':', $pipe, 2), 2, null);
    if (! is_null($parameters)) {
        $parameters = explode(',', $parameters);
    } else {
        $parameters = [];
    }
    return [$name, $parameters];
}
SOURCE)) {
            return false;
        }
        $arms = [];
        foreach (array_keys($pipelines) as $class) {
            if ((new \ReflectionClass($class))->getMethod('parsePipeString')->getDeclaringClass()->getName() !== 'Illuminate\\Pipeline\\Pipeline') {
                continue;
            }
            $key = var_export($class, true);
            $arms[] = $key.' => (\\Elide\\Generated\\PipelinePlans::$accepted['.$key.'] ??= \\Elide\\Runtime\\DefinitionPlan::accepts('.$key.', \\Elide\\Generated\\PipelinePlans::PIPELINES['.$key.']))';
        }
        if ($arms === []) {
            return false;
        }
        $replacement = GeneratedSyntax::method(str_replace('__GUARD__', 'match ($this::class) {'.implode(',', $arms).', default => false}', <<<'SOURCE'
protected function parsePipeString($pipe)
{
    static $__elideParses = [];
    $__elideCache = \is_string($pipe) && \strlen($pipe) <= 4096 && __GUARD__;
    if ($__elideCache && isset($__elideParses[$pipe])) {
        return $__elideParses[$pipe];
    }
    [$name, $parameters] = array_pad(explode(':', $pipe, 2), 2, null);
    if (! is_null($parameters)) {
        $parameters = explode(',', $parameters);
    } else {
        $parameters = [];
    }
    if ($__elideCache && \count($__elideParses) < 64) {
        return $__elideParses[$pipe] = [$name, $parameters];
    }
    return [$name, $parameters];
}
SOURCE));
        $method->stmts = $replacement->stmts;

        return true;
    }
}
