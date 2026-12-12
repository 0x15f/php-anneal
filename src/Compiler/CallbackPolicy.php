<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Metadata;
use Elide\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/** Prove that the installed callback implementation does nothing for empty attributes. */
final class CallbackPolicy
{
    public static function classCallbacks(): bool
    {
        try {
            return NativeMethod::matches(NativeMethod::read('Illuminate\\Container\\Container', 'fireAfterResolvingAttributeCallbacks'), 'public function fireAfterResolvingAttributeCallbacks(array $attributes, $object) { foreach ($attributes as $attribute) { if (is_a($attribute->getName(), \\Illuminate\\Contracts\\Container\\ContextualAttribute::class, true)) { $instance = $attribute->newInstance(); if (method_exists($instance, \'after\')) { $instance->after($instance, $object, $this); } } $callbacks = $this->getCallbacksForType($attribute->getName(), $object, $this->afterResolvingAttributeCallbacks); foreach ($callbacks as $callback) { $callback($attribute->newInstance(), $object, $this); } } }')
                && NativeMethod::matches(NativeMethod::read('Illuminate\\Container\\Container', 'getCallbacksForType'), 'protected function getCallbacksForType($abstract, $object, array $callbacksPerType) { $results = []; foreach ($callbacksPerType as $type => $callbacks) { if ($type === $abstract || $object instanceof $type) { $results = array_merge($results, $callbacks); } } return $results; }');
        } catch (\LogicException|\ReflectionException) {
            return false;
        }
    }

    public static function forContainer(array $guards): array
    {
        if (! (new ReflectionClass('Illuminate\\Container\\Container'))->hasMethod('fireAfterResolvingAttributeCallbacks')) {
            return [];
        }
        $method = new ReflectionMethod('Illuminate\\Container\\Container', 'fireAfterResolvingAttributeCallbacks');
        $parameters = $method->getParameters();
        $return = $method->getReturnType();
        if (! $method->isPublic() || $method->isStatic() || $method->isGenerator() || $method->returnsReference() || $method->getAttributes() !== [] || count($parameters) !== 2
            || ! ($type = $parameters[0]->getType()) instanceof ReflectionNamedType || $type->getName() !== 'array'
            || $parameters[1]->getType() !== null || $method->getFileName() === false
            || ($return !== null && (! $return instanceof ReflectionNamedType || $return->getName() !== 'void'))) {
            return [];
        }
        foreach ($parameters as $parameter) {
            if ($parameter->isPassedByReference() || $parameter->isVariadic() || $parameter->getAttributes() !== []) {
                return [];
            }
        }
        foreach ($guards as $guard) {
            if (! $method->getDeclaringClass()->hasMethod($guard) || $method->getDeclaringClass()->getMethod($guard)->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container') {
                return [];
            }
        }
        foreach ((new NodeFinder)->findInstanceOf(Syntax::file($method->getFileName()), Node\Stmt\ClassMethod::class) as $node) {
            if ($node->name->toString() !== $method->getName() || $node->getStartLine() !== $method->getStartLine() || $node->getEndLine() !== $method->getEndLine()) {
                continue;
            }
            $statements = array_values(array_filter($node->stmts ?? [], static fn ($statement) => ! $statement instanceof Node\Stmt\Nop));
            if (count($statements) === 1 && $statements[0] instanceof Node\Stmt\Foreach_
                && $statements[0]->expr instanceof Node\Expr\Variable && $statements[0]->expr->name === $parameters[0]->getName()) {
                Metadata::useClass($method->getDeclaringClass());

                return ['owner' => $method->getDeclaringClass()->getName(), 'file' => $method->getFileName(), 'guards' => $guards];
            }
        }

        return [];
    }
}
