<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;

/** Compile attribute lookup and native casts when the stock attribute pipeline is proven. */
final class ModelPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public function __construct(private readonly string $file, private readonly bool $stockHelpers = false) {}

    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof Node\Stmt\Class_ || ! isset($node->namespacedName)) {
            return null;
        }
        $class = $node->namespacedName->toString();
        $base = 'Illuminate\\Database\\Eloquent\\Model';
        if (! is_subclass_of($class, $base)) {
            return null;
        }
        $reflection = new ReflectionClass($class);
        if (function_exists('Illuminate\\Database\\Eloquent\\Concerns\\array_merge')) {
            $this->diagnostics[] = new Diagnostic('models', 'fallback', $class,
                'Custom cast-array helpers retain native call counts and namespace binding.', $this->file, $node->getStartLine());

            return null;
        }
        if (! StableClass::supports($reflection)) {
            $this->diagnostics[] = new Diagnostic('models', 'fallback', $class,
                'Conditional declarations or ancestors retain the original attribute pipeline.', $this->file, $node->getStartLine());

            return null;
        }
        if (! ModelPrimitiveCastRecipe::storageSupported($reflection)) {
            $this->diagnostics[] = new Diagnostic('models', 'fallback', $class,
                'Private, hooked or incompatible SDK/model storage retains the original attribute pipeline.', $this->file, $node->getStartLine());

            return null;
        }
        foreach (['getAttribute', 'getAttributes', 'getCasts', 'getAttributeValue', 'getAttributeFromArray',
            'transformModelValue', 'castAttribute', 'casts', 'hasGetMutator', 'hasAttributeGetMutator',
            'hasAttribute', 'hasAttributeMutator', 'hasCast', 'getCastType', 'isEncryptedCastable', 'getKeyName', 'getKeyType', 'getIncrementing',
            'mergeAttributesFromCachedCasts', 'mergeAttributesFromClassCasts', 'mergeAttributesFromAttributeCasts'] as $method) {
            if (! $reflection->hasMethod($method) || $reflection->getMethod($method)->getDeclaringClass()->getName() !== $base) {
                $this->diagnostics[] = new Diagnostic('models', 'fallback', $class,
                    'Custom attribute/cast pipeline remains dynamic.', $this->file, $node->getStartLine());

                return null;
            }
        }
        foreach ($reflection->getProperties() as $property) {
            if (method_exists($property, 'getHooks') && $property->getHooks() !== []) {
                $this->diagnostics[] = new Diagnostic('models', 'fallback', $class,
                    'Property hooks retain the original attribute pipeline.', $this->file, $node->getStartLine());

                return null;
            }
        }
        $casts = $reflection->getDefaultProperties()['casts'] ?? [];
        $body = $this->accessors($reflection);
        $primitiveGuards = false;
        foreach ($casts as $key => $cast) {
            if (! is_string($key) || ! is_string($cast)) {
                continue;
            }
            $studly = Str::studly($key);
            if ($reflection->hasMethod('get'.$studly.'Attribute') || $reflection->hasMethod($key)) {
                continue;
            }
            $literal = var_export($key, true);
            $native = ! in_array($cast, ['int', 'integer', 'bool', 'boolean', 'string', 'real', 'float', 'double', 'array', 'json', 'object', 'collection', 'date', 'datetime', 'immutable_date', 'immutable_datetime', 'timestamp'], true);
            $expression = match ($cast) {
                'int', 'integer' => '(int) $value',
                'bool', 'boolean' => '(bool) $value',
                'real', 'float', 'double' => '$this->fromFloat($value)',
                'array', 'json' => '$this->fromJson($value)',
                'object' => '$this->fromJson($value, true)',
                'collection' => 'new \\Illuminate\\Support\\Collection($this->fromJson($value))',
                'date' => '$this->asDate($value)',
                'datetime' => '$this->asDateTime($value)',
                'immutable_date' => '$this->asDate($value)->toImmutable()',
                'immutable_datetime' => '$this->asDateTime($value)->toImmutable()',
                'timestamp' => '$this->asTimestamp($value)',
                'string' => '(string) $value',
                default => '$this->castAttribute('.$literal.', $value)',
            };
            $primitiveGuard = ModelPrimitiveCastRecipe::guard($reflection, $key, $cast, $this->stockHelpers, true, true);
            $primitiveGuards = $primitiveGuards || $primitiveGuard !== null;
            $castGuard = $primitiveGuard ?? '($this->getCasts()['.$literal.'] ?? null) === '.var_export($cast, true)
                .($native ? '' : ' && $this->getCastType('.$literal.') === '.var_export($cast, true));
            $body[] = '        if ($key === '.$literal.' && \\array_key_exists('.$literal.', $this->attributes)'
                .' && '.$castGuard.') {'."\n".
                '            $value = $this->attributes['.$literal.'];'."\n".
                ($native ? '' : '            if ($value === null && ! \\in_array('.var_export($cast, true).', static::$primitiveCastTypes, true)) { return parent::getAttribute($key); }'."\n").
                '            return '.($native ? '' : '$value === null ? null : ').$expression.';'."\n        }";
            $this->diagnostics[] = new Diagnostic('models', 'compiled', $class.'::$'.$key,
                $primitiveGuard !== null ? 'Primitive cast lookup uses live storage and cache state after native helper binding; changed helpers, casts, key policy or cache layout retain native behavior.' : ($native ? 'Cast lookup compiled; Laravel retains custom/enum/encryption/null policies, caster resolution and caching.' : 'Native cast specialized with exact-class, cast-registry and cached-cast fallback.'), $this->file, $node->getStartLine());
        }
        $body = [...$body, ...$this->relations($reflection)];
        if ($body === []) {
            return null;
        }
        $method = 'public function getAttribute($key) {'."\n".
            ($primitiveGuards ? '        static $__elidePrimitiveCastHelpersWarm;'."\n" : '').
            '        if (! $key || static::class !== self::class || ! \\Elide\\Runtime\\ModelAttributeStorage::initialized($this)) { return parent::getAttribute($key); }'."\n".
            '        if ($this->classCastCache !== [] || $this->attributeCastCache !== [] || \\function_exists(\'Illuminate\\\\Database\\\\Eloquent\\\\Concerns\\\\array_merge\')) {'."\n".
            '            return parent::getAttribute($key);'."\n        }\n".
            implode("\n", $body)."\n".
            '        return parent::getAttribute($key);'."\n    }";
        Metadata::useClass($reflection);
        $node->stmts[] = GeneratedSyntax::method($method);
        $node->setAttribute('elideStructural', true);

        return $node;
    }

    private function accessors(ReflectionClass $class): array
    {
        $fields = [];
        foreach ($class->getMethods() as $method) {
            if (! preg_match('/^get(.+)Attribute$/i', $method->getName(), $match)) {
                continue;
            }
            foreach (array_unique([Str::snake($match[1]), lcfirst($match[1])]) as $field) {
                $target = 'get'.Str::studly($field).'Attribute';
                if ($field !== '' && $field !== '0' && $class->hasMethod($target)) {
                    $fields[$field] = false;
                }
            }
        }
        foreach ($class->getMethods() as $method) {
            $type = $method->getReturnType();
            if (! $type instanceof \ReflectionNamedType || $type->getName() !== 'Illuminate\\Database\\Eloquent\\Casts\\Attribute') {
                continue;
            }
            foreach (array_unique([Str::snake($method->getName()), $method->getName()]) as $field) {
                if ($field !== '' && $field !== '0' && ! array_key_exists($field, $fields)
                    && $class->hasMethod(Str::camel($field))) {
                    $fields[$field] = ! $class->hasMethod('get'.Str::studly($field).'Attribute');
                }
            }
        }
        $body = [];
        foreach ($fields as $field => $marked) {
            $literal = var_export($field, true);
            if ($marked) {
                // Capture the raw value before probing the live Attribute factory.
                // A setter-only factory can mutate attributes while its getter is probed.
                $body[] = '        if ($key === '.$literal.' && $this->hasAttribute('.$literal.')) {'."\n".
                    '            $value = $this->getAttributeFromArray('.$literal.');'."\n".
                    '            if ($this->hasAttributeGetMutator('.$literal.')) { return $this->mutateAttributeMarkedAttribute('.$literal.', $value); }'."\n".
                    '            return $this->transformModelValue('.$literal.', $value);'."\n        }";
            } else {
                $body[] = '        if ($key === '.$literal.') { return $this->mutateAttribute('.$literal.', $this->getAttributeFromArray('.$literal.')); }';
            }
            $this->diagnostics[] = new Diagnostic('models', 'compiled', $class->getName().'::$'.$field,
                'Accessor lookup compiled; original helpers retain raw-value timing, factories, caching and mutation behavior.', $this->file);
        }

        return $body;
    }

    private function relations(ReflectionClass $class): array
    {
        $base = new ReflectionClass('Illuminate\\Database\\Eloquent\\Model');
        $body = [];
        foreach ($class->getMethods() as $method) {
            $type = $method->getReturnType();
            $field = $method->getName();
            if ($field === '0' || $base->hasMethod($field) || ! $type instanceof \ReflectionNamedType
                || $type->isBuiltin() || in_array($type->getName(), ['self', 'static', 'parent'], true)
                || ! is_a($type->getName(), 'Illuminate\\Database\\Eloquent\\Relations\\Relation', true)) {
                continue;
            }
            if ($class->getMethod('isRelation')->getDeclaringClass()->getName() !== $base->getName()) {
                $this->diagnostics[] = new Diagnostic('models', 'fallback', $class->getName().'::$'.$field,
                    'Customized relation classification retains native property dispatch.', $this->file);

                continue;
            }
            $literal = var_export($field, true);
            $body[] = '        if ($key === '.$literal.' && ! \\function_exists(\'Illuminate\\\\Database\\\\Eloquent\\\\Concerns\\\\method_exists\') && ! $this->hasAttribute('.$literal.')) {'."\n".
                '            return ($this->isRelation('.$literal.') || $this->relationLoaded('.$literal.'))'."\n".
                '                ? $this->getRelationValue('.$literal.') : $this->throwMissingAttributeExceptionIfApplicable('.$literal.');'."\n        }";
            $this->diagnostics[] = new Diagnostic('models', 'compiled', $class->getName().'::$'.$field,
                'Typed relation lookup compiled; live attribute precedence, relation cache, lazy-loading and relationship helpers remain native.', $this->file);
        }

        return $body;
    }
}
