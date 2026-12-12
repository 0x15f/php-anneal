<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Configuration;
use Elide\Diagnostic;
use Elide\Source\ApplicationMetadata;
use Elide\Source\Definition;
use Elide\Source\Index;
use Elide\Source\Metadata;
use Elide\Support\BuildStore;
use Elide\Support\Filesystem;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\PrettyPrinter\Standard;
use RuntimeException;

final class Compiler
{
    public const VERSION = '0.1.0-alpha.2-dev';

    public const FORMAT = 81;

    public function run(Configuration $config, bool $write = true, ?object $application = null): array
    {
        Metadata::reset();
        $files = Filesystem::files($config->root, $config->sources, $config->output);
        $index = new Index($files);
        $locations = [];
        foreach ($files as $path => $_) {
            $canonical = realpath($config->root.'/'.$path);
            if ($canonical === false) {
                throw new RuntimeException('Source disappeared during compilation.');
            }
            $locations[$path] = substr($canonical, strlen($config->root) + 1);
        }

        $diagnostics = [];
        if (in_array('release.immutable', $config->intrinsics, true)) {
            $diagnostics[] = new Diagnostic('release', 'compiled', 'release.immutable',
                'Explicit immutable filesystem contract: verify at deployment; generated activation skips file fingerprint scans.');
        }
        $stockHelpers = in_array('framework.stock-helpers', $config->intrinsics, true);
        if ($stockHelpers) {
            $diagnostics[] = new Diagnostic('framework', 'compiled', 'framework.stock-helpers', 'Explicit contract: owned SDK helper namespaces remain stock for the process lifetime; calls target global helpers directly.');
        }
        if (in_array('attributes.noop', $config->intrinsics, true) && ! in_array('container', $config->passes, true)) {
            throw new RuntimeException('attributes.noop requires the container pass.');
        }
        if (in_array('graphs.pure', $config->intrinsics, true) && ! in_array('graphs', $config->passes, true)) {
            throw new RuntimeException('graphs.pure requires the graphs pass.');
        }
        $generated = [];
        $metadata = $application === null ? ['classes' => [], 'registrations' => []] : ApplicationMetadata::capture($application);
        $classes = array_values(array_unique([...array_keys($index->classes), ...$config->classes, ...$metadata['classes']]));
        sort($classes);
        // Observe configuration literals before facade/helper rewrites replace their calls.
        $configurationFiles = ['files' => [], 'map' => []];
        if (in_array('config', $config->passes, true)) {
            $configuration = new ConfigCompiler;
            $configurationFiles = $configuration->compile($index->nodes, $config->root, $stockHelpers);
            $diagnostics = [...$diagnostics, ...$configuration->diagnostics];
        }
        $dependencyGraph = array_intersect(['resolution', 'graphs'], $config->passes) !== []
            ? (new DependencyGraph)->plan($classes, $metadata['registrations'], $config->root) : null;
        if (in_array('container', $config->passes, true)) {
            $container = new ContainerCompiler;
            $constructorClasses = $classes;
            if (in_array('graphs', $config->passes, true)) {
                $constructorClasses = array_values(array_unique([...$classes, ...array_filter(array_column($dependencyGraph['nodes'], 'concrete'), 'is_string')]));
                sort($constructorClasses);
            }
            if (in_array('http.middleware', $config->intrinsics, true)) {
                $constructorClasses = array_values(array_unique([...$constructorClasses, ...HttpRoots::classes()]));
                sort($constructorClasses);
            }
            $generated['BuildsServices.php'] = $container->compile($constructorClasses, $config->root, in_array('attributes.noop', $config->intrinsics, true), $stockHelpers);
            $diagnostics = [...$diagnostics, ...$container->diagnostics];
            $generated['Container.php'] = "<?php\n\nnamespace Elide\\Generated;\n\nclass Container extends \\Illuminate\\Container\\Container\n{\n    use BuildsServices;\n}\n";
            $generated['Application.php'] = "<?php\n\nnamespace Elide\\Generated;\n\nclass Application extends \\Illuminate\\Foundation\\Application\n{\n    use BuildsServices;\n}\n";
        }
        if (in_array('graphs.stages', $config->intrinsics, true) && ! in_array('graphs', $config->passes, true)) {
            throw new RuntimeException('The graphs.stages intrinsic requires the graphs pass.');
        }
        $pureGraphs = [];
        if (in_array('graphs', $config->passes, true)) {
            if (! isset($generated['BuildsServices.php'])) {
                throw new RuntimeException('The graphs pass requires the container pass.');
            }
            $graphs = new GraphCompiler;
            $factories = $graphs->compile($generated['BuildsServices.php'], $dependencyGraph, $config->root, $stockHelpers, in_array('graphs.stages', $config->intrinsics, true), in_array('graphs.pure', $config->intrinsics, true), in_array('graphs.instances', $config->intrinsics, true));
            $pureGraphs = $graphs->plans;
            $generated['BuildsServices.php'] = $factories['builds'];
            $generated['GraphFactories.php'] = $factories['factories'];
            foreach (['Container.php', 'Application.php'] as $file) {
                $generated[$file] = str_replace('use BuildsServices;', 'use GraphFactories; use BuildsServices;', $generated[$file]);
            }
            $diagnostics = [...$diagnostics, ...$graphs->diagnostics];
        }
        if (in_array('methods', $config->passes, true)) {
            $methods = new MethodCompiler;
            $generated['CallsServices.php'] = $methods->compile($classes, $config->root, $stockHelpers);
            $diagnostics = [...$diagnostics, ...$methods->diagnostics];
            if (isset($generated['Container.php'])) {
                $generated['Container.php'] = str_replace('use BuildsServices;', 'use BuildsServices, CallsServices;', $generated['Container.php']);
                $generated['Application.php'] = str_replace('use BuildsServices;', 'use BuildsServices, CallsServices;', $generated['Application.php']);
            } else {
                throw new RuntimeException('The methods pass currently requires the container pass.');
            }
        }
        if (in_array('resolution', $config->passes, true)) {
            if (! isset($generated['Container.php'])) {
                throw new RuntimeException('The resolution pass requires the container pass.');
            }
            $resolution = new ResolutionCompiler;
            $generated['ResolvesServices.php'] = $resolution->compile($config->root, $stockHelpers);
            $generated['Container.php'] = str_replace('use BuildsServices', 'use BuildsServices, ResolvesServices', $generated['Container.php']);
            $generated['Application.php'] = str_replace('use BuildsServices', 'use BuildsServices, ResolvesServices', $generated['Application.php']);
            $diagnostics = [...$diagnostics, ...$resolution->diagnostics];
        }
        if (in_array('controllers', $config->passes, true)) {
            $controllers = new ControllerCompiler;
            $generated['ControllerDispatcher.php'] = $controllers->compile($classes, $config->root);
            $diagnostics = [...$diagnostics, ...$controllers->diagnostics];
        }
        $proxies = [];
        $helperDefinitions = [];
        $serializerPlans = [];
        $eloquentMethods = [];
        $overlay = true;
        foreach ($index->conditional as $declaration) {
            $overlay = false;
            $diagnostics[] = new Diagnostic('source-overlay', 'fallback', $declaration['symbol'],
                'Conditional or nested declarations retain their original source loading.', $declaration['file'], $declaration['line']);
        }
        $finder = new NodeFinder;
        foreach ($index->nodes as $path => $nodes) {
            $unsafe = $finder->findFirst($nodes, static fn (Node $node) => $node instanceof Node\Expr\Include_ || $node instanceof Node\Expr\Eval_
                || $node instanceof Node\Stmt\HaltCompiler || ($node instanceof Node\Stmt\Class_ && $node->isAnonymous()));
            if ($unsafe !== null) {
                $overlay = false;
                $diagnostics[] = new Diagnostic('source-overlay', 'fallback', $unsafe->getType(),
                    'Source overlays are disabled for this build: include/eval/anonymous-class file identity needs deployment-level specialization.', $path, $unsafe->getStartLine());
            }
        }
        $receiverHints = new ReceiverHints($index->nodes);
        $printer = new Standard;
        $macros = new MacroCompiler;
        if ($overlay && in_array('macros', $config->passes, true)) {
            $macroNodes = [];
            foreach ($index->nodes as $path => $nodes) {
                $macroNodes[$locations[$path]] = $nodes;
            }
            $macros->discover($macroNodes, $index->classes, in_array('macros.static', $config->intrinsics, true));
            $diagnostics = [...$diagnostics, ...$macros->diagnostics];
        }
        $sourcePlans = [];
        foreach ($index->nodes as $path => $nodes) {
            $inventory = new MagicInventory($path);
            $nodes = (new NodeTraverser($inventory))->traverse($nodes);
            $diagnostics = [...$diagnostics, ...$inventory->diagnostics];
            if (! $overlay) {
                continue;
            }
            $nodes = (new NodeTraverser(clone $receiverHints, new SourceLocationPass($locations[$path])))->traverse($nodes);
            if ($macros->recipes !== []) {
                $macro = new MacroPass($macros->recipes, $path);
                $nodes = (new NodeTraverser($macro))->traverse($nodes);
                $diagnostics = [...$diagnostics, ...$macro->diagnostics];
            }
            if (in_array('helpers', $config->passes, true)) {
                $helpers = new HelperPass($path, $config->root);
                $nodes = (new NodeTraverser($helpers))->traverse($nodes);
                $diagnostics = [...$diagnostics, ...$helpers->diagnostics];
                $helperDefinitions += $helpers->definitions;
            }
            if (in_array('raw', $config->passes, true)) {
                $raw = new RawExpressionPass($path, in_array('db.raw', $config->intrinsics, true));
                $nodes = (new NodeTraverser($raw))->traverse($nodes);
                $diagnostics = [...$diagnostics, ...$raw->diagnostics];
            }
            if (in_array('facades', $config->passes, true)) {
                $facade = new FacadePass($path);
                $nodes = (new NodeTraverser($facade))->traverse($nodes);
                $diagnostics = [...$diagnostics, ...$facade->diagnostics];
                foreach ($facade->proxies as $name => $proxy) {
                    $proxies[$name]['class'] = $proxy['class'];
                    $proxies[$name]['methods'] = ($proxies[$name]['methods'] ?? []) + $proxy['methods'];
                }
            }
            if (in_array('eloquent', $config->passes, true)) {
                $eloquent = new EloquentPass($path);
                $nodes = (new NodeTraverser($eloquent))->traverse($nodes);
                $diagnostics = [...$diagnostics, ...$eloquent->diagnostics];
                $eloquentMethods += $eloquent->methods;
            }
            if (in_array('models', $config->passes, true)) {
                $models = new ModelPass($path, $stockHelpers);
                $nodes = (new NodeTraverser($models))->traverse($nodes);
                $diagnostics = [...$diagnostics, ...$models->diagnostics];
            }
            if (in_array('serializers', $config->passes, true)) {
                $serializers = array_intersect(['data.native', 'data.scope'], $config->intrinsics) !== [] ? new NativeSerializerPass($path, in_array('data.scope', $config->intrinsics, true))
                    : new SerializerPass($path, in_array('data.plain', $config->intrinsics, true));
                $nodes = (new NodeTraverser($serializers))->traverse($nodes);
                $diagnostics = [...$diagnostics, ...$serializers->diagnostics];
                if ($serializers instanceof NativeSerializerPass) {
                    $serializerPlans += $serializers->plans;
                }
            }
            $dependencies = [];
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\Class_::class) as $declaration) {
                if (! $declaration->getAttribute('elideStructural', false)) {
                    continue;
                }
                $reflection = new \ReflectionClass($declaration->namespacedName->toString());
                $dependencies += Definition::of($reflection, $config->root);
            }
            foreach ($dependencies as $name => $entry) {
                if (($entry['project'] ?? null) === $locations[$path]) {
                    unset($dependencies[$name]);
                }
            }
            if ($dependencies !== []) {
                ksort($dependencies);
                $sourcePlans['source/'.$path] = $dependencies;
                $diagnostics[] = new Diagnostic('source-overlay', 'compiled', $path,
                    'Injected methods require matching, already-loaded dependency definitions; cold or substituted dependencies load original source without early autoload.', $path, 1);
            }
            $generated['source/'.$path] = $printer->prettyPrintFile($nodes)."\n";
        }
        $scoped = in_array('data.scope', $config->intrinsics, true);
        $frameworkOverlays = ['map' => $configurationFiles['map'], 'files' => []];
        $generated += $configurationFiles['files'];
        if ($scoped) {
            $serializerFiles = ScopedSerializer::generate($serializerPlans, $config->root, $stockHelpers);
            $frameworkOverlays['map'] += $serializerFiles['map'];
            $generated += $serializerFiles['files'];
        } else {
            $generated += NativeSerializerPass::generate($serializerPlans, $config->root);
        }
        if (in_array('pipelines', $config->passes, true)) {
            $pipeline = new PipelineCompiler;
            $pipelineFiles = $pipeline->compile($classes, $config->root, $stockHelpers);
            $frameworkOverlays['map'] += $pipelineFiles['map'];
            $generated += $pipelineFiles['files'];
            $diagnostics = [...$diagnostics, ...$pipeline->diagnostics];
            $routerMiddleware = new RouterMiddlewareCompiler;
            $routerFiles = $routerMiddleware->compile($config->root, $stockHelpers);
            $frameworkOverlays['map'] += $routerFiles['map'];
            $generated += $routerFiles['files'];
            $diagnostics = [...$diagnostics, ...$routerMiddleware->diagnostics];
        }
        if (in_array('container', $config->passes, true)) {
            $callbacks = new ContainerCallbackCompiler;
            $callbackFiles = $callbacks->compile($config->root);
            $frameworkOverlays['map'] += $callbackFiles['map'];
            $generated += $callbackFiles['files'];
            $diagnostics = [...$diagnostics, ...$callbacks->diagnostics];
        }
        if (in_array('events', $config->passes, true)) {
            $events = new EventCompiler;
            $eventFiles = $events->compile($config->root, $stockHelpers);
            $frameworkOverlays['map'] += $eventFiles['map'];
            $generated += $eventFiles['files'];
            $diagnostics = [...$diagnostics, ...$events->diagnostics];
        }
        if (in_array('jobs', $config->passes, true)) {
            $bus = new BusCompiler;
            $busFiles = $bus->compile($classes, $config->root, $stockHelpers);
            $frameworkOverlays['map'] += $busFiles['map'];
            $generated += $busFiles['files'];
            $diagnostics = [...$diagnostics, ...$bus->diagnostics];
        }
        if (in_array('validators', $config->passes, true)) {
            $validators = new ValidatorCompiler;
            $validatorFiles = $validators->compile($config->root, $stockHelpers);
            $frameworkOverlays['map'] += $validatorFiles['map'];
            $generated += $validatorFiles['files'];
            $diagnostics = [...$diagnostics, ...$validators->diagnostics];
            $formRequests = new FormRequestCompiler;
            $formRequestFiles = $formRequests->compile($classes, $config->root);
            $frameworkOverlays['map'] += $formRequestFiles['map'];
            $generated += $formRequestFiles['files'];
            $diagnostics = [...$diagnostics, ...$formRequests->diagnostics];
            $parser = new ValidationRuleParserCompiler;
            $parserFiles = $parser->compile($config->root, $stockHelpers);
            $frameworkOverlays['map'] += $parserFiles['map'];
            $generated += $parserFiles['files'];
            $diagnostics = [...$diagnostics, ...$parser->diagnostics];
        }
        if (in_array('routes', $config->passes, true)) {
            $routes = new RouteCompiler;
            $routeFiles = $routes->compile($classes, $config->root, $stockHelpers);
            $frameworkOverlays['map'] += $routeFiles['map'];
            $generated += $routeFiles['files'];
            $diagnostics = [...$diagnostics, ...$routes->diagnostics];
        }
        if ($helperDefinitions !== []) {
            $generated['HelperGuards.php'] = HelperPass::generate($helperDefinitions);
        }
        $facades = new FacadeCompiler;
        $facadeFiles = $facades->compile($proxies, $config->root, in_array('managers', $config->passes, true), $stockHelpers);
        $frameworkOverlays['map'] += $facadeFiles['map'];
        $generated += $facadeFiles['files'];
        $diagnostics = [...$diagnostics, ...$facades->diagnostics];
        $generated['Facades.php'] = "<?php\nnamespace Elide\\Generated\\Facades;\n// Source facade calls retain their original PHP call site.\n";
        $generated['EloquentDispatch.php'] = EloquentPass::generate($eloquentMethods, $config->root);
        $generated['MacroDispatch.php'] = MacroPass::generate($macros->recipes, $config->root);
        $bodies = MacroPass::bodies($macros->recipes);
        foreach ($bodies['map'] as $trait => $_) {
            if (isset($index->symbols[$trait])) {
                throw new RuntimeException('Generated macro trait conflicts with application source: '.$trait);
            }
        }
        $generated += $bodies['files'];
        foreach ($index->symbols as $class => $location) {
            if ($overlay && (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false))) {
                $owner = (new \ReflectionClass($class))->getFileName();
                if ($owner !== realpath($config->root.'/'.$location['file'])) {
                    throw new RuntimeException('Loaded declaration does not match indexed source ownership: '.$class);
                }
            }
        }
        // Build a class map from source ownership, not instantiated objects.
        $map = [];
        $origins = [];
        $composer = is_file($config->root.'/composer.json')
            ? json_decode(file_get_contents($config->root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR) : [];
        $eager = $composer['autoload']['files'] ?? [];
        foreach ($index->symbols as $class => $location) {
            if (! $overlay) {
                continue;
            }
            if (in_array($location['file'], $eager, true)) {
                $diagnostics[] = new Diagnostic('autoload', 'fallback', $class,
                    'Composer eagerly loads this file before generated class mapping can replace it.', $location['file'], $location['line']);

                continue;
            }
            $map[$class] = 'source/'.$location['file'];
            $origins[$map[$class]] = $locations[$location['file']];
        }
        ksort($map);
        ksort($origins);
        $release = in_array('release.immutable', $config->intrinsics, true) ? [
            'compiler' => self::VERSION, 'format' => self::FORMAT, 'php' => PHP_VERSION, 'int_size' => PHP_INT_SIZE,
            'location' => hash('sha256', $config->root),
            'project_depth' => $this->projectDepth($config),
            'intrinsics' => ['release.immutable'],
        ] : null;
        $controllerDefinition = in_array('controllers', $config->passes, true)
            ? Definition::of(new \ReflectionClass('Illuminate\\Routing\\ControllerDispatcher'), $config->root) : [];
        $generated['autoload.php'] = $this->autoload($map, in_array('container', $config->passes, true), in_array('resolution', $config->passes, true), in_array('graphs', $config->passes, true), in_array('methods', $config->passes, true), in_array('controllers', $config->passes, true), $release, $origins, $sourcePlans, $controllerDefinition, $bodies['map'], $helperDefinitions !== [], $serializerPlans !== [], $frameworkOverlays['map'], $scoped);
        $generated['.gitignore'] = "*\n";
        usort($diagnostics, static fn (Diagnostic $a, Diagnostic $b) => [$a->file, $a->line, $a->pass, $a->symbol] <=> [$b->file, $b->line, $b->pass, $b->symbol]);
        $inputs = array_map(static fn ($source) => hash('sha256', $source), $files);
        $provenance = Metadata::provenance($config->root, $inputs);
        foreach ([$config->configFile, ...($application === null ? [] : [$config->bootstrap ?? 'bootstrap/app.php'])] as $file) {
            if ($file !== null && is_file($config->root.'/'.$file)) {
                $provenance['files'][$file] = hash_file('sha256', $config->root.'/'.$file);
            }
        }
        ksort($provenance['files']);
        $hashes = array_map(static fn ($source) => hash('sha256', $source), $generated);
        ksort($hashes);
        $framework = $this->framework($config->root);
        $manifest = [
            'compiler' => self::VERSION,
            'format' => self::FORMAT,
            'php' => PHP_VERSION, 'int_size' => PHP_INT_SIZE,
            'location' => hash('sha256', $config->root),
            'framework' => $framework['hashes'],
            'framework_sources' => $framework['sources'],
            'framework_overlays' => $frameworkOverlays['map'],
            'provenance' => $provenance,
            'project_depth' => $this->projectDepth($config),
            'composer' => is_file($config->root.'/composer.json') ? hash_file('sha256', $config->root.'/composer.json') : null,
            'lock' => is_file($config->root.'/composer.lock') ? hash_file('sha256', $config->root.'/composer.lock') : null,
            'passes' => $config->passes,
            'intrinsics' => $config->intrinsics,
            'registrations' => $metadata['registrations'],
            'dependency_graph' => $dependencyGraph,
            'pure_graphs' => $pureGraphs,
            'inputs' => $inputs,
            'sources' => $config->sources,
            'output' => $config->output,
            'artifacts' => $hashes,
            'diagnostics' => $diagnostics,
        ];
        if ($write) {
            BuildStore::publish($config->root, $config->output, $generated, $manifest);
        }

        return $manifest;
    }

    private function projectDepth(Configuration $config): int
    {
        $ancestor = Filesystem::within($config->root, $config->output);
        $tail = [];
        while (! file_exists($ancestor) && ! is_link($ancestor)) {
            $component = basename($ancestor);
            if ($component !== '' && $component !== '.') {
                array_unshift($tail, $component);
            }
            $ancestor = dirname($ancestor);
        }
        $resolved = realpath($ancestor);
        if ($resolved === false) {
            throw new RuntimeException('Cannot resolve output directory.');
        }
        $target = $resolved.($tail === [] ? '' : '/'.implode('/', $tail));
        $prefix = rtrim($config->root, '/').'/';
        if ($target === $config->root || ! str_starts_with($target, $prefix)) {
            throw new RuntimeException('Output must be a directory inside the project root.');
        }

        return count(explode('/', substr($target, strlen($prefix))));
    }

    private function framework(string $root): array
    {
        $hashes = $sources = [];
        foreach (['Illuminate\\Container\\Container', 'Illuminate\\Container\\BoundMethod', 'Illuminate\\Database\\Eloquent\\Builder',
            'Illuminate\\Database\\Eloquent\\Model', 'Illuminate\\Database\\Eloquent\\Concerns\\HasAttributes',
            'Illuminate\\Database\\DatabaseManager', 'Illuminate\\Cache\\CacheManager',
            'Illuminate\\Routing\\ControllerDispatcher', 'Illuminate\\Routing\\Controller', 'Illuminate\\Routing\\ResolvesRouteDependencies',
            'Illuminate\\Support\\Facades\\Facade', 'Illuminate\\Pipeline\\Pipeline', 'Illuminate\\Routing\\Pipeline', 'Illuminate\\Events\\Dispatcher', 'Illuminate\\Bus\\Dispatcher', 'Illuminate\\Validation\\Validator', 'Spatie\\LaravelData\\Data',
            'Spatie\\LaravelData\\Concerns\\TransformableData', 'Spatie\\LaravelData\\Concerns\\ContextableData',
            'Spatie\\LaravelData\\Concerns\\AppendableData', 'Spatie\\LaravelData\\Resolvers\\TransformedDataResolver'] as $class) {
            if (class_exists($class) || trait_exists($class)) {
                $file = (new \ReflectionClass($class))->getFileName();
                $hashes[$class] = hash_file('sha256', $file);
                $sources[$class] = str_starts_with($file, $root.'/') ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file];
            }
        }

        return ['hashes' => $hashes, 'sources' => $sources];
    }

    private function autoload(array $map, bool $container, bool $resolution, bool $graphs, bool $methods, bool $controllers, ?array $release, array $origins, array $sourcePlans, array $controllerDefinition, array $bodyTraits, bool $helpers, bool $serializers, array $frameworkOverlays, bool $scopedSerializers): string
    {
        return "<?php\n\n// Cold files use overlays; already-loaded original files retain native source. Runtime services remain dynamic.\n(static function (): void {\n".
            ($release === null ? '\\Elide\\Runtime\\Artifact::activate(__DIR__, autoloadFramework: '.($frameworkOverlays === [] ? 'true' : 'false').');'
                : '\\Elide\\Runtime\\Artifact::activateImmutable(__DIR__, '.var_export($release, true).');')."\n".
            '$map = '.var_export($map, true).";\n".
            '$origins = '.var_export($origins, true).";\n".
            '$native = [];'."\n".
            'foreach ($map as $class => $file) {'."\n".
            '    if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {'."\n".
            '        if ((new \\ReflectionClass($class))->getFileName() !== \\realpath(\\Elide\\Generated\\PROJECT_ROOT.\'/\'.$origins[$file])) {'."\n".
            '            throw new \\RuntimeException(\'Loaded application declaration does not match original source ownership.\');'."\n        }\n".
            '        $native[$file] = true;'."\n    }\n}\n".
            'foreach ($map as $class => $file) { if (isset($native[$file])) { unset($map[$class]); } }'."\n".
            '\\Elide\\Runtime\\DefinitionPlan::sources($origins, __DIR__, \\Elide\\Generated\\PROJECT_ROOT, $native);'."\n".
            '\\Elide\\Runtime\\DefinitionPlan::compilerTraits('.var_export($bodyTraits, true).', __DIR__);'."\n".
            ($frameworkOverlays !== [] ? '\\Elide\\Runtime\\FrameworkOverlay::install('.var_export($frameworkOverlays, true).', __DIR__);'."\n" : '').
            ($serializers && $scopedSerializers ? 'require_once __DIR__.\'/SerializerPlans.php\';'."\n" : '').
            (isset($frameworkOverlays['Illuminate\\Pipeline\\Pipeline']) ? 'require_once __DIR__.\'/PipelinePlans.php\';'."\n" : '').
            (isset($frameworkOverlays['Illuminate\\Bus\\Dispatcher']) ? 'require_once __DIR__.\'/BusPlans.php\';'."\n" : '').
            (isset($frameworkOverlays['Illuminate\\Config\\Repository']) ? 'require_once __DIR__.\'/ConfigPlans.php\';'."\n" : '').
            (isset($frameworkOverlays['Illuminate\\Support\\Facades\\Facade']) ? 'require_once __DIR__.\'/FacadePlans.php\';'."\n" : '').
            ($serializers && ! $scopedSerializers ? 'require_once __DIR__.\'/SerializerPlans.php\'; require_once __DIR__.\'/SerializerTransform.php\'; require_once __DIR__.\'/SerializerExecute.php\'; require_once __DIR__.\'/SerializerFields.php\';'."\n" : '').
            ($helpers ? 'require_once __DIR__.\'/HelperGuards.php\';'."\n" : '').
            'require_once __DIR__.\'/Facades.php\';'."\n".
            'require_once __DIR__.\'/EloquentDispatch.php\';'."\n".
            'require_once __DIR__.\'/MacroDispatch.php\';'."\n".
            ($container ? 'require_once __DIR__.\'/BuildsServices.php\';'."\n" : '').
            ($graphs ? 'require_once __DIR__.\'/GraphFactories.php\';'."\n" : '').
            ($resolution ? 'require_once __DIR__.\'/ResolvesServices.php\';'."\n" : '').
            ($methods ? 'require_once __DIR__.\'/CallsServices.php\';'."\n" : '').
            ($controllers ? 'if (! \\Elide\\Runtime\\DefinitionPlan::accepts(\\Illuminate\\Routing\\ControllerDispatcher::class, '.var_export($controllerDefinition, true).')) {'."\n".
                '    throw new \\RuntimeException(\'Generated controller dispatcher requires its compiled framework definition.\');'."\n}\n".
                'require_once __DIR__.\'/ControllerDispatcher.php\';'."\n" : '').
            '$plans = '.var_export($sourcePlans, true).";\n".
            'spl_autoload_register(static function (string $class) use ($map, $plans): void {'."\n".
            '    if (isset($map[$class])) { \\Elide\\Runtime\\DefinitionPlan::load($map[$class], $plans[$map[$class]] ?? [], __DIR__); }'."\n".
            ($container ? '    elseif ($class === \'Elide\\Generated\\Container\') { require_once __DIR__.\'/Container.php\'; }'."\n".
                '    elseif ($class === \'Elide\\Generated\\Application\') { require_once __DIR__.\'/Application.php\'; }'."\n" : '').
            '}, true, true);'."\n})();\n";
    }
}
