<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use ReflectionClass;
use ReflectionNamedType;

final class ControllerCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes): string
    {
        $cases = [];
        foreach (array_unique($classes) as $class) {
            try {
                $reflection = new ReflectionClass($class);
            } catch (\ReflectionException) {
                continue;
            }
            if (! $reflection->isInstantiable()) {
                continue;
            }
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isStatic() || $method->isConstructor() || $method->isDestructor() || $method->isAbstract()
                    || $method->getAttributes() !== [] || $method->returnsReference()
                    || (str_starts_with($method->getName(), '__') && $method->getName() !== '__invoke')) {
                    continue;
                }
                $body = [];
                foreach ($method->getParameters() as $key => $parameter) {
                    $type = $parameter->getType();
                    if ($parameter->isVariadic() || $parameter->isPassedByReference() || $parameter->getAttributes() !== []
                        || ($type !== null && ! $type instanceof ReflectionNamedType)) {
                        $this->diagnostics[] = new Diagnostic('controllers', 'fallback', $class.'::'.$method->getName(), 'Route parameter requires runtime reflection.');

                        continue 2;
                    }
                    $default = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;
                    if ($this->containsObject($default)) {
                        $this->diagnostics[] = new Diagnostic('controllers', 'fallback', $class.'::'.$method->getName(), 'Object default remains dynamic.');

                        continue 2;
                    }
                    $defaultCode = var_export($default, true);
                    $fallback = $parameter->isDefaultValueAvailable()
                        ? 'if (! isset($values['.$key.' - $injected])) { $this->spliceIntoParameters($parameters, '.$key.', '.$defaultCode.'); }' : '';
                    if ($type !== null && ! $type->isBuiltin()) {
                        $name = $type->getName();
                        if (in_array($name, ['self', 'parent'], true)) {
                            $this->diagnostics[] = new Diagnostic('controllers', 'fallback', $class.'::'.$method->getName(), 'Relative class type remains dynamic.');

                            continue 2;
                        }
                        $enum = enum_exists($name);
                        $value = $parameter->isDefaultValueAvailable() ? ($enum ? $defaultCode : 'null') : '$this->container->make(\\'.$name.'::class)';
                        $body[] = '                if (! $this->alreadyInParameters(\\'.$name.'::class, $parameters)) {'."\n".
                            '                    $this->spliceIntoParameters($parameters, '.$key.', '.$value.'); $injected++;'."\n".
                            '                }'.($fallback === '' ? '' : ' else { '.$fallback.' }');
                    } elseif ($fallback !== '') {
                        $body[] = '                '.$fallback;
                    }
                }
                $key = $class.'::'.$method->getName();
                $cases[$key] = '            case '.var_export($key, true).':'."\n".
                    '                $values = array_values($parameters); $injected = 0;'."\n".
                    implode("\n", $body)."\n".
                    '                return $parameters;';
                $this->diagnostics[] = new Diagnostic('controllers', 'compiled', $key,
                    'Route dependency metadata compiled; route model bindings and container resolution retained.');
            }
        }
        ksort($cases);

        return "<?php\n\nnamespace Anneal\\Generated;\n\n".
            "class ControllerDispatcher extends \\Illuminate\\Routing\\ControllerDispatcher\n{\n".
            '    protected function resolveClassMethodDependencies(array $parameters, $instance, $method)'."\n    {\n".
            '        switch ($instance::class.\'::\'.$method) {'."\n".implode("\n", $cases)."\n        }\n".
            '        return parent::resolveClassMethodDependencies($parameters, $instance, $method);'."\n    }\n}\n";
    }

    private function containsObject(mixed $value): bool
    {
        if (is_object($value) || is_resource($value)) {
            return true;
        }
        foreach (is_array($value) ? $value : [] as $entry) {
            if ($this->containsObject($entry)) {
                return true;
            }
        }

        return false;
    }
}
