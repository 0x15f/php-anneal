<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/** Optional Spatie integration under an explicit stock/plain-data contract. */
final class SerializerPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public function __construct(private readonly string $file, private readonly bool $enabled) {}

    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof Node\Stmt\Class_ || ! isset($node->namespacedName)) {
            return null;
        }
        $class = $node->namespacedName->toString();
        $base = 'Spatie\\LaravelData\\Data';
        if (! is_subclass_of($class, $base)) {
            return null;
        }
        try {
            if (! $this->enabled) {
                throw new \LogicException('Requires the explicit data.plain stock-serialization contract.');
            }
            $reflection = new ReflectionClass($class);
            if (! StableClass::supports($reflection)) {
                throw new \LogicException('Conditional declarations or ancestors retain the original serializer.');
            }
            if (! $reflection->hasProperty('_additional')) {
                throw new \LogicException('Installed Data context layout is not supported.');
            }
            $contextType = new ReflectionClass('Spatie\\LaravelData\\Support\\Transformation\\DataContext');
            foreach (['includePartials', 'excludePartials', 'onlyPartials', 'exceptPartials'] as $property) {
                if (! $contextType->hasProperty($property) || ! $contextType->getProperty($property)->isPublic()) {
                    throw new \LogicException('Installed Data partial-context layout is not supported.');
                }
            }
            if ($reflection->getAttributes() !== []) {
                throw new \LogicException('Class attributes require the original serializer.');
            }
            foreach ($reflection->getProperties() as $property) {
                if (method_exists($property, 'getHooks') && $property->getHooks() !== []) {
                    throw new \LogicException('Property hooks retain the original serializer.');
                }
            }
            foreach (['toArray', 'transform', 'getDataContext', 'with', 'getAdditionalData',
                'includeProperties', 'excludeProperties', 'onlyProperties', 'exceptProperties'] as $method) {
                if ($reflection->getMethod($method)->getDeclaringClass()->getName() !== $base) {
                    throw new \LogicException('Custom transformation/context methods retain the original serializer.');
                }
            }
            foreach (['Spatie\\LaravelData\\Support\\DataContainer' => ['transformedDataResolver'],
                'Spatie\\LaravelData\\Resolvers\\TransformedDataResolver' => ['dataConfig', 'visibleDataFieldsResolver'],
                'Spatie\\LaravelData\\Support\\DataConfig' => ['dataClasses'],
                'Spatie\\LaravelData\\Support\\DataStructureProperty' => ['resolved']] as $owner => $properties) {
                $layout = new ReflectionClass($owner);
                foreach ($properties as $name) {
                    if (! $layout->hasProperty($name) || $layout->getProperty($name)->getDeclaringClass()->getName() !== $owner
                        || (method_exists($layout->getProperty($name), 'getHooks') && $layout->getProperty($name)->getHooks() !== [])) {
                        throw new \LogicException('Installed serializer policy layout is unsupported.');
                    }
                }
            }
            if ($reflection->hasMethod('defaultWrap')) {
                throw new \LogicException('Custom default wrapping retains native context initialization.');
            }
            $fields = [];
            $arrays = false;
            foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->isStatic()) {
                    continue;
                }
                $type = $property->getType();
                if (! $type instanceof ReflectionNamedType || ! $type->isBuiltin()
                    || ! in_array($type->getName(), ['int', 'string', 'bool', 'float', 'null', 'array'], true)
                    || $property->getAttributes() !== [] || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                    throw new \LogicException('Only declared native scalar/array properties without attributes/hooks are specialized.');
                }
                if ($type->getName() === 'array') {
                    if ($property->getDocComment() !== false || $reflection->getDocComment() !== false
                        || ($reflection->getConstructor()?->getDocComment() ?: false) !== false) {
                        throw new \LogicException('Documented array element types retain native Data metadata and transformation.');
                    }
                    $arrays = true;
                }
                $fields[] = $property->getName();
            }
            $entries = [];
            foreach ($fields as $field) {
                $entries[] = var_export($field, true).' => $values['.var_export($field, true).']';
            }
            $method = 'public function toArray(): array {'."\n".
                '        if (static::class !== self::class || $this->_additional !== []'."\n".
                '            || \\config(\'data.max_transformation_depth\') !== null'.
                ($arrays ? ' || \\config(\'data.features.cast_and_transform_iterables\')' : '').') {'."\n".
                '            return parent::toArray();'."\n        }\n".
                '        $policy = \\Anneal\\Runtime\\SerializerPolicy::config();'."\n".
                '        if ($policy === null) { return parent::toArray(); }'."\n".
                '        $context = $this->getDataContext();'."\n".
                '        if ($context::class !== \\Spatie\\LaravelData\\Support\\Transformation\\DataContext::class'."\n".
                '            || $context->includePartials !== null || $context->excludePartials !== null'."\n".
                '            || $context->onlyPartials !== null || $context->exceptPartials !== null) { return parent::toArray(); }'."\n".
                '        $values = \\get_object_vars($this);'."\n".
                '        foreach ('.var_export($fields, true).' as $field) { if (! \\array_key_exists($field, $values)) { return parent::toArray(); } }'."\n".
                '        if (! \\Anneal\\Runtime\\SerializerPolicy::accepts($policy, self::class, '.var_export($fields, true).', $values)) { return parent::toArray(); }'."\n".
                '        return ['.implode(', ', $entries).'];'."\n    }";
            foreach (['Illuminate\\Support\\Collection', 'Spatie\\LaravelData\\Support\\DataContainer', 'Spatie\\LaravelData\\Support\\DataConfig',
                'Spatie\\LaravelData\\Support\\DataClass', 'Spatie\\LaravelData\\Support\\DataProperty',
                'Spatie\\LaravelData\\Support\\DataStructureProperty', 'Spatie\\LaravelData\\Support\\LazyDataStructureProperty',
                'Spatie\\LaravelData\\Support\\DataPropertyType', 'Spatie\\LaravelData\\Enums\\DataTypeKind',
                'Spatie\\LaravelData\\Support\\Transformation\\GlobalTransformersCollection',
                'Spatie\\LaravelData\\Resolvers\\TransformedDataResolver', 'Spatie\\LaravelData\\Resolvers\\VisibleDataFieldsResolver'] as $dependency) {
                Metadata::useClass(new ReflectionClass($dependency));
            }
            Metadata::useClass($reflection);
            $node->stmts[] = GeneratedSyntax::method($method);
            $node->setAttribute('annealStructural', true);
            $this->diagnostics[] = new Diagnostic('serializers', 'compiled', $class,
                'Plain scalar/array toArray compiled with effective-policy guards; cold/custom metadata, transformers, partials, additional data, mapping/depth and subclasses retain fallback.', $this->file, $node->getStartLine());

            return $node;
        } catch (\LogicException|\ReflectionException $error) {
            $this->diagnostics[] = new Diagnostic('serializers', 'fallback', $class, $error->getMessage(), $this->file, $node->getStartLine());

            return null;
        }
    }
}
