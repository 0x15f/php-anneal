<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use LogicException;

/** Lower proven SDK helper stages without caching their mutable storage. */
final class GraphStages
{
    private const CONCRETE = 'protected function getConcrete($abstract) { if (isset($this->bindings[$abstract])) { return $this->bindings[$abstract][\'concrete\']; } if (($this->checkedForAttributeBindings[$abstract] ?? false) || ! is_string($abstract)) { return $abstract; } return $this->getConcreteBindingFromAttributes($abstract); }';

    public static function supported(): bool
    {
        $recipes = [
            'getConcrete' => self::CONCRETE,
            'getExtenders' => 'protected function getExtenders($abstract) { return $this->extenders[$this->getAlias($abstract)] ?? []; }',
            'isShared' => 'public function isShared($abstract) { if (isset($this->instances[$abstract])) { return true; } if (isset($this->bindings[$abstract][\'shared\']) && $this->bindings[$abstract][\'shared\'] === true) { return true; } if (! class_exists($abstract)) { return false; } if (($scopedType = $this->getScopedTyped($abstract)) === null) { return false; } if ($scopedType === \'scoped\') { if (! in_array($abstract, $this->scopedInstances, true)) { $this->scopedInstances[] = $abstract; } } return true; }',
        ];
        try {
            foreach (['getConcreteBindingFromAttributes', 'getScopedTyped'] as $helper) {
                $method = new \ReflectionMethod('Illuminate\\Container\\Container', $helper);
                if ($method->isPrivate() || $method->isStatic()) {
                    return false;
                }
            }
            foreach ($recipes as $method => $recipe) {
                if (! NativeMethod::matches(NativeMethod::read('Illuminate\\Container\\Container', $method), $recipe, $method === 'getConcrete' ? self::legacyRecipe() : $recipe)) {
                    return false;
                }
            }
        } catch (LogicException|\ReflectionException) {
            return false;
        }

        return true;
    }

    private static function legacyRecipe(): string
    {
        return str_replace('if (($this->checkedForAttributeBindings', 'if ($this->environmentResolver === null || ($this->checkedForAttributeBindings', self::CONCRETE);
    }

    public static function legacyConcrete(): bool
    {
        return NativeMethod::matches(NativeMethod::read('Illuminate\\Container\\Container', 'getConcrete'), self::legacyRecipe());
    }

    public static function lower(string $source, string $key, bool $legacyConcrete = false): string
    {
        $source = str_replace('$concrete = $this->getConcrete('.$key.');',
            'if (isset($this->bindings['.$key.'])) { $concrete = $this->bindings['.$key.'][\'concrete\']; } elseif ('.($legacyConcrete ? '$this->environmentResolver === null || ' : '').'($this->checkedForAttributeBindings['.$key.'] ?? false) || ! \\is_string('.$key.')) { $concrete = '.$key.'; } else { $concrete = $this->getConcreteBindingFromAttributes('.$key.'); }', $source);
        $source = str_replace('$this->getExtenders('.$key.')', '($this->extenders[$this->getAlias('.$key.')] ?? [])', $source);

        return str_replace('if ($this->isShared('.$key.'))',
            '$annealShared = false; if (isset($this->instances['.$key.'])) { $annealShared = true; } elseif (isset($this->bindings['.$key.'][\'shared\']) && $this->bindings['.$key.'][\'shared\'] === true) { $annealShared = true; } elseif (\\class_exists('.$key.') && ($annealScopedType = $this->getScopedTyped('.$key.')) !== null) { if ($annealScopedType === \'scoped\' && ! \\in_array('.$key.', $this->scopedInstances, true)) { $this->scopedInstances[] = '.$key.'; } $annealShared = true; } if ($annealShared)', $source);
    }
}
