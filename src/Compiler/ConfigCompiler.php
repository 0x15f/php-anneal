<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Definition;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use Anneal\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionClass;

/** Literal paths in the native repository frame, reading current values. */
final class ConfigCompiler
{
    public array $diagnostics = [];

    public function compile(array $sources, string $root, bool $stockHelpers = false): array
    {
        try {
            $keys = $this->keys($sources);
            if ($keys === []) {
                return ['files' => [], 'map' => []];
            }
            $arr = 'Illuminate\\Support\\Arr';
            $recipes = [
                'get' => 'public static function get($array, $key, $default = null) { if (! static::accessible($array)) { return value($default); } if (is_null($key)) { return $array; } if (static::exists($array, $key)) { return $array[$key]; } if (! str_contains($key, \'.\')) { return value($default); } foreach (explode(\'.\', $key) as $segment) { if (static::accessible($array) && static::exists($array, $segment)) { $array = $array[$segment]; } else { return value($default); } } return $array; }',
                'accessible' => 'public static function accessible($value) { return is_array($value) || $value instanceof \\ArrayAccess; }',
                'exists' => 'public static function exists($array, $key) { if ($array instanceof \\Illuminate\\Support\\Enumerable) { return $array->has($key); } if ($array instanceof \\ArrayAccess) { return $array->offsetExists($key); } if (is_float($key) || is_null($key)) { $key = (string) $key; } return array_key_exists($key, $array); }',
            ];
            foreach ($recipes as $name => $source) {
                $variants = [$source];
                if ($name === 'exists') {
                    $variants[] = str_replace('is_float($key) || is_null($key)', 'is_float($key)', $source);
                }
                if (! NativeMethod::matches(NativeMethod::read($arr, $name), ...$variants)) {
                    throw new LogicException('Unsupported literal configuration protocol: Arr::'.$name);
                }
            }
            $reflection = new ReflectionClass($arr);
            if (! StableClass::supports($reflection)) {
                throw new LogicException('Configuration array helpers require stable declarations.');
            }
            $helpers = ['is_array', 'is_null', 'is_float', 'array_key_exists', 'str_contains', 'explode'];
            foreach ($helpers as $helper) {
                if (function_exists('Illuminate\\Support\\'.$helper)) {
                    throw new LogicException('Literal configuration requires stock array-helper namespaces.');
                }
            }
            $repository = 'Illuminate\\Config\\Repository';
            if (! NativeMethod::matches(NativeMethod::read($repository, 'get'), 'public function get($key, $default = null) { if (is_array($key)) { return $this->getMany($key); } return \\Illuminate\\Support\\Arr::get($this->items, $key, $default); }')) {
                throw new LogicException('Unsupported configuration repository getter.');
            }
            $framework = new FrameworkClass($repository, $root, 'framework/ConfigRepository.php', $stockHelpers);
            $get = $framework->declaration->getMethod('get');
            if ($get === null || $get->stmts === null || count($get->stmts) !== 2) {
                throw new LogicException('Configuration getter source is ambiguous.');
            }
            $arms = [];
            $dispatch = [];
            $fallback = '\\Illuminate\\Support\\Arr::get($this->items, $key, $default)';
            foreach ($keys as $number => $key) {
                $dispatch[$key] = $number;
                $path = '$this->items';
                $tests = [];
                $segments = explode('.', $key);
                foreach ($segments as $position => $segment) {
                    $literal = var_export($segment, true);
                    $tests[] = $position === count($segments) - 1
                        ? '\\array_key_exists('.$literal.', '.$path.')'
                        : 'isset('.$path.'['.$literal.']) && \\is_array('.$path.'['.$literal.'])';
                    $path .= '['.$literal.']';
                }
                $whole = var_export($key, true);
                $arms[] = $number.' => \\array_key_exists('.$whole.', $this->items) ? $this->items['.$whole.'] : ('.implode(' && ', $tests).' ? '.$path.' : '.$fallback.')';
                $this->diagnostics[] = new Diagnostic('config', 'compiled', $key, 'Literal array path in the native repository frame; current values, dotted-key precedence, defaults and object-backed paths remain live.');
            }
            $guard = '\\is_string($key) && ($__annealConfigKey = \\Anneal\\Generated\\ConfigPlans::KEYS[$key] ?? null) !== null';
            $guard .= ' && (\\Anneal\\Generated\\ConfigPlans::$accepted[$this::class] ?? (\\class_exists(\\Illuminate\\Support\\Arr::class, false) ? (\\Anneal\\Generated\\ConfigPlans::$accepted[$this::class] = \\Anneal\\Runtime\\ConfigStorage::accepts($this, \\Anneal\\Generated\\ConfigPlans::ARR)) : false))';
            $guard .= ' && isset($this->items) && \\is_array($this->items)';
            if (! $stockHelpers) {
                foreach ($helpers as $helper) {
                    $guard .= ' && ! \\function_exists('.var_export('Illuminate\\Support\\'.$helper, true).')';
                }
            }
            $fast = GeneratedSyntax::method('public function literal() { if ('.$guard.') { return match ($__annealConfigKey) {'.implode(', ', $arms).'}; } }')->stmts;
            $get->stmts = [$get->stmts[0], ...$fast, $get->stmts[1]];
            Metadata::useClass($reflection);
            Metadata::useClass(new ReflectionClass($repository));
            $result = $framework->generate();
            $result['files']['ConfigPlans.php'] = '<?php namespace Anneal\\Generated; final class ConfigPlans { public static array $accepted = []; public const KEYS = '.var_export($dispatch, true).'; public const ARR = '.var_export(Definition::of($reflection, $root), true)."; }\n";

            return $result;
        } catch (LogicException|\ReflectionException $error) {
            $this->diagnostics = [new Diagnostic('config', 'fallback', 'get', $error->getMessage())];

            return ['files' => [], 'map' => []];
        }
    }

    private function keys(array $sources): array
    {
        foreach (['Illuminate\\Database\\DatabaseManager', 'Illuminate\\Cache\\CacheManager'] as $class) {
            if (class_exists($class)) {
                $reflection = new ReflectionClass($class);
                $sources[] = Syntax::file($reflection->getFileName());
                Metadata::useClass($reflection);
            }
        }
        $keys = [];
        foreach ($sources as $nodes) {
            foreach ((new NodeFinder)->find($nodes, static fn (Node $node) => $node instanceof Node\Expr\ArrayDimFetch || $node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall) as $node) {
                $candidate = null;
                if ($node instanceof Node\Expr\ArrayDimFetch && $node->var instanceof Node\Expr\ArrayDimFetch && $node->var->dim instanceof Node\Scalar\String_ && $node->var->dim->value === 'config') {
                    $candidate = $node->dim;
                } elseif (($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && strtolower($node->name->getLast()) === 'config')
                    || ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->class->toString() === 'Illuminate\\Support\\Facades\\Config')
                    || ($node instanceof Node\Expr\MethodCall && (($node->var instanceof Node\Expr\FuncCall && $node->var->name instanceof Node\Name && strtolower($node->var->name->getLast()) === 'config')
                        || ($node->var instanceof Node\Expr\ArrayDimFetch && $node->var->dim instanceof Node\Scalar\String_ && $node->var->dim->value === 'config')))) {
                    foreach ($node->args as $position => $argument) {
                        if ($argument instanceof Node\Arg && ! $argument->unpack && (($argument->name?->toString() === 'key') || ($position === 0 && $argument->name === null))) {
                            $candidate = $argument->value;
                        }
                    }
                }
                if ($candidate instanceof Node\Scalar\String_) {
                    $keys['key:'.$candidate->value] = $candidate->value;
                }
            }
        }
        $keys = array_values($keys);
        sort($keys, SORT_STRING);

        return $keys;
    }
}
