<?php

declare(strict_types=1);

namespace Anneal\Runtime;

final class FunctionPlan
{
    /** PHP function definitions cannot be replaced after declaration; cache only their identity. */
    public static function accepts(string $name, array $expected): bool
    {
        if (! function_exists($name)) {
            return false;
        }
        $function = new \ReflectionFunction($name);
        $file = isset($expected['project']) ? constant('Anneal\\Generated\\PROJECT_ROOT').'/'.$expected['project'] : $expected['external'];

        return $function->getName() === $name && $function->getFileName() === $file
            && $function->getStartLine() === $expected['start'] && $function->getEndLine() === $expected['end'];
    }
}
