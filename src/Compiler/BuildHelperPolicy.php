<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Metadata;
use Anneal\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionMethod;

/** Prove the native class path reaches its namespaced self-building predicate. */
final class BuildHelperPolicy
{
    public static function literalOverrides(): bool
    {
        try {
            return NativeMethod::matches(NativeMethod::read('Illuminate\\Container\\Container', 'getLastParameterOverride'), 'protected function getLastParameterOverride() { return count($this->with) ? array_last($this->with) : []; }')
                && NativeMethod::matches(NativeMethod::read('Illuminate\\Container\\Container', 'hasParameterOverride'), 'protected function hasParameterOverride($dependency) { return array_key_exists($dependency->name, $this->getLastParameterOverride()); }')
                && NativeMethod::matches(NativeMethod::read('Illuminate\\Container\\Container', 'getParameterOverride'), 'protected function getParameterOverride($dependency) { return $this->getLastParameterOverride()[$dependency->name]; }');
        } catch (\LogicException|\ReflectionException) {
            return false;
        }
    }

    public static function capture(): array
    {
        try {
            if (! DependencyProtocol::supported()) {
                return [];
            }
            $method = NativeMethod::read('Illuminate\\Container\\Container', 'build');
            $file = (new ReflectionMethod('Illuminate\\Container\\Container', 'build'))->getFileName();
            if ($file === false) {
                return [];
            }
            foreach ((new NodeFinder)->findInstanceOf(Syntax::file($file), Node\Stmt\Declare_::class) as $declaration) {
                foreach ($declaration->declares as $entry) {
                    if ($entry->key->toString() !== 'strict_types' || ! $entry->value instanceof Node\Scalar\Int_ || $entry->value->value !== 0) {
                        return [];
                    }
                }
            }
            $template = <<<'SOURCE'
public function build($concrete) {
    if ($concrete instanceof \Closure) {
        $this->buildStack[] = MARKER($concrete);
        try { return $concrete($this, $this->getLastParameterOverride()); }
        finally { array_pop($this->buildStack); }
    }
    try { $reflector = new \ReflectionClass($concrete); }
    catch (\ReflectionException $e) { throw new \Illuminate\Contracts\Container\BindingResolutionException("Target class [{$concrete}] does not exist.", 0, $e); }
    if (! $reflector->isInstantiable()) { return $this->notInstantiable($concrete); }
    if (is_a($concrete, \Illuminate\Contracts\Container\SelfBuilding::class, true) && ! in_array($concrete, $this->buildStack, true)) { return $this->buildSelfBuildingInstance($concrete, $reflector); }
    $this->buildStack[] = $concrete;
    $constructor = $reflector->getConstructor();
    if (is_null($constructor)) {
        array_pop($this->buildStack);
        $this->fireAfterResolvingAttributeCallbacks($reflector->getAttributes(), $instance = new $concrete());
        return $instance;
    }
    $dependencies = $constructor->getParameters();
    try { $instances = $this->resolveDependencies($dependencies); }
    finally { array_pop($this->buildStack); }
    $this->fireAfterResolvingAttributeCallbacks($reflector->getAttributes(), $instance = new $concrete(...$instances));
    return $instance;
}
SOURCE;
            if (! NativeMethod::matches($method, str_replace('MARKER', 'spl_object_id', $template), str_replace('MARKER', 'spl_object_hash', $template))) {
                return [];
            }
            $marker = new \ReflectionClass('Illuminate\\Contracts\\Container\\SelfBuilding');
            if ($marker->getName() !== 'Illuminate\\Contracts\\Container\\SelfBuilding' || ! $marker->isInterface()) {
                return [];
            }
            Metadata::useClass($marker);
            $reflection = new ReflectionMethod('Illuminate\\Container\\Container', 'build');

            return ['owner' => $reflection->getDeclaringClass()->getName(), 'file' => $reflection->getFileName(), 'start' => $reflection->getStartLine(), 'end' => $reflection->getEndLine()];
        } catch (\LogicException|\ReflectionException) {
            return [];
        }
    }
}
