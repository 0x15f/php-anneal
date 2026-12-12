<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Compiler\ValidationResultRecipe;
use Elide\Compiler\ValidationSuccessRecipe;
use Elide\Configuration;
use Elide\Project;
use Elide\Runtime\Artifact;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;

$smoke = in_array('--smoke', $argv, true);
$exportFixture = in_array('--export-fixture', $argv, true);
$retainFixture = false;
$confirm = null;
$requests = null;
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--requests=')) {
        if ($requests !== null) {
            throw new InvalidArgumentException('Select one timed request count.');
        }
        $requests = filter_var(substr($argument, strlen('--requests=')), FILTER_VALIDATE_INT);
        if ($requests === false || $requests < 1) {
            throw new InvalidArgumentException('Timed requests must be a positive integer.');
        }
    }
    if (str_starts_with($argument, '--confirm=')) {
        if ($confirm !== null) {
            throw new InvalidArgumentException('Select one confirmation mode.');
        }
        $confirm = substr($argument, strlen('--confirm='));
    }
}
$requests ??= $smoke ? 3 : 1800;
$resolution = in_array('--resolution', $argv, true);
$cached = in_array('--cached-graphs', $argv, true);
$assignments = in_array('--assignment-graphs', $argv, true);
$pure = $cached || $assignments || in_array('--pure-graphs', $argv, true);
$stages = $pure || in_array('--graph-stages', $argv, true);
$graphs = $stages || in_array('--graphs', $argv, true);
if ($graphs && $resolution) {
    throw new InvalidArgumentException('Benchmark graphs and resolution separately.');
}
$trials = $smoke ? 1 : ($cached ? 9 : ($stages ? 6 : ($graphs ? 5 : 4)));
$root = sys_get_temp_dir().'/elide-application-benchmark-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    mkdir($root.'/bootstrap/cache', 0700, true);
    mkdir($root.'/storage/framework/views', 0700, true);
    mkdir($root.'/storage/logs', 0700, true);
    Filesystem::write($root.'/composer.json', '{"name":"demo/application"}');
    $workload = <<<'SOURCE'
<?php
namespace ApplicationBenchmark;
interface Port { public function value(): int; }
class Leaf implements Port { public function value(): int { return 2; } }
class Branch { public function __construct(public Port $leaf) {} }
class Graph { public function __construct(public Port $leaf, public Branch $branch) {} public function value(): int { return $this->leaf->value() + $this->branch->leaf->value(); } }
class NestedGraph { public int $observed; public function __construct(public Graph $graph) { $this->observed = $graph->value(); } }
class Scope { public function __construct(public int $value) {} }
class Hop { public function __construct(public Port $leaf) {} public function handle($request, $next, $increment = '1') { $request->attributes->set('hops', $request->attributes->get('hops', 0) + (int) $increment); return $next($request); } }
class Payload { public function __construct(public int $value) {} }
class Listener { public function __construct(public Port $leaf) {} public function handle(Payload $payload) { return $payload->value + $this->leaf->value(); } }
class Job { public function __construct(public int $value) {} public function handle(Port $leaf) { return $this->value + $leaf->value(); } }
class Input extends \Illuminate\Foundation\Http\FormRequest { public function authorize(): bool { return true; } public function rules(): array { return ['name' => 'required|string|min:2|max:30', 'items' => 'required|array', 'items.*.count' => 'required|integer|min:1']; } }
class Endpoint extends \Illuminate\Routing\Controller {
    public function __invoke(Input $request, Graph $graph, Scope $scope, \Illuminate\Contracts\Bus\Dispatcher $bus, \Illuminate\Contracts\Events\Dispatcher $events): array {
        return ['name' => $request->validated('name'), 'counts' => array_column($request->validated('items'), 'count'), 'graph' => $graph->value(), 'scope' => $scope->value, 'hops' => $request->attributes->get('hops'), 'job' => $bus->dispatchNow(new Job($scope->value)), 'event' => $events->dispatch(new Payload($scope->value))];
    }
}
SOURCE;
    if ($assignments) {
        $workload = str_replace('public function __construct(public Port $leaf) {}', 'public Port $leaf; public function __construct(Port $leaf) { $this->leaf = $leaf; }', $workload);
        $workload = str_replace('public function __construct(public Port $leaf, public Branch $branch) {}', 'public Port $leaf; public Branch $branch; public function __construct(Port $leaf, Branch $branch) { $this->leaf = $leaf; $this->branch = $branch; }', $workload);
    }
    Filesystem::write($root.'/app/Workload.php', $workload);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'ApplicationBenchmark\\\\\')) { require_once __DIR__.\'/../app/Workload.php\'; } });');
    $passes = ['container', 'methods', 'controllers', 'routes', 'pipelines', 'events', 'jobs', 'validators'];
    if ($resolution) {
        $passes[] = 'resolution';
    }
    if ($graphs) {
        $passes[] = 'graphs';
    }
    $compiledModes = ['guarded' => [], 'stock' => ['framework.stock-helpers'], 'immutable' => ['framework.stock-helpers', 'release.immutable']];
    if ($graphs) {
        $compiledModes = ['constructors' => [], ...$compiledModes];
    }
    if ($stages) {
        $compiledModes['stages'] = ['framework.stock-helpers', 'graphs.stages'];
    }
    if ($pure) {
        $compiledModes['pure'] = ['framework.stock-helpers', 'graphs.stages', 'graphs.pure'];
    }
    if ($cached) {
        $compiledModes['instances'] = ['framework.stock-helpers', 'graphs.stages', 'graphs.pure', 'graphs.instances'];
        $compiledModes['di-only'] = $compiledModes['instances'];
    }
    foreach ($compiledModes as $mode => $intrinsics) {
        $intrinsics[] = 'http.middleware';
        $modePasses = $mode === 'di-only' ? ['container', 'graphs'] : ($mode === 'constructors' ? array_values(array_diff($passes, ['graphs'])) : $passes);
        $config = new Configuration($root, output: '.elide-'.$mode, passes: $modePasses, intrinsics: $intrinsics);
        Project::load($config, false);
        $metadata = null;
        if ($graphs && $mode !== 'constructors') {
            $metadata = new Container;
            $metadata->bind('ApplicationBenchmark\\Port', 'ApplicationBenchmark\\Leaf');
        }
        (new Compiler)->run($config, application: $metadata);
        // The immutable mode must satisfy deployment verification before its small runtime header.
        Artifact::verify($root.'/.elide-'.$mode);
    }
    Filesystem::write($root.'/run.php', '<?php const ELIDE_BENCHMARK_VALIDATION_EXPECTED = '.var_export(ValidationSuccessRecipe::supported(), true).";\nconst ELIDE_BENCHMARK_VALIDATION_RESULTS_EXPECTED = ".var_export(ValidationResultRecipe::supported(), true).";\n".<<<'SOURCE'
$start = hrtime(true);
require __DIR__.'/vendor/autoload.php';
$mode = $argv[1];
$smoke = $argv[2] === 'smoke';
$requests = (int) ($argv[6] ?? ($smoke ? 3 : 1800));
$resolution = $argv[3] === 'resolution';
$graphs = $argv[4] === 'graphs' && $mode !== 'constructors';
$stockHelpers = !in_array($mode, ['native', 'guarded', 'constructors'], true);
$cached = $argv[5] === 'cached';
$activationStart = hrtime(true);
if ($mode !== 'native') { require __DIR__.'/.elide-'.$mode.'/autoload.php'; }
$activation = hrtime(true) - $activationStart;
$type = $mode === 'native' ? \Illuminate\Foundation\Application::class : \Elide\Generated\Application::class;
$app = $type::configure(basePath: __DIR__)->withRouting(using: static function () {
    \Illuminate\Support\Facades\Route::post('/bench', \ApplicationBenchmark\Endpoint::class)->middleware(\ApplicationBenchmark\Hop::class.':2');
})->withMiddleware(function ($middleware) { $middleware->append(\ApplicationBenchmark\Hop::class); $middleware->validateCsrfTokens(except: ['bench']); })->withExceptions()->create();
$app->bind(\ApplicationBenchmark\Port::class, \ApplicationBenchmark\Leaf::class);
if ($cached) { $app->instance(\ApplicationBenchmark\Port::class, new \ApplicationBenchmark\Leaf); }
$sequence = 0;
$app->scoped(\ApplicationBenchmark\Scope::class, static function () use (&$sequence) { return new \ApplicationBenchmark\Scope(++$sequence); });
$app->make('events')->listen(\ApplicationBenchmark\Payload::class, \ApplicationBenchmark\Listener::class);
if ($mode !== 'native' && $mode !== 'di-only') { $app->bind(\Illuminate\Routing\Contracts\ControllerDispatcher::class, \Elide\Generated\ControllerDispatcher::class); }
$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$setup = hrtime(true) - $start;
$hash = hash_init('sha256');
$expected = 0;
$cycle = static function () use ($app, $kernel, $hash, &$expected) {
    $start = hrtime(true);
    $request = \Illuminate\Http\Request::create('/bench', 'POST', ['name' => ' Example ', 'items' => [['count' => 1], ['count' => 2], ['count' => 3]]], server: ['HTTP_ACCEPT' => 'application/json']);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response); $app->forgetScopedInstances();
    $elapsed = hrtime(true) - $start;
    $expected++;
    $body = $response->getContent(); $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    if ($response->getStatusCode() !== 200 || $data !== ['name' => 'Example', 'counts' => [1, 2, 3], 'graph' => 4, 'scope' => $expected, 'hops' => 3, 'job' => $expected + 2, 'event' => [$expected + 2]]) { throw new RuntimeException('HTTP correctness or scope reset failed: '.$body); }
    hash_update($hash, $body);
    return $elapsed;
};
$pureReady = null;
$cachedReady = null;
$constructorReady = null;
$methodReady = null;
$graphReady = null;
$validationReady = null;
$validationResultsReady = null;
$pureCallbacks = [];
$cold = $cycle();
for ($i = 0; $i < ($smoke ? 8 : 1024); $i++) { $cycle(); }
if ($mode !== 'native') {
    foreach (['Illuminate\\Routing\\Controller' => 'Controller.php', 'Illuminate\\Routing\\ControllerDispatcher' => 'ControllerDispatcher.php', 'Illuminate\\Pipeline\\Pipeline' => 'Pipeline.php', 'Illuminate\\Events\\Dispatcher' => 'Dispatcher.php', 'Illuminate\\Bus\\Dispatcher' => 'BusDispatcher.php', 'Illuminate\\Validation\\Validator' => 'Validator.php'] as $class => $file) {
        $owner = (new ReflectionClass($class))->getFileName();
        if ($mode === 'di-only') {
            if (str_contains($owner, '/.elide-')) { throw new RuntimeException('DI-only control unexpectedly activated an SDK overlay: '.$class); }
        } elseif ($owner !== __DIR__.'/.elide-'.$mode.'/framework/'.$file) { throw new RuntimeException('Combined SDK pass did not activate: '.$class); }
    }
    if ($mode !== 'di-only' && ELIDE_BENCHMARK_VALIDATION_RESULTS_EXPECTED) {
        $validationResultsReady = ((new ReflectionMethod(\Illuminate\Validation\Validator::class, 'validated'))->getStaticVariables()['__elide_sdk'] ?? null) === true;
        if (!$validationResultsReady) { throw new RuntimeException('Validated result recipe did not activate during HTTP warmup.'); }
    }
    if ($mode !== 'di-only' && ELIDE_BENCHMARK_VALIDATION_EXPECTED) {
        $validator = $app->make('validator')->make(['name' => 'Example', 'items' => [1, 2, 3]], ['name' => 'required|string|min:2|max:30', 'items' => 'required|array']);
        $validationReady = method_exists($validator, '__elide_builtinSuccess') && (new ReflectionMethod($validator, '__elide_builtinSuccess'))->invoke($validator);
        if (!$validationReady) { throw new RuntimeException('Builtin validation success protocol did not activate.'); }
    }
    if ($resolution) {
        $resolutionPolicies = (new ReflectionClass($app))->getStaticPropertyValue('__elideResolutionPolicies');
        if (($resolutionPolicies[$app::class] ?? null) !== true) { throw new RuntimeException('Specialized service resolution did not activate.'); }
    }
    if ($graphs && $stockHelpers) {
        if (\Elide\Generated\GraphDefinition::POLICY['inline_stages'] !== in_array($mode, ['stages', 'pure', 'instances', 'di-only'], true)) { throw new RuntimeException('SDK graph stage control did not activate.'); }
        $graphPolicies = (new ReflectionClass($app))->getStaticPropertyValue('__elideGraphPolicies');
        $recipes = (new ReflectionClass(\Elide\Runtime\BindingRecipe::class))->getStaticPropertyValue('recipes');
        $binding = $app->getBindings()[\ApplicationBenchmark\Port::class]['concrete'];
        if (($graphPolicies[$app::class] ?? null) !== true || (!$cached && ($recipes[$binding] ?? null) !== [\ApplicationBenchmark\Port::class, \ApplicationBenchmark\Leaf::class])) { throw new RuntimeException('Executable graph binding recipe did not activate.'); }
        $graphReady = true;
    }
    if ($mode === 'pure') {
        $pureMethod = '__elidePure_'.substr(hash('sha256', \ApplicationBenchmark\Graph::class), 0, 20);
        if (! method_exists($app, $pureMethod)) { throw new RuntimeException('Pure graph plan was not emitted.'); }
        $pureReady = (new ReflectionMethod($app, $pureMethod))->invoke($app) instanceof \ApplicationBenchmark\Graph;
        if (! $pureReady && ! $cached) {
            foreach (['globalBeforeResolvingCallbacks', 'beforeResolvingCallbacks', 'globalResolvingCallbacks', 'resolvingCallbacks', 'globalAfterResolvingCallbacks', 'afterResolvingCallbacks'] as $property) {
                $pureCallbacks[$property] = array_keys((new ReflectionProperty($app, $property))->getValue($app));
            }
            throw new RuntimeException('Reference pure graph did not activate: '.json_encode($pureCallbacks));
        }
    }
    if (in_array($mode, ['instances', 'di-only'], true)) {
        $branchMethod = '__elideCached_'.substr(hash('sha256', \ApplicationBenchmark\Branch::class), 0, 20);
        $rootMethod = '__elideMixed_'.substr(hash('sha256', \ApplicationBenchmark\Graph::class), 0, 20);
        $cachedReady = ['branch' => (new ReflectionMethod($app, $branchMethod))->invoke($app) instanceof \ApplicationBenchmark\Branch,
            'root' => (new ReflectionMethod($app, $rootMethod))->invoke($app) instanceof \ApplicationBenchmark\Graph];
        if (!$cachedReady['branch'] || !$cachedReady['root']) { throw new RuntimeException('Recursive cached dependency graph did not activate.'); }
    }
    if ($stockHelpers) {
        $policy = (new ReflectionClass($app))->getStaticPropertyValue('__elideBuildCallbacks');
        if (($policy[$app::class] ?? null) !== true) { throw new RuntimeException('Constructor plans did not activate.'); }
        $constructorReady = true;
        if ($mode !== 'di-only') {
            $calls = (new ReflectionClass($app))->getStaticPropertyValue('__elideCallCallbacks');
            if (($calls[$app::class] ?? null) !== true) { throw new RuntimeException('Method plans did not activate.'); }
            $methodReady = true;
        }
    } else {
        foreach (['build', 'call'] as $method) {
            if ((new ReflectionMethod($app, $method))->getDeclaringClass()->getName() !== \Illuminate\Container\Container::class) { throw new RuntimeException('Ordinary helper mode must inherit native SDK '.$method.'.'); }
        }
        $constructorReady = false;
        $methodReady = false;
        if ($graphs) {
            if (class_exists('Elide\\Generated\\GraphDefinition', false)) { throw new RuntimeException('Ordinary helper mode unexpectedly activated generated graph factories.'); }
            $graphReady = false;
        }
    }
    if ($mode !== 'di-only' && ((\Elide\Generated\PipelinePlans::$accepted[\ApplicationBenchmark\Hop::class] ?? null) !== true || (\Elide\Generated\BusPlans::$accepted[\ApplicationBenchmark\Job::class] ?? null) !== true)) { throw new RuntimeException('Combined application plans did not activate.'); }
    $accepted = (new ReflectionClass(\Elide\Runtime\DefinitionPlan::class))->getStaticPropertyValue('accepted');
    foreach ($stockHelpers ? [\ApplicationBenchmark\Graph::class, \ApplicationBenchmark\Endpoint::class] : [\ApplicationBenchmark\Endpoint::class] as $class) {
        if (($accepted[$class] ?? null) !== true) { throw new RuntimeException('Application definition guard rejected a timed target: '.$class); }
    }
}
$samples = [];
for ($i = 0; $i < $requests; $i++) { $samples[] = $cycle(); }
$di = [];
$rootBuilds = 0;
$rootBuildCallbacks = null;
$cachedPort = $cached ? $app->make(\ApplicationBenchmark\Port::class) : null;
foreach (['transient', 'nested', 'root-build', 'singleton'] as $kind) {
    if ($kind === 'root-build') {
        $app->singleton(\ApplicationBenchmark\Graph::class);
        $app->afterResolving(\ApplicationBenchmark\Graph::class, static function () use (&$rootBuilds) { $rootBuilds++; });
        if ($mode === 'pure' && !$cached && ! (new ReflectionMethod($app, $pureMethod))->invoke($app) instanceof \ApplicationBenchmark\Graph) {
            throw new RuntimeException('Root policy graph did not activate.');
        }
    }
    if ($kind === 'singleton') { $app->singleton(\ApplicationBenchmark\Graph::class); $shared = $app->make(\ApplicationBenchmark\Graph::class); }
    $iterations = $smoke ? 3 : 5000;
    for ($round = 0; $round < ($smoke ? 1 : 9); $round++) {
        $before = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) { if ($kind === 'root-build') { $app->forgetInstance(\ApplicationBenchmark\Graph::class); } $graph = $app->make($kind === 'nested' ? \ApplicationBenchmark\NestedGraph::class : \ApplicationBenchmark\Graph::class); }
        $di[$kind][] = (hrtime(true) - $before) / $iterations;
        if (($kind === 'nested' ? $graph->observed : $graph->value()) !== 4 || ($kind === 'singleton' && $graph !== $shared)) { throw new RuntimeException('Application DI value or singleton identity changed.'); }
        $actual = $kind === 'nested' ? $graph->graph : $graph;
        if ($cached && ($actual->leaf !== $cachedPort || $actual->branch->leaf !== $cachedPort)) { throw new RuntimeException('Cached dependency identity changed across the nested graph.'); }
        unset($actual);
    }
    if ($kind === 'root-build') {
        $rootBuildCallbacks = $rootBuilds;
        if ($rootBuilds !== ($smoke ? 1 : 9) * $iterations) { throw new RuntimeException('Root callbacks did not run once per construction.'); }
    }
    sort($di[$kind]);
}
sort($samples); $count = count($samples);
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
$usage = function_exists('getrusage') ? getrusage() : [];
$rss = isset($usage['ru_maxrss']) ? $usage['ru_maxrss'] / (PHP_OS_FAMILY === 'Darwin' ? 1048576 : 1024) : null;
echo json_encode(['mode' => $mode, 'constructor_ready' => $constructorReady, 'method_ready' => $methodReady, 'graph_ready' => $graphReady, 'validation_success_ready' => $validationReady, 'validation_results_ready' => $validationResultsReady, 'cached_graph_ready' => $cachedReady, 'pure_graph_ready' => $pureReady, 'pure_callback_boundaries' => $pureCallbacks, 'di_transient_ns' => $di['transient'][intdiv(count($di['transient']), 2)], 'di_nested_ns' => $di['nested'][intdiv(count($di['nested']), 2)], 'di_root_build_ns' => $di['root-build'][intdiv(count($di['root-build']), 2)], 'root_build_callbacks' => $rootBuildCallbacks, 'di_singleton_ns' => $di['singleton'][intdiv(count($di['singleton']), 2)], 'php' => PHP_VERSION, 'laravel' => \Composer\InstalledVersions::getPrettyVersion('laravel/framework'), 'runtime_flags' => array_combine(['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size'], array_map(ini_get(...), ['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size'])), 'opcache' => $status['opcache_enabled'] ?? false, 'jit' => $status['jit']['on'] ?? false, 'requests' => $count, 'throughput' => $count * 1e9 / array_sum($samples), 'p50_us' => $samples[(int) floor(($count - 1) * 0.50)] / 1000, 'p95_us' => $samples[(int) floor(($count - 1) * 0.95)] / 1000, 'p99_us' => $samples[(int) floor(($count - 1) * 0.99)] / 1000, 'setup_ms' => $setup / 1e6, 'activation_ms' => $activation / 1e6, 'cold_request_ms' => $cold / 1e6, 'cold_start_ms' => ($setup + $cold) / 1e6, 'php_peak_mib' => memory_get_peak_usage(true) / 1048576, 'rss_peak_mib' => $rss, 'opcache_mib' => ($status['memory_usage']['used_memory'] ?? 0) / 1048576, 'response_hash' => hash_final($hash)], JSON_THROW_ON_ERROR);
SOURCE);
    if ($exportFixture) {
        $retainFixture = true;
        echo $root."\n";

        return;
    }
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $modes = $graphs ? ['native', 'constructors', 'guarded', 'stock', 'immutable'] : ['native', 'guarded', 'stock', 'immutable'];
    if ($stages) {
        $modes[] = 'stages';
    }
    if ($pure) {
        $modes[] = 'pure';
    }
    if ($cached) {
        $modes[] = 'instances';
        $modes[] = 'di-only';
    }
    if ($confirm !== null) {
        if ($confirm === 'native' || ! in_array($confirm, $modes, true)) {
            throw new InvalidArgumentException('Confirmation mode must be an enabled compiled mode: '.implode(', ', array_diff($modes, ['native'])));
        }
        $modes = ['native', $confirm];
        $trials = $smoke ? 2 : 20;
    }
    $raw = [];
    for ($trial = 0; $trial < $trials; $trial++) {
        $order = $confirm === null
            ? [...array_slice($modes, $trial), ...array_slice($modes, 0, $trial)]
            : ($trial % 2 === 0 ? $modes : array_reverse($modes));
        foreach ($order as $mode) {
            $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $root.'/run.php', $mode, $smoke ? 'smoke' : 'measure', $resolution ? 'resolution' : 'constructors', $graphs ? 'graphs' : 'constructors', $cached ? 'cached' : 'transient', (string) $requests], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') {
                throw new RuntimeException('Application benchmark child failed: '.$output.$error);
            }
            try {
                $row = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('Application benchmark returned non-JSON output in '.$mode.': '.$output, 0, $exception);
            }
            $row['trial'] = $trial + 1;
            $raw[] = $row;
            if ($row['response_hash'] !== $raw[0]['response_hash']) {
                throw new RuntimeException('Native/compiled HTTP response streams differ.');
            }
        }
    }
    $results = [];
    foreach ($modes as $mode) {
        $rows = array_values(array_filter($raw, static fn ($row) => $row['mode'] === $mode));
        $summary = $rows[0];
        unset($summary['trial']);
        $summary['trials'] = count($rows);
        foreach (['throughput', 'p50_us', 'p95_us', 'p99_us', 'setup_ms', 'activation_ms', 'cold_request_ms', 'cold_start_ms', 'php_peak_mib', 'rss_peak_mib', 'opcache_mib', 'di_transient_ns', 'di_nested_ns', 'di_root_build_ns', 'di_singleton_ns'] as $metric) {
            $values = array_values(array_filter(array_column($rows, $metric), static fn ($value) => is_int($value) || is_float($value)));
            if ($values === []) {
                $summary[$metric] = null;

                continue;
            }
            sort($values);
            $middle = intdiv(count($values), 2);
            $summary[$metric] = count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
        }
        $summary['throughput_min'] = min(array_column($rows, 'throughput'));
        $summary['throughput_max'] = max(array_column($rows, 'throughput'));
        $results[$mode] = $summary;
    }
    $confirmation = null;
    if ($confirm !== null) {
        $pairs = [];
        $logs = [];
        for ($trial = 1; $trial <= $trials; $trial++) {
            $rows = array_values(array_filter($raw, static fn ($row) => $row['trial'] === $trial));
            $byMode = array_column($rows, null, 'mode');
            $ratio = $byMode[$confirm]['throughput'] / $byMode['native']['throughput'];
            $logs[] = log($ratio);
            $pairs[] = ['trial' => $trial, 'order' => array_column($rows, 'mode'),
                'native_throughput' => $byMode['native']['throughput'],
                'compiled_throughput' => $byMode[$confirm]['throughput'], 'throughput_ratio' => $ratio];
        }
        $mean = array_sum($logs) / count($logs);
        $variance = array_sum(array_map(static fn ($value) => ($value - $mean) ** 2, $logs)) / (count($logs) - 1);
        // Prespecified one-sided 95% Student t lower bound, df=19 for 20 pairs.
        $lower = $smoke ? null : exp($mean - 1.7291328 * sqrt($variance / count($logs)));
        $confirmation = ['mode' => $confirm, 'measurement' => 'synthetic_in_process_http_kernel_no_network',
            'pairs' => $pairs, 'pair_count' => count($pairs), 'geometric_mean_throughput_ratio' => exp($mean),
            'mean_log_throughput_ratio' => $mean, 'log_ratio_sample_standard_deviation' => sqrt($variance),
            'confidence_level' => $smoke ? null : 0.95, 'confidence_sidedness' => 'one-sided',
            'student_t_degrees_of_freedom' => $smoke ? null : 19, 'student_t_critical_value' => $smoke ? null : 1.7291328,
            'throughput_ratio_lower_bound' => $lower, 'required_throughput_ratio' => 1.30,
            'accepted' => $smoke ? null : $lower >= 1.30];
    }
    if (in_array('--json', $argv, true)) {
        echo json_encode(['smoke' => $smoke, 'cached_graphs' => $cached, 'assignment_graphs' => $assignments, 'resolution' => $resolution, 'graphs' => $graphs, 'trials' => $trials, 'requests_per_process' => $requests, 'confirmation' => $confirmation, 'results' => array_values($results), 'samples' => $raw], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
    } elseif ($smoke) {
        echo "PASS: native/compiled HTTP response streams, active application DI and SDK plans, scoped reset and singleton identity.\n";
    } else {
        $runtime = $results['native'];
        echo 'PHP '.$runtime['php'].'; OPcache '.($runtime['opcache'] ? 'on' : 'off').'; JIT '.($runtime['jit'] ? 'on' : 'off').'; fresh process per mode; 1,024 warmup + '.$requests.' timed requests; '.$trials." counterbalanced trials (one short correctness trial with --smoke).\n";
        echo "Synthetic in-process HTTP kernel: validation, DI, middleware, events and jobs; no database/network. Verification excluded from timing.\n";
        printf("%-12s %9s %9s %9s %10s %10s %10s %10s\n", 'Mode', 'req/s', 'p50 us', 'p95 us', 'cold ms', 'PHP MiB', 'RSS MiB', 'cache MiB');
        foreach ($results as $mode => $result) {
            printf("%-12s %9.0f %9.1f %9.1f %10.1f %10.1f %10s %10.1f\n", $mode, $result['throughput'], $result['p50_us'], $result['p95_us'], $result['cold_start_ms'], $result['php_peak_mib'], $result['rss_peak_mib'] === null ? 'n/a' : sprintf('%.1f', $result['rss_peak_mib']), $result['opcache_mib']);
        }
        if ($confirmation !== null) {
            printf("Confirmation %s: paired geometric mean %.3fx; one-sided 95%% lower bound %.3fx; >=1.30x %s.\n",
                $confirm, $confirmation['geometric_mean_throughput_ratio'], $confirmation['throughput_ratio_lower_bound'],
                $confirmation['accepted'] ? 'PASS' : 'NOT MET');
        }
        echo 'Application DI (median ns per make, '.($cached ? 'two fresh objects with one cached dependency' : 'transient four-object graph')." and warm singleton control):\n";
        foreach ($results as $mode => $result) {
            printf("%-12s transient %8.1f; singleton %8.1f; req/s range %.0f–%.0f\n", $mode, $result['di_transient_ns'], $result['di_singleton_ns'], $result['throughput_min'], $result['throughput_max']);
        }
    }
} finally {
    if (! $retainFixture) {
        Filesystem::remove($root);
    }
}
