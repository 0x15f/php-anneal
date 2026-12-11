<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use ReflectionClass;
use ReflectionMethod;

/** Literal action calls retain Laravel's dispatcher/controller frames and virtual hooks. */
final class RouteCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes, string $root, bool $stockHelpers = false): array
    {
        $names = [];
        foreach (array_unique($classes) as $class) {
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isInternal() || ! StableClass::supports($reflection)) {
                continue;
            }
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->isDestructor() || (str_starts_with($method->getName(), '__') && $method->getName() !== '__invoke')) {
                    continue;
                }
                $names[$method->getName()] = $method->getName();
            }
            Metadata::useClass($reflection);
        }
        ksort($names);
        $result = ['files' => [], 'map' => []];
        foreach ([
            ['Illuminate\\Routing\\ControllerDispatcher', 'dispatch', 'controller', 'framework/ControllerDispatcher.php'],
            ['Illuminate\\Routing\\Controller', 'callAction', 'this', 'framework/Controller.php'],
        ] as [$class, $name, $receiver, $path]) {
            $framework = new FrameworkClass($class, $root, $path, $stockHelpers);
            $method = $framework->declaration->getMethod($name);
            if ($method === null || LiteralMethodCalls::specialize($method, $receiver, $names) !== 1) {
                $this->diagnostics[] = new Diagnostic('routes', 'fallback', $class.'::'.$name, 'Installed action call or observed method-name inventory is unsupported; native dispatch retained.');

                continue;
            }
            Metadata::useClass(new ReflectionClass($class));
            $generated = $framework->generate();
            $result['files'] += $generated['files'];
            $result['map'] += $generated['map'];
            $this->diagnostics[] = new Diagnostic('routes', 'compiled', $class.'::'.$name, count($names).' literal virtual action names retain current parameters, callAction overrides, reference packing, method resolution and native exception frames.');
        }

        return $result;
    }
}
