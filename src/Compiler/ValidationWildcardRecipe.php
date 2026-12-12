<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;
use ReflectionFunction;

/** Complete plain-array wildcard paths need neither null initialization nor regex flattening. */
final class ValidationWildcardRecipe
{
    private const SOURCES = [
        'Illuminate\\Support\\UndefinedValue' => '5b6596bcad7b172fa5408c81b37cf0f8f2660e439124e6347968f81b59d282bf',
        'Illuminate\\Validation\\ValidationRuleParser' => 'adc35ea5a1f9ac5f7738d8dd75948c715651b25d615ba8e6e0f4bcb558778ffe',
        'Illuminate\\Validation\\ValidationData' => '9d6340476cdf4e844382c7687cffc26ed1e3d6cdf17050736581083565f92a80',
        'Illuminate\\Support\\Arr' => '9da6dc4a87f77d70a3cb5f341ff712954ef7490fb8b28a45504ac37e80e819ed',
        'Illuminate\\Support\\Str' => '007c2964dcc5209ef24f85e58125237665dfc8cd92fb047d63b298288117ff62',
        'Illuminate\\Support\\Collection' => '0ec2569624f63c1693bb50a46a50a48263a2b8b92740d09355fd4e45090a840b',
        'Illuminate\\Support\\Traits\\EnumeratesValues' => '591e3ad2dc361d086d38ce362707919bbb0565a784f5234fe89bfc7855716e0b',
    ];

    public static function supported(): bool
    {
        if (! class_exists('Illuminate\\Validation\\Validator')) {
            return false;
        }
        $validator = new ReflectionClass('Illuminate\\Validation\\Validator');
        if (! ValidationState::plain($validator) || $validator->hasMethod('__get') || $validator->hasMethod('__isset') || $validator->hasMethod('__set') || ! $validator->hasMethod('addRules') || ! $validator->hasProperty('implicitAttributeKeys')) {
            return false;
        }
        if (! NativeExecutionPolicy::method($validator->getMethod('addRules')) || hash('sha256', (new Standard)->prettyPrint([NativeMethod::read($validator->getName(), 'addRules')])) !== '666aaed163af631298a6e9e384804b11db331fff6738770738aa60c10230163c') {
            return false;
        }
        if (! ValidationSetupRecipe::collectionSupported()) {
            return false;
        }
        foreach (self::SOURCES as $name => $hash) {
            if (! class_exists($name) && ! trait_exists($name)) {
                return false;
            }
            $class = new ReflectionClass($name);
            $file = $class->getFileName();
            if ($class->hasMethod('__destruct')) {
                return false;
            }
            if ($file === false || ! is_file($file) || hash_file('sha256', $file) !== $hash || ! ValidationState::plain($class)) {
                return false;
            }
            Metadata::useClass($class);
        }
        foreach (['head', 'data_set'] as $name) {
            if (! function_exists($name)) {
                return false;
            }
            $file = (new ReflectionFunction($name))->getFileName();
            if ($file === false || ! is_file($file) || hash_file('sha256', $file) !== '03b76367adf5a10ede8753f5c97d1cc0e18a0b046f43866b3e91df2e4517285c') {
                return false;
            }
            Metadata::useFile($file);
        }

        return true;
    }

    /** Prepend to native addRules(), then append helpers(). */
    public static function prefix(string $root): ClassMethod
    {
        $warm = $proofs = [];
        foreach (self::SOURCES as $class => $_) {
            $literal = var_export($class, true);
            $warm[] = (str_contains($class, '\\Traits\\') ? '\\trait_exists' : '\\class_exists').'('.$literal.', false)';
            $proofs[] = '\\Elide\\Runtime\\DefinitionPlan::accepts('.$literal.', '.var_export(Definition::of(new ReflectionClass($class), $root), true).')';
        }
        foreach (['head', 'data_set'] as $name) {
            $function = new ReflectionFunction($name);
            $file = $function->getFileName();
            if ($file === false) {
                throw new \LogicException('Wildcard helper source is missing.');
            }
            $identity = str_starts_with($file, $root.'/') ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file];
            $identity += ['start' => $function->getStartLine(), 'end' => $function->getEndLine()];
            $proofs[] = '\\Elide\\Runtime\\FunctionPlan::accepts('.var_export($name, true).', '.var_export($identity, true).')';
        }
        $guards = [];
        foreach ([
            'Illuminate\\Validation\\' => ['head', 'data_set', 'is_array', 'is_string', 'is_object', 'str_contains', 'str_ends_with', 'rtrim', 'explode', 'array_merge', 'array_merge_recursive', 'str_replace', 'preg_quote', 'preg_match', 'array_unique'],
            'Illuminate\\Support\\' => ['is_array', 'is_float', 'is_null', 'array_key_exists', 'str_contains', 'explode', 'count', 'array_shift', 'is_iterable', 'str_starts_with'],
            'Illuminate\\Support\\Traits\\' => ['is_null', 'is_scalar'],
        ] as $namespace => $names) {
            foreach ($names as $name) {
                $guards[] = var_export($namespace.$name, true);
            }
        }
        $sdk = implode(' && ', $warm).' && ($__elide_sdk ??= ('.implode(' && ', $proofs).'))';

        return GeneratedSyntax::method(str_replace(['__SDK__', '__HELPERS__'], [$sdk, implode(', ', $guards)], <<<'SOURCE'
public function addRules($rules)
{
    static $__elide_sdk;
    if (\get_class($this) === self::class && \is_array($rules) && isset($this->data, $this->rules, $this->implicitAttributes)
        && \is_array($this->data) && \is_array($this->rules) && \is_array($this->implicitAttributes)
        && \preg_last_error() === \PREG_NO_ERROR
        && (int) \ini_get('pcre.backtrack_limit') >= 100000 && (int) \ini_get('pcre.recursion_limit') >= 10000 && __SDK__) {
        $__elide_plain = true;
        foreach ([__HELPERS__] as $__elide_helper) {
            if (\function_exists($__elide_helper)) { $__elide_plain = false; break; }
        }
        if ($__elide_plain) {
            foreach ($rules as $__elide_attribute => $__elide_rule) {
                if (\ReflectionReference::fromArrayElement($rules, $__elide_attribute) !== null || !\is_string($__elide_rule) || !\is_string($__elide_attribute)
                    || !$this->__elide_plainWildcardAttribute($__elide_attribute)) { $__elide_plain = false; break; }
            }
        }
        if ($__elide_plain && $this->__elide_plainWildcardData($this->data)) {
            $__elide_expanded = $rules;
            $__elide_implicit = [];
            foreach ($rules as $__elide_attribute => $__elide_rule) {
                $__elide_values = \explode('|', $__elide_rule);
                if (!\str_contains($__elide_attribute, '*')) {
                    $__elide_expanded[$__elide_attribute] = $__elide_values;
                    continue;
                }
                $__elide_keys = [];
                if (!$this->__elide_wildcardKeys($this->data, \explode('.', $__elide_attribute), 0, '', $__elide_keys)) { $__elide_plain = false; break; }
                foreach ($__elide_keys as $__elide_key) {
                    $__elide_current = $__elide_expanded[$__elide_key] ?? [];
                    if (\is_string($__elide_current)) { $__elide_current = \explode('|', $__elide_current); }
                    $__elide_expanded[$__elide_key] = \array_merge($__elide_current, $__elide_values);
                    $__elide_implicit[$__elide_attribute][] = $__elide_key;
                }
                unset($__elide_expanded[$__elide_attribute]);
            }
            if ($__elide_plain) {
                foreach ($__elide_expanded as $__elide_key => $__elide_rule) {
                    if (isset($this->rules[$__elide_key]) && !\is_array($this->rules[$__elide_key])) { $__elide_plain = false; break; }
                }
            }
            if ($__elide_plain) {
                foreach ($__elide_expanded as $__elide_key => $__elide_rule) {
                    $this->rules[$__elide_key] = \array_merge($this->rules[$__elide_key] ?? [], $__elide_rule);
                }
                $this->implicitAttributes = \array_merge($this->implicitAttributes, $__elide_implicit);
                $this->implicitAttributeKeys = null;
                return;
            }
        }
    }
}
SOURCE));
    }

    /** @return list<ClassMethod> */
    public static function helpers(): array
    {
        return [GeneratedSyntax::method(<<<'SOURCE'
private function __elide_plainWildcardAttribute(string $attribute)
{
    if (\strlen($attribute) > 128) { return false; }
    $segments = \explode('.', $attribute);
    if (\count($segments) > 16) { return false; }
    foreach ($segments as $segment) {
        if ($segment !== '*' && ($segment === '' || \strspn($segment, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-') !== \strlen($segment))) { return false; }
    }
    return true;
}
SOURCE), GeneratedSyntax::method(<<<'SOURCE'
private function __elide_plainWildcardData(array $data, int $depth = 0)
{
    if ($depth >= 64) { return false; }
    foreach ($data as $key => $value) {
        // Native null initialization can write through even deeply shared refs.
        if ($key === '' || \strlen((string) $key) > 128 || \ReflectionReference::fromArrayElement($data, $key) !== null || \strpbrk((string) $key, '.*') !== false) { return false; }
        if (\is_array($value)) { if (!$this->__elide_plainWildcardData($value, $depth + 1)) { return false; } }
        elseif (!\is_scalar($value) && $value !== null) { return false; }
    }
    return true;
}
SOURCE), GeneratedSyntax::method(<<<'SOURCE'
private function __elide_wildcardKeys($data, array $segments, int $offset, string $prefix, array &$keys)
{
    if ($offset === \count($segments)) {
        if (\is_array($data)) { return false; }
        if (\strlen($prefix) > 256 || \is_int(\array_key_first([$prefix => true]))) { return false; }
        $keys[] = $prefix;
        return true;
    }
    if (!\is_array($data)) { return false; }
    $segment = $segments[$offset];
    if ($segment === '*') {
        foreach ($data as $key => $value) {
            if (!$this->__elide_wildcardKeys($value, $segments, $offset + 1, $prefix === '' ? (string) $key : $prefix.'.'.$key, $keys)) { return false; }
        }
        return true;
    }
    if (!\array_key_exists($segment, $data)) { return false; }
    return $this->__elide_wildcardKeys($data[$segment], $segments, $offset + 1, $prefix === '' ? $segment : $prefix.'.'.$segment, $keys);
}
SOURCE)];
    }
}
