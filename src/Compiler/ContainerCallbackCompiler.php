<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use LogicException;
use PhpParser\Node;
use ReflectionClass;

/** A surgical SDK-body prefix preserves native closure source ranges and helper binding. */
final class ContainerCallbackCompiler
{
    public array $diagnostics = [];

    /** @param null|list<Node\Stmt> $resolveBody A separately source-proved resolver recipe. */
    public function compile(string $root, ?array $resolveBody = null, bool $callbacks = true): array
    {
        $class = 'Illuminate\\Container\\Container';
        $empty = ['files' => [], 'map' => []];
        if (! $callbacks && $resolveBody === null) {
            return $empty;
        }
        try {
            // Reuse declaration-purity validation, without qualifying untouched SDK helpers.
            $framework = new FrameworkClass($class, $root, 'framework/Container.php');
            if ($callbacks) {
                foreach (self::PROTOCOLS as $name => $source) {
                    $method = $framework->declaration->getMethod($name);
                    if ($method === null || ! NativeMethod::matches($method, $source)) {
                        throw new LogicException('Installed container callback protocol is unsupported.');
                    }
                }
            }
            $reflection = new ReflectionClass($class);
            $file = $reflection->getFileName();
            if ($file === false) {
                throw new LogicException('Container callback source is unavailable.');
            }
            Metadata::useClass($reflection);
            $definition = var_export(Definition::of($reflection, $root), true);
            $prefix = 'static $__elideCallbackPolicies = [];'.
                'if (($__elideCallbackPolicies[$this::class] ??= \\Elide\\Runtime\\ContainerCallbackPolicy::accepts($this, '.$definition.'))'.
                ' && ('.GraphCallbackRecipe::condition('$abstract').')) { return; } ';
            $original = str_starts_with($file, $root.'/') ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file];
            $traits = [];
            foreach ($framework->declaration->stmts as $statement) {
                if ($statement instanceof Node\Stmt\TraitUse) {
                    foreach ($statement->traits as $trait) {
                        $traits[] = $trait->toString();
                    }
                }
            }
            $interfaces = array_map(static fn ($interface) => $interface->toString(), $framework->declaration->implements);
            $guard = '\\Elide\\Runtime\\FrameworkOverlay::prepare('.var_export($class, true).', '.var_export($original, true).', '.var_export($traits, true).', '.$definition.', '.var_export($interfaces, true).')';
            $source = MethodBodySource::render($file, $class, bodies: $resolveBody === null ? [] : ['resolve' => $resolveBody],
                prefixes: $callbacks ? ['fireResolvingCallbacks' => $prefix] : [], guard: $guard);
            if ($callbacks) {
                $this->diagnostics[] = new Diagnostic('container-callbacks', 'compiled', $class.'::fireResolvingCallbacks',
                    'Live irrelevant callback maps skip empty dispatch frames; matches, overrides, hooks and preloaded SDK declarations retain native behavior.');
            }
            if ($resolveBody !== null) {
                $this->diagnostics[] = new Diagnostic('container-resolver', 'compiled', $class.'::resolve',
                    'The separately verified resolver body keeps native declaration and closure source ranges.');
            }

            return ['files' => ['framework/Container.php' => $source], 'map' => [$class => ['file' => 'framework/Container.php', 'original' => $original, 'allow_loaded' => true]]];
        } catch (LogicException|\ReflectionException $error) {
            $this->diagnostics[] = new Diagnostic('container-callbacks', 'fallback', $class.'::fireResolvingCallbacks', $error->getMessage());

            return $empty;
        }
    }

    private const PROTOCOLS = [
        'fireResolvingCallbacks' => 'protected function fireResolvingCallbacks($abstract, $object) { $this->fireCallbackArray($object, $this->globalResolvingCallbacks); $this->fireCallbackArray($object, $this->getCallbacksForType($abstract, $object, $this->resolvingCallbacks)); $this->fireAfterResolvingCallbacks($abstract, $object); }',
        'fireAfterResolvingCallbacks' => 'protected function fireAfterResolvingCallbacks($abstract, $object) { $this->fireCallbackArray($object, $this->globalAfterResolvingCallbacks); $this->fireCallbackArray($object, $this->getCallbacksForType($abstract, $object, $this->afterResolvingCallbacks)); }',
        'getCallbacksForType' => 'protected function getCallbacksForType($abstract, $object, array $callbacksPerType) { $results = []; foreach ($callbacksPerType as $type => $callbacks) { if ($type === $abstract || $object instanceof $type) { $results = array_merge($results, $callbacks); } } return $results; }',
        'fireCallbackArray' => 'protected function fireCallbackArray($object, array $callbacks) { foreach ($callbacks as $callback) { $callback($object, $this); } }',
    ];
}
