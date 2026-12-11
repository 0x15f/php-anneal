<?php

declare(strict_types=1);

namespace Anneal\Benchmarks;

/** Historical proxy control; production lowering uses the SDK facade frame. */
final class FacadeProxy
{
    public static function generate(array $proxies, bool $managers = false): string
    {
        ksort($proxies);
        $php = "<?php\n\nnamespace Anneal\\Generated\\Facades;\n\n";
        foreach ($proxies as $name => $proxy) {
            $methods = array_keys($proxy['methods']);
            sort($methods);
            $php .= 'final class '.$name."\n{\n";
            foreach ($methods as $method) {
                // Evaluate arguments before resolving the root, exactly as the
                // original static call does. Variadics preserve named arguments.
                $php .= '    public static function call_'.substr(hash('sha256', $method), 0, 16).'(...$args)'."\n    {\n".
                    '        $root = \\'.$proxy['class'].'::getFacadeRoot();'."\n".
                    '        if (! $root) { throw new \\RuntimeException(\'A facade root has not been set.\'); }'."\n";
                if ($managers) {
                    if (! method_exists('Illuminate\\Database\\DatabaseManager', $method)) {
                        $php .= '        if (\\is_object($root) && $root::class === \\Illuminate\\Database\\DatabaseManager::class) {'."\n".
                            '            if ($root::hasMacro('.var_export($method, true).')) { return $root->macroCall('.var_export($method, true).', $args); }'."\n".
                            '            return $root->connection()->'.$method.'(...$args);'."\n        }\n";
                    }
                    if (! method_exists('Illuminate\\Cache\\CacheManager', $method)) {
                        $php .= '        if (\\is_object($root) && $root::class === \\Illuminate\\Cache\\CacheManager::class) {'."\n".
                            '            return $root->store()->'.$method.'(...$args);'."\n        }\n";
                    }
                }
                $php .= '        return $root->'.$method.'(...$args);'."\n    }\n";
            }
            $php .= "}\n\n";
        }

        return $php;
    }
}
