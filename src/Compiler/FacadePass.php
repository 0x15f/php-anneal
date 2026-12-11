<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/** Generate explicit methods without freezing mutable facade roots. */
final class FacadePass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public array $proxies = [];

    public function __construct(private readonly string $file) {}

    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof Node\Expr\StaticCall || ! $node->class instanceof Node\Name
            || ! $node->name instanceof Node\Identifier || $node->isFirstClassCallable()) {
            return null;
        }
        $class = $node->class->toString();
        $method = $node->name->toString();
        if (! is_subclass_of($class, 'Illuminate\\Support\\Facades\\Facade')) {
            return null;
        }
        if (! StableClass::supports(new \ReflectionClass($class))) {
            $this->diagnostics[] = new Diagnostic('facades', 'fallback', $class.'::'.$method,
                'Conditional facade declarations or ancestors retain their original dispatch.', $this->file, $node->getStartLine());

            return null;
        }
        if (method_exists($class, $method)) {
            $this->diagnostics[] = new Diagnostic('facades', 'unchanged', $class.'::'.$method,
                'Declared facade methods retain their original implementation.', $this->file, $node->getStartLine());

            return null;
        }
        if ((new \ReflectionMethod($class, '__callStatic'))->getDeclaringClass()->getName()
            !== 'Illuminate\\Support\\Facades\\Facade') {
            $this->diagnostics[] = new Diagnostic('facades', 'fallback', $class.'::'.$method,
                'Custom static dispatch is not replaced.', $this->file, $node->getStartLine());

            return null;
        }
        $proxy = 'F'.substr(hash('sha256', $class), 0, 20);
        Metadata::useClass(new \ReflectionClass($class));
        $this->proxies[$proxy]['class'] = $class;
        $this->proxies[$proxy]['methods'][$method] = true;
        $this->diagnostics[] = new Diagnostic('facades', 'compiled', $class.'::'.$method,
            'Concrete proxy replaces static magic; root, manager and argument semantics remain dynamic.', $this->file, $node->getStartLine());

        return new Node\Expr\StaticCall(new Node\Name\FullyQualified('Anneal\\Generated\\Facades\\'.$proxy),
            'call_'.substr(hash('sha256', $method), 0, 16), $node->args, $node->getAttributes());
    }

    public static function generate(array $proxies, bool $managers = false): string
    {
        ksort($proxies);
        $php = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Anneal\\Generated\\Facades;\n\n";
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
                        $php .= '        if ($root::class === \\Illuminate\\Database\\DatabaseManager::class && ! $root::hasMacro('.var_export($method, true).')) {'."\n".
                            '            return $root->connection()->'.$method.'(...$args);'."\n        }\n";
                    }
                    if (! method_exists('Illuminate\\Cache\\CacheManager', $method)) {
                        $php .= '        if ($root::class === \\Illuminate\\Cache\\CacheManager::class) {'."\n".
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
