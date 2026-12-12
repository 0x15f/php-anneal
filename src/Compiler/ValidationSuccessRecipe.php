<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Success-only native builtin protocol. Digests pin the public Laravel SDK bodies. */
final class ValidationSuccessRecipe
{
    private const METHODS = [
        'passes' => 'ca80dea54511714a58d14e5f10454e7ba62b5c8262ea92229bc1bc2fbcef26c9',
        'validateAttribute' => '64f9256f03f4504e4ab813f3ffb7fde52271ee86dff5d2d7bb84beb834f93656',
        'getValue' => '19d828af1ac71f1d6003e01d0276ae0e24358ddf3d693bd746bb17623fa89b73',
        'isValidatable' => '3e48dadaae25284adefac4152ad1ab5466a5c6a88a8f7fd025bbd00580d39ff6',
        'presentOrRuleIsImplicit' => '7f7456059b4b8758a62ce4882a2c94abe2994f96fc92e7b500e3618d5c90a3f9',
        'passesOptionalCheck' => 'f504cf274ea4ddfbe8f7009f4652214d8538764f6a4f5a534b90092722e8311e',
        'isNotNullIfMarkedAsNullable' => '6d2ee48179b84aa751f78dc6e41f799038baeb8cb0a0c9c161d7db90b791d515',
        'hasNotFailedPreviousRuleIfPresenceRule' => 'c71968ebbf0bab138d6ce4172ed811ab90c15d8804f2720a89cc3d2914b984aa',
        // Both exclusion layouts are empty under the runtime guard.
        'shouldBeExcluded' => ['e17f7405368ff482d8a791994d82f86701893a3f18b74275e9498c4192ca067b', '72a634c1a7a273df104149c48a393b41787935cd36f6516892ee54639056251d'],
        'shouldStopValidating' => '30f7384a617ebb68578c8a4a771967cf9c2de78573bede0804b7ba970fba7586',
        'validateRequired' => '37393c5b35a8e469db21090cb78b9a8a72cd8685579640cc8d813d726f6a5899',
        'validateString' => 'ffd4bad03062cea29595a66f785dd8b0e38add1a7fd5eedeffab1b51bf7947d1',
        'validateArray' => 'd6c7bbdd2cfb27d6e336cb5fe2aa78f1248d9bf3c8022c8d2347c8e84268a30d',
        'validateInteger' => 'f8aad7e67bff55caa8efffbf09a7382fa75f6042d294e44d79380bac17183b62',
        // Laravel 12 catches one MathException type; 13 catches both. Integer
        // operands here cannot throw, while all other operands use native code.
        'validateMin' => ['d2e0be03e1247c2434f115888254ce3c4ae9b0a0db74abc1b02fad0d1e7c150c', '2774f5e3e9436370f5da3c42a9e4ac6220babe8e76f45143d469e7123ddf37b9'],
        'validateMax' => ['95e6e941886250f42db3d56867ce2feeb012e294eb688ce89f093ebd00393c49', '2d1df561e569b359d0d0967fa291faa807fa1d3275e751cd802f2595f90d288c'],
        // 13 rejects extra whitespace in numeric strings. Those remain native;
        // integer values and nonnumeric string-size schemas are equivalent.
        'getSize' => ['76b926abcb11a0b7da8feb2a153d3a453797a609d7723d663f77c5a61b54c7f9', '597f6f2e08fd86cf3a1af2090d83ab8e0d819358d035df6f3ed64ec11e824057'],
        'ensureExponentWithinAllowedRange' => '23c097729b86ebfa18ada0203d9b7412463d3b08eca020ff6a4f75e37694b11e',
        'trim' => '48087677342df2a10e3de4186c09309e91021111c73ed6ec1a3b27eed4e064dd',
        'hasRule' => 'd19b77b3dc93149015ed6b3fdecbb5be774beaa2cc57a1e1d79eee757cdbc257',
        'getRule' => 'f9631d290664c11064eedd2dab3f75065fdcf92cb13e6ab4d35fdc28f5c313e5',
        'requireParameterCount' => '496a179cde03d5643c6dd75a63a0e0fc75e0a2900255a36dddec775d7dd8484f',
    ];

    public static function supported(): bool
    {
        $validator = new ReflectionClass('Illuminate\\Validation\\Validator');
        if (! ValidationState::plain($validator) || $validator->hasMethod('__get') || $validator->hasMethod('__isset') || $validator->hasMethod('__set')) {
            return false;
        }
        $dependent = $validator->getDefaultProperties()['dependentRules'] ?? null;
        if (! is_array($dependent) || array_intersect(['Required', 'String', 'Array', 'Integer', 'Min', 'Max'], $dependent) !== []) {
            return false;
        }
        foreach ([
            'Illuminate\\Support\\MessageBag' => ['9a665395eb4cffa7518d2a635df1ec6c86f7b4324bbf0cd425edda4d56314a77', 'deb494881d721f0ed61e1a3115d8dadf0ad13d64f9e8bf37eade1cac4fe63b42'],
            // ParameterizedRule additions affect objects, which never enter this path.
            'Illuminate\\Validation\\ValidationRuleParser' => ['adc35ea5a1f9ac5f7738d8dd75948c715651b25d615ba8e6e0f4bcb558778ffe', 'd4d5dc49796144e57da95fe08ebe9b6e76af1964538212cc96aab928a01b2df4'],
            // Both studly implementations agree on these plain lowercase ASCII rules.
            'Illuminate\\Support\\Str' => ['007c2964dcc5209ef24f85e58125237665dfc8cd92fb047d63b298288117ff62', '4c9bd077de3fa26d279cdfb71878d9b1a21fed2676c584be4018033f95d4364a'],
            'Illuminate\\Support\\Arr' => ['9da6dc4a87f77d70a3cb5f341ff712954ef7490fb8b28a45504ac37e80e819ed', 'f7bed29371936e33832d8ee6cc0f1cc31b44c33b22480a9db07446cf179b7a03'],
        ] as $class => $digests) {
            $reflection = new ReflectionClass($class);
            $file = $reflection->getFileName();
            if ($file === false || ! is_file($file) || ! in_array(hash_file('sha256', $file), $digests, true)
                || ($class === 'Illuminate\\Support\\MessageBag' && (! ValidationState::plain($reflection) || $reflection->hasMethod('__destruct') || $reflection->getTraitNames() !== [] || $reflection->getParentClass() !== false))) {
                return false;
            }
            Metadata::useClass($reflection);
        }
        $validator = new ReflectionClass('Illuminate\\Validation\\Validator');
        foreach (self::METHODS as $name => $digest) {
            if (! $validator->hasMethod($name) || ! NativeExecutionPolicy::method($validator->getMethod($name)) || ! in_array(hash('sha256', (new Standard)->prettyPrint([NativeMethod::read($validator->getName(), $name)])), (array) $digest, true)) {
                return false;
            }
        }
        if ($validator->hasMethod('isNumeric') && (! NativeExecutionPolicy::method($validator->getMethod('isNumeric')) || hash('sha256', (new Standard)->prettyPrint([NativeMethod::read($validator->getName(), 'isNumeric')])) !== 'f2b0d77dd618f7d467a9c965e68a3369687fde6b3c10cf99c7a9079909cfb108')) {
            return false;
        }

        return true;
    }

    public static function method(string $root): ClassMethod
    {
        $warm = $proofs = [];
        foreach (['Illuminate\\Support\\MessageBag', 'Illuminate\\Support\\Str', 'Illuminate\\Support\\Arr', 'Illuminate\\Validation\\ValidationRuleParser'] as $class) {
            $name = var_export($class, true);
            $warm[] = '\\class_exists('.$name.', false)';
            $proofs[] = '\\Elide\\Runtime\\DefinitionPlan::accepts('.$name.', '.var_export(Definition::of(new ReflectionClass($class), $root), true).')';
        }
        $guard = 'static $__elide_sdk; if (!('.implode(' && ', $warm).') || !($__elide_sdk ??= ('.implode(' && ', $proofs).'))) { return false; }';
        $helpers = [];
        foreach ([
            'Illuminate\\Validation\\Concerns\\' => ['is_numeric', 'is_array', 'count', 'mb_strlen', 'is_null', 'is_string', 'trim', 'is_countable', 'filter_var', 'is_int', 'strpbrk'],
            'Illuminate\\Support\\' => ['is_array', 'is_null', 'is_float', 'is_int', 'array_key_exists', 'str_contains', 'explode', 'value', 'preg_split', 'mb_split', 'array_map', 'implode', 'mb_ucfirst', 'mb_strtoupper', 'mb_substr', 'str_replace', 'mb_strtolower', 'is_iterable', 'array_reverse'],
            'Illuminate\\Validation\\' => ['is_array', 'str_contains', 'explode', 'trim', 'str_getcsv', 'in_array', 'strtolower'],
        ] as $namespace => $names) {
            foreach ($names as $name) {
                $helpers[] = \strtolower($namespace.$name);
            }
        }
        $dependent = (new ReflectionClass('Illuminate\\Validation\\Validator'))->getDefaultProperties()['dependentRules'];

        return GeneratedSyntax::method(str_replace(['__SDK_CHECK__', '__DEPENDENT_DEFAULT__', '__HELPER_NAMES__'], [$guard, var_export($dependent, true), var_export($helpers, true)], <<<'SOURCE'
private function __elide_builtinSuccess()
{
    if (\get_class($this) !== self::class || isset($this->messages) || $this->extensions !== [] || $this->excludeAttributes !== [] || $this->ensureExponentWithinAllowedRangeUsing !== null || $this->rules === [] || $this->defaultNumericRules !== ['Numeric', 'Integer', 'Decimal'] || $this->numericRules !== $this->defaultNumericRules || $this->dependentRules !== __DEPENDENT_DEFAULT__) {
        return false;
    }
    __SDK_CHECK__
    // Keep checks live; PHP function names are case-insensitive and folded at compile time.
    foreach (__HELPER_NAMES__ as $helper) {
        if (\function_exists($helper)) { return false; }
    }
    // Read live derived cache state, never retain its contents between calls.
    // A Str subclass can expose a setter for this inherited protected property.
    static $readStudlyCache;
    $readStudlyCache ??= \Closure::bind(static function () { return \Illuminate\Support\Str::$studlyCache; }, null, \Illuminate\Support\Str::class);
    $studlyCache = $readStudlyCache();
    if (!\is_array($studlyCache)) { return false; }
    foreach (['required' => 'Required', 'string' => 'String', 'array' => 'Array', 'integer' => 'Integer', 'min' => 'Min', 'max' => 'Max'] as $key => $expected) {
        if (isset($studlyCache[$key]) && $studlyCache[$key] !== $expected) { return false; }
    }
    if (!\is_array($this->data)) { return false; }
    foreach ($this->rules as $attribute => $rules) {
        if (!\in_array('required', $rules, true)) { return false; }
        // Match Arr::get's exact-key precedence, then its segment traversal.
        // Never read an ArrayAccess object or invoke an application accessor.
        if (\array_key_exists($attribute, $this->data)) {
            $value = $this->data[$attribute];
        } else {
            $value = $this->data;
            foreach (\explode('.', (string) $attribute) as $segment) {
                if (!\is_array($value) || !\array_key_exists($segment, $value)) { return false; }
                $value = $value[$segment];
            }
        }
        if (\is_object($value) || \is_resource($value)) { return false; }
        // PHP 8.5 reports nonfinite float coercions. Do not speculate and then
        // repeat an observable native warning when falling back.
        if (\is_float($value) && !\is_finite($value)) { return false; }
        $integer = \in_array('integer', $rules, true);
        $size = null;
        foreach ($rules as $rule) {
            if (!\is_string($rule)) { return false; }
            switch ($rule) {
                case 'required': $valid = $this->validateRequired($attribute, $value); break;
                case 'string': $valid = $this->validateString($attribute, $value); break;
                case 'array': $valid = $this->validateArray($attribute, $value); break;
                case 'integer': $valid = $this->validateInteger($attribute, $value); break;
                default:
                    if (!\is_string($rule) || !\preg_match('/^(min|max):([0-9]{1,9})$/D', $rule, $parts)) { return false; }
                    // Native size rules may stringify values. Objects/files never enter here.
                    if (!\is_scalar($value) && !\is_array($value) && $value !== null) { return false; }
                    // Bounded integer operands are exactly representable; no decimal or
                    // scientific-notation normalization, callbacks or rounding is skipped.
                    if ($size === null) {
                        if (\is_array($value)) { $size = \count($value); }
                        elseif (!$integer && \is_string($value)) { $size = \mb_strlen($value); }
                        elseif ($integer && \is_int($value)) { $size = $value; }
                    }
                    if ($size !== null) {
                        $valid = $parts[1] === 'min' ? $size >= (int) $parts[2] : $size <= (int) $parts[2];
                    } else {
                        $valid = $parts[1] === 'min'
                            ? $this->validateMin($attribute, $value, [$parts[2]])
                            : $this->validateMax($attribute, $value, [$parts[2]]);
                    }
            }
            if (!$valid) { return false; }
            $lastRule = $rule;
        }
    }
    $this->messages = new MessageBag;
    [$this->distinctValues, $this->distinctValueGroups, $this->failedRules] = [[], [], []];
    $this->currentRule = $lastRule;
    return true;
}
SOURCE));
    }
}
