<?php

declare(strict_types=1);

namespace Elide\Compiler;

use PhpParser\Node\Stmt\ClassMethod;

/** Cache engine-owned type relationships, never listeners or their prepared closures. */
final class EventInterfacesRecipe
{
    public static function apply(ClassMethod $method, bool $stockHelpers = false): bool
    {
        if (! NativeMethod::matches($method, <<<'SOURCE'
protected function addInterfaceListeners($eventName, array $listeners = [])
{
    foreach (class_implements($eventName) as $interface) {
        if (isset($this->listeners[$interface])) {
            foreach ($this->prepareListeners($interface) as $names) {
                $listeners = array_merge($listeners, (array) $names);
            }
        }
    }
    return $listeners;
}
SOURCE)) {
            return false;
        }

        // PHP binds an unqualified function call on its first execution. A helper
        // declared after that must not change a call already bound to the builtin.
        $helper = $stockHelpers ? 'true' : "! \\function_exists('Illuminate\\\\Events\\\\class_implements')";
        $replacement = GeneratedSyntax::method(str_replace('__GUARD__', $helper, <<<'SOURCE'
protected function addInterfaceListeners($eventName, array $listeners = [])
{
    static $__elideInterfaces = [];
    static $__elideBuiltin;
    $__elideBuiltin ??= __GUARD__;
    foreach ($__elideBuiltin
        ? (\is_string($eventName) && \class_exists($eventName, false)
            ? ($__elideInterfaces[$eventName] ??= \class_implements($eventName))
            : \class_implements($eventName))
        : class_implements($eventName) as $interface) {
        if (isset($this->listeners[$interface])) {
            foreach ($this->prepareListeners($interface) as $names) {
                $listeners = array_merge($listeners, (array) $names);
            }
        }
    }
    return $listeners;
}
SOURCE));
        $method->stmts = $replacement->stmts;

        return true;
    }
}
