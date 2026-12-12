<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use Elide\Source\StableClass;
use LogicException;
use ReflectionClass;

/** Keep facade lookup, scope and arguments in the original SDK magic frame. */
final class FacadeCompiler
{
    public array $diagnostics = [];

    public function compile(array $proxies, string $root, bool $managers = false, bool $stockHelpers = false): array
    {
        if ($proxies === []) {
            return ['files' => [], 'map' => []];
        }
        $facade = 'Illuminate\\Support\\Facades\\Facade';
        try {
            if (! NativeMethod::matches(NativeMethod::read($facade, '__callStatic'), 'public static function __callStatic($method, $args) { $instance = static::getFacadeRoot(); if (! $instance) { throw new \\RuntimeException(\'A facade root has not been set.\'); } return $instance->$method(...$args); }')) {
                throw new LogicException('Installed facade magic body is not proven.');
            }
            $framework = new FrameworkClass($facade, $root, 'framework/Facade.php', $stockHelpers);
            $call = $framework->declaration->getMethod('__callStatic');
            if ($call === null || $call->stmts === null || count($call->stmts) !== 3) {
                throw new LogicException('Facade dispatch source is ambiguous.');
            }
            $plans = [];
            if ($managers) {
                foreach ([
                    'database' => ['Illuminate\\Database\\DatabaseManager', 'public function __call($method, $parameters) { if (static::hasMacro($method)) { return $this->macroCall($method, $parameters); } return $this->connection()->$method(...$parameters); }'],
                    'cache' => ['Illuminate\\Cache\\CacheManager', 'public function __call($method, $parameters) { return $this->store()->$method(...$parameters); }'],
                ] as $kind => [$class, $recipe]) {
                    $reflection = new ReflectionClass($class);
                    if (! StableClass::supports($reflection) || ! NativeMethod::matches(NativeMethod::read($class, '__call'), $recipe)
                        || ($kind === 'database' && (! $reflection->hasMethod('macroCall') || ! $reflection->getMethod('macroCall')->isPublic()))) {
                        $this->diagnostics[] = new Diagnostic('managers', 'fallback', $class.'::__call', 'Unproven manager forwarding retains its native method.');

                        continue;
                    }
                    $plans[$kind] = Definition::of($reflection, $root);
                    Metadata::useClass($reflection);
                }
            }
            $methods = [];
            foreach ($proxies as $proxy) {
                $methods += $proxy['methods'];
            }
            ksort($methods);
            $arms = [];
            foreach (array_keys($methods) as $method) {
                $literal = var_export($method, true);
                $expression = '$instance->'.$method.'(...$args)';
                foreach (['cache' => 'Illuminate\\Cache\\CacheManager', 'database' => 'Illuminate\\Database\\DatabaseManager'] as $kind => $class) {
                    if (! isset($plans[$kind]) || method_exists($class, $method)) {
                        continue;
                    }
                    $guard = '\\is_object($instance) && $instance::class === \\'.$class.'::class && (\\Elide\\Generated\\FacadePlans::$'.$kind.' ??= \\Elide\\Runtime\\DefinitionPlan::accepts(\\'.$class.'::class, \\Elide\\Generated\\FacadePlans::'.strtoupper($kind).'))';
                    $forward = $kind === 'database'
                        ? '($instance::hasMacro('.$literal.') ? $instance->macroCall('.$literal.', $args) : $instance->connection()->'.$method.'(...$args))'
                        : '$instance->store()->'.$method.'(...$args)';
                    $expression = '('.$guard.' ? '.$forward.' : '.$expression.')';
                }
                $arms[] = $literal.' => '.$expression;
            }
            $return = GeneratedSyntax::method('public function dispatch() { return match ($method) { '.implode(', ', $arms).', default => $instance->$method(...$args) }; }')->stmts[0];
            $call->stmts[2] = $return;
            $rootStatements = FacadeRootRecipe::statements(array_column($proxies, 'class'), $root);
            if ($rootStatements !== []) {
                array_splice($call->stmts, 0, 1, $rootStatements);
                $this->diagnostics[] = new Diagnostic('facade-roots', 'compiled', $facade.'::getFacadeRoot',
                    'Source-proven literal accessors read live warm array entries in the original facade frame; cold, custom and substituted roots retain native lookup.');
            }
            Metadata::useClass(new ReflectionClass($facade));
            $result = $framework->generate();
            // Existing deployments may have loaded the facade base before activation.
            // Source calls remain native, so retaining that class is safe.
            $result['map'][$facade]['allow_loaded'] = true;
            $constants = '';
            foreach ($plans as $kind => $plan) {
                $constants .= 'public static ?bool $'.$kind.' = null; public const '.strtoupper($kind).' = '.var_export($plan, true).';';
            }
            $result['files']['FacadePlans.php'] = '<?php namespace Elide\\Generated; final class FacadePlans { '.$constants." }\n";

            return $result;
        } catch (LogicException|\ReflectionException $error) {
            $this->diagnostics[] = new Diagnostic('facades', 'fallback', '__callStatic', $error->getMessage());

            return ['files' => [], 'map' => []];
        }
    }
}
