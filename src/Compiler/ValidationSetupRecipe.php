<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Elide the native Collection pipeline for live plain rule definitions. */
final class ValidationSetupRecipe
{
    public static function supported(): bool
    {
        $validator = new ReflectionClass('Illuminate\\Validation\\Validator');
        if (! ValidationState::plain($validator)) {
            return false;
        }
        foreach ([
            'setRules' => ['f36088b2a9456dc01cde78076b9123ddda7093ca2e8afef6fa35fc4dbdd36fd0', '75930742af928cbcddff3fc2ce831a1ebd84da15128365840cfb0d9022621d69'],
            'encodeAttributeWithPlaceholder' => ['7ee576af30a1d2bcd9233c9f6c32b841258e08a59528ee03602396d44a05fbf2', 'c9d547e15f50a91e2d2242bec6c90ef19964a35a278d8adb595b45071f57a63d'],
        ] as $name => $digests) {
            if (! $validator->hasMethod($name) || ! NativeExecutionPolicy::method($validator->getMethod($name)) || ! in_array(hash('sha256', (new Standard)->prettyPrint([NativeMethod::read($validator->getName(), $name)])), $digests, true)) {
                return false;
            }
        }

        return self::collectionSupported();
    }

    /** Eliding temporary objects requires their construction and destruction to be inert. */
    public static function collectionSupported(): bool
    {
        $collection = new ReflectionClass('Illuminate\\Support\\Collection');
        if ($collection->hasMethod('__destruct') || ! ValidationState::plain($collection)) {
            return false;
        }
        foreach ([
            'Illuminate\\Support\\Arr' => ['9da6dc4a87f77d70a3cb5f341ff712954ef7490fb8b28a45504ac37e80e819ed', 'f7bed29371936e33832d8ee6cc0f1cc31b44c33b22480a9db07446cf179b7a03'],
            'Illuminate\\Support\\Collection' => ['0ec2569624f63c1693bb50a46a50a48263a2b8b92740d09355fd4e45090a840b', '5ee783ce423ed9f249878231d438049efec33f23ce99fb97b1695a1ee510108b'],
            'Illuminate\\Support\\Traits\\EnumeratesValues' => ['591e3ad2dc361d086d38ce362707919bbb0565a784f5234fe89bfc7855716e0b', '594ad51a08959a8a5fa8276ed0daed2acc3e24fc8ba7365fc0a53a1c7e4e6c31'],
        ] as $class => $digests) {
            $reflection = new ReflectionClass($class);
            if (! in_array(hash_file('sha256', $reflection->getFileName()), $digests, true)) {
                return false;
            }
            Metadata::useClass($reflection);
        }

        return true;
    }

    public static function prefix(string $root): ClassMethod
    {
        $warm = $proofs = [];
        foreach (['Illuminate\\Support\\Collection', 'Illuminate\\Support\\Arr'] as $class) {
            $name = var_export($class, true);
            $warm[] = '\\class_exists('.$name.', false)';
            $proofs[] = '\\Elide\\Runtime\\DefinitionPlan::accepts('.$name.', '.var_export(Definition::of(new ReflectionClass($class), $root), true).')';
        }
        $guard = implode(' && ', $warm).' && ($__elide_sdk ??= ('.implode(' && ', $proofs).'))';

        return GeneratedSyntax::method(str_replace('__SDK_CHECK__', $guard, <<<'SOURCE'
public function setRules(array $rules)
{
    static $__elide_sdk;
    if (\get_class($this) === self::class && __SDK_CHECK__) {
        $__elide_plain = true;
        foreach (['Illuminate\\Support\\is_array', 'Illuminate\\Support\\array_keys', 'Illuminate\\Support\\array_map', 'Illuminate\\Support\\array_combine', 'Illuminate\\Support\\Traits\\is_null', 'Illuminate\\Support\\Traits\\is_scalar', 'Illuminate\\Support\\Traits\\is_array', 'Illuminate\\Validation\\str_replace'] as $__elide_helper) {
            if (\function_exists($__elide_helper)) { $__elide_plain = false; break; }
        }
        if ($__elide_plain) {
            foreach ($rules as $__elide_value) {
                if (\is_string($__elide_value)) { continue; }
                if (!\is_array($__elide_value)) { $__elide_plain = false; break; }
                foreach ($__elide_value as $__elide_rule) {
                    if (!\is_string($__elide_rule)) { $__elide_plain = false; break 2; }
                }
            }
        }
        if ($__elide_plain) {
            $__elide_rules = [];
            foreach ($rules as $__elide_key => $__elide_value) {
                $__elide_rules[static::encodeAttributeWithPlaceholder($__elide_key)] = $__elide_value;
            }
            $this->initialRules = $__elide_rules;
            $this->rules = [];
            $this->addRules($__elide_rules);
            return $this;
        }
    }
}
SOURCE));
    }
}
