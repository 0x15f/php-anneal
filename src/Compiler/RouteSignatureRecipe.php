<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/** Empty filtered route signatures, without retaining reflection or action objects. */
final class RouteSignatureRecipe
{
    private const PROTOCOLS = [
        'Illuminate\\Routing\\RouteSignatureParameters::fromAction' => 'd84f9ab98987930db5b2cd0917af106aec1031c223864ee3befa01877ed74e7e',
        'Illuminate\\Routing\\RouteSignatureParameters::fromClassMethodString' => 'dfd0ba13e1d343aa19211fc331ff25c7ef2e09ad62aa307e8991c83701476a98',
        'Illuminate\\Routing\\RouteAction::containsSerializedClosure' => 'e48fae85f71f31829a7ea8ac43493978b74e85b7f387c09a1c9162a895172326',
        'Illuminate\\Support\\Str::parseCallback' => 'b06cb807df68d886c553bbadca45d1d4badc0c0f292c092fcaecee8cf1aa94c8',
        'Illuminate\\Support\\Reflector::getParameterClassName' => '5a404b7c550c57de335e89245e3abf504995f85fb740be84fddf1304130ddb93',
        'Illuminate\\Support\\Reflector::getTypeName' => '133a0d448758d6fbb8d5902fb561e17c1d105780fd4133351454a9afcf2263e3',
        'Illuminate\\Support\\Reflector::isParameterSubclassOf' => '4a688620622a9db9540728adebec86dbd4869d8f321b65a03ba8a6d407dde624',
        'Illuminate\\Support\\Reflector::isParameterBackedEnumWithStringBackingType' => 'a4a0b37561f65c341cf3f7f3d95ce683e6244d76f03c71e5b902e97c232dcbf6',
    ];

    public static function supported(): bool
    {
        foreach (self::PROTOCOLS as $target => $expected) {
            [$class, $method] = explode('::', $target);
            if (! class_exists($class) || ! method_exists($class, $method)
                || hash('sha256', (new Standard)->prettyPrint([NativeMethod::read($class, $method)])) !== $expected) {
                return false;
            }
        }

        return true;
    }

    public static function methods(array $classes, string $root): array
    {
        if (! self::supported()) {
            throw new \LogicException('Route signature recipe requires a supported SDK.');
        }
        $sdk = [];
        $graph = [];
        foreach (array_keys(self::PROTOCOLS) as $target) {
            [$class] = explode('::', $target);
            $reflection = new ReflectionClass($class);
            $sdk[$reflection->getName()] = $reflection->getName();
            $graph += Definition::of($reflection, $root);
            Metadata::useClass($reflection);
        }
        $plans = [];
        foreach (array_unique($classes) as $class) {
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isInternal() || ! StableClass::supports($reflection)) {
                continue;
            }
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                // Inherited SDK utility APIs are not an action inventory. Unknown
                // and inherited actions retain native signature reflection.
                if ($method->getDeclaringClass()->getName() !== $reflection->getName()
                    || $method->isConstructor() || $method->isDestructor()) {
                    continue;
                }
                $definitions = [$reflection->getName() => $reflection->getName()];
                $enumSafe = true;
                $negative = true;
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    if (! $type instanceof ReflectionNamedType) {
                        continue;
                    }
                    $name = $type->getName();
                    // Scalar and relative enum names can trigger observable autoload.
                    // Keep those enum-filter requests on the native path.
                    $enumSafe = $enumSafe && ! $type->isBuiltin() && ! in_array($name, ['self', 'parent'], true);
                    if ($type->isBuiltin()) {
                        continue;
                    }
                    if ($name === 'self') {
                        $name = $method->getDeclaringClass()->getName();
                    } elseif ($name === 'parent') {
                        $parent = $method->getDeclaringClass()->getParentClass();
                        $name = $parent === false ? 'parent' : $parent->getName();
                    }
                    if (! class_exists($name) && ! interface_exists($name)) {
                        $negative = false;
                        break;
                    }
                    $dependency = new ReflectionClass($name);
                    if ((! $dependency->isInternal() && ! StableClass::supports($dependency))
                        || $dependency->isSubclassOf('Illuminate\\Contracts\\Routing\\UrlRoutable')
                        || $dependency->isEnum()) {
                        $negative = false;
                        break;
                    }
                    $definitions[$dependency->getName()] = $dependency->getName();
                    if (! isset($graph[$dependency->getName()])) {
                        $graph += Definition::of($dependency, $root);
                    }
                    Metadata::useClass($dependency);
                }
                if ($negative) {
                    $plans[$reflection->getName().'@'.$method->getName()] = [$definitions, $enumSafe];
                }
            }
            if (! isset($graph[$reflection->getName()])) {
                $graph += Definition::of($reflection, $root);
            }
            Metadata::useClass($reflection);
        }
        $method = NativeMethod::read('Illuminate\\Routing\\RouteSignatureParameters', 'fromAction');
        $source = (new Standard)->prettyPrint([$method]);
        $source = str_replace('static::fromClassMethodString($callback)', '(static::class === self::class ? self::__elide_filteredSignature($callback, $conditions) : static::fromClassMethodString($callback))', $source);
        $method = GeneratedSyntax::method($source);
        $helper = NativeMethod::read('Illuminate\\Routing\\RouteSignatureParameters', 'fromClassMethodString');
        $helper->name = new Node\Identifier('__elide_filteredSignature');
        $helper->flags = Node\Stmt\Class_::MODIFIER_PRIVATE | Node\Stmt\Class_::MODIFIER_STATIC;
        $helper->params[] = new Node\Param(new Node\Expr\Variable('conditions'));
        $fast = GeneratedSyntax::method('public function recipe() { '.str_replace(['__PLANS__', '__SDK__', '__GRAPH__'], [var_export($plans, true), var_export(array_values($sdk), true), var_export($graph, true)], <<<'PHP'
if (($conditions === ['subClass' => \Illuminate\Contracts\Routing\UrlRoutable::class] || $conditions === ['backedEnum' => true])
    && $class.'@'.$method === $uses) {
    static $__elide_plans = __PLANS__;
    static $__elide_sdk = __SDK__;
    static $__elide_graph = __GRAPH__;
    if (isset($__elide_plans[$uses]) && ($conditions !== ['backedEnum' => true] || $__elide_plans[$uses][1])) {
        $__elide_safe = true;
        foreach (['Illuminate\\Routing\\method_exists', 'Illuminate\\Support\\class_exists', 'Illuminate\\Support\\interface_exists', 'Illuminate\\Support\\enum_exists', 'Illuminate\\Support\\is_null', 'Illuminate\\Reflection\\class_exists', 'Illuminate\\Reflection\\interface_exists', 'Illuminate\\Reflection\\enum_exists', 'Illuminate\\Reflection\\is_null'] as $__elide_helper) {
            if (\function_exists($__elide_helper)) { $__elide_safe = false; break; }
        }
        if ($__elide_safe) {
            foreach ([...$__elide_sdk, ...$__elide_plans[$uses][0]] as $__elide_class) {
                if ((!\class_exists($__elide_class, false) && !\interface_exists($__elide_class, false))
                    || !\Elide\Runtime\DefinitionPlan::accepts($__elide_class, $__elide_graph)) {
                    $__elide_safe = false; break;
                }
            }
        }
        if ($__elide_safe) { return []; }
    }
}
PHP).' }')->stmts;
        // Parse the live callback in its native frame, exactly once even on fallback.
        array_splice($helper->stmts, 1, 0, $fast);

        return [$method, $helper];
    }
}
