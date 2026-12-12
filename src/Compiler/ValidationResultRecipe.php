<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;
use ReflectionFunction;

/** Pure array reads only; native exclusion, writes and placeholder handling remain live. */
final class ValidationResultRecipe
{
    public static function supported(): bool
    {
        if (! class_exists('Illuminate\\Validation\\Validator') || ! class_exists('Illuminate\\Support\\Arr') || ! function_exists('data_get')) {
            return false;
        }
        $validator = new ReflectionClass('Illuminate\\Validation\\Validator');
        if (! ValidationState::plain($validator)) {
            return false;
        }
        foreach ([
            'validated' => '8d26006019d88ce5fbf1b5ad0c827f849126a2c6f273cb88ba30ebd98a8efcd6',
            'getData' => '0625404bb6873e94f0a963501cb8b648be42959e58ae57b18b0f11a64d4b86d7',
            'getRules' => '59236cc4293a4e6d3656a96609c7737eba9cbe2e7c8c5b6c00bd81c955e2df64',
        ] as $method => $digest) {
            if (! $validator->hasMethod($method) || ! NativeExecutionPolicy::method($validator->getMethod($method)) || ($file = $validator->getMethod($method)->getFileName()) === false || ! is_file($file)) {
                return false;
            }
            if (hash('sha256', (new Standard)->prettyPrint([NativeMethod::read('Illuminate\\Validation\\Validator', $method)])) !== $digest) {
                return false;
            }
        }
        $function = new ReflectionFunction('data_get');
        $file = $function->getFileName();
        if ($file === false || ! is_file($file)) {
            return false;
        }
        if (hash_file('sha256', $file) !== '03b76367adf5a10ede8753f5c97d1cc0e18a0b046f43866b3e91df2e4517285c') {
            return false;
        }
        $arr = new ReflectionClass('Illuminate\\Support\\Arr');
        $arrFile = $arr->getFileName();
        if ($arrFile === false || ! is_file($arrFile)) {
            return false;
        }
        if (hash_file('sha256', $arrFile) !== '9da6dc4a87f77d70a3cb5f341ff712954ef7490fb8b28a45504ac37e80e819ed') {
            return false;
        }
        Metadata::useFile($file);
        Metadata::useClass($arr);

        return true;
    }

    /** Replaces validated() as a whole; no additional generated method is needed. */
    public static function method(string $root): ClassMethod
    {
        $arr = new ReflectionClass('Illuminate\\Support\\Arr');
        $function = new ReflectionFunction('data_get');
        $file = $function->getFileName();
        if ($file === false || ! is_file($file)) {
            throw new \LogicException('Validated result recipe requires a supported SDK source.');
        }
        $identity = str_starts_with($file, $root.'/') ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file];
        $identity += ['start' => $function->getStartLine(), 'end' => $function->getEndLine()];
        $guard = '\\class_exists(\\Illuminate\\Support\\Arr::class, false) && ($__elide_sdk ??= (\\Elide\\Runtime\\DefinitionPlan::accepts(\\Illuminate\\Support\\Arr::class, '.var_export(Definition::of($arr, $root), true).') && \\Elide\\Runtime\\FunctionPlan::accepts(\'data_get\', '.var_export($identity, true).')))';
        $method = NativeMethod::read('Illuminate\\Validation\\Validator', 'validated');
        $source = (new Standard)->prettyPrint([$method]);
        $source = str_replace('$parentKeys = $this->excludeUnvalidatedArrayKeys ? $this->parentRuleKeys() : [];', str_replace('__GUARD__', $guard, <<<'SOURCE'
$parentKeys = $this->excludeUnvalidatedArrayKeys ? $this->parentRuleKeys() : [];
static $__elide_sdk;
$__elide_arrays = \get_class($this) === self::class && isset($this->data) && \is_array($this->data) && __GUARD__;
if ($__elide_arrays) {
    foreach (['Illuminate\\Validation\\data_get', 'Illuminate\\Validation\\in_array', 'Illuminate\\Support\\is_array', 'Illuminate\\Support\\is_float', 'Illuminate\\Support\\array_key_exists', 'Illuminate\\Support\\is_null', 'Illuminate\\Support\\explode', 'Illuminate\\Support\\count', 'Illuminate\\Support\\array_shift'] as $__elide_helper) {
        if (\function_exists($__elide_helper)) { $__elide_arrays = false; break; }
    }
}
SOURCE), $source);
        $method = GeneratedSyntax::method($source);
        foreach ($method->stmts as $index => $statement) {
            if (! $statement instanceof Node\Stmt\Foreach_ || ! $statement->expr instanceof Node\Expr\MethodCall || ! $statement->expr->name instanceof Node\Identifier || $statement->expr->name->toString() !== 'getRules') {
                continue;
            }
            $replacement = GeneratedSyntax::method(<<<'SOURCE'
public function validated()
{
    static $__elide_paths = [];
    foreach ($this->getRules() as $key => $rules) {
        $__elide_segments = null;
        if ($__elide_arrays) {
            $__elide_segments = $__elide_paths[$key] ?? null;
            if ($__elide_segments === null && \strlen((string) $key) <= 256 && \strpbrk((string) $key, '*\\{') === false) {
                $__elide_segments = \explode('.', (string) $key);
                if (\count($__elide_paths) < 128) { $__elide_paths[$key] = $__elide_segments; }
            }
        }
        if ($__elide_segments !== null) {
            $value = $this->data;
            foreach ($__elide_segments as $__elide_segment) {
                if (!\is_array($value)) {
                    $value = data_get($this->getData(), $key, $missingValue);
                    $__elide_arrays = false;
                    $__elide_segments = null;
                    break;
                }
                if (!\array_key_exists($__elide_segment, $value)) {
                    $value = data_get($this->getData(), $key, $missingValue);
                    $__elide_arrays = false;
                    $__elide_segments = null;
                    break;
                }
                $value = $value[$__elide_segment];
            }
        } else {
            $value = data_get($this->getData(), $key, $missingValue);
            $__elide_arrays = false;
        }
        if ($this->excludeUnvalidatedArrayKeys && (in_array('array', $rules) || in_array('list', $rules)) && $value !== null && isset($parentKeys[$key])) {
            continue;
        }
        if ($value !== $missingValue) {
            if ($__elide_segments !== null) {
                $__elide_target = &$results;
                $__elide_last = \count($__elide_segments) - 1;
                foreach ($__elide_segments as $__elide_index => $__elide_segment) {
                    if ($__elide_index === $__elide_last) { $__elide_target[$__elide_segment] = $value; break; }
                    if (!isset($__elide_target[$__elide_segment]) || !\is_array($__elide_target[$__elide_segment])) { $__elide_target[$__elide_segment] = []; }
                    $__elide_target = &$__elide_target[$__elide_segment];
                }
                unset($__elide_target);
            } else {
                \Illuminate\Support\Arr::set($results, $key, $value);
            }
        }
    }
}
SOURCE);
            array_splice($method->stmts, $index, 1, $replacement->stmts);

            return $method;
        }
        throw new \LogicException('Validated path metadata requires the supported result loop.');
    }
}
