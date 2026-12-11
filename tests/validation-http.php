<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$stock = in_array('--stock-helpers', $argv, true);
$root = sys_get_temp_dir().'/anneal-validation-http-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    mkdir($root.'/bootstrap/cache', 0700, true);
    mkdir($root.'/storage/framework/views', 0700, true);
    mkdir($root.'/storage/logs', 0700, true);
    Filesystem::write($root.'/composer.json', '{"name":"demo/application"}');
    Filesystem::write($root.'/app/Endpoint.php', <<<'SOURCE'
<?php
namespace HttpValidationFixture;
class ScopedValue { public static int $next = 0; public int $sequence; public function __construct() { $this->sequence = ++self::$next; } }
class Input extends \Illuminate\Foundation\Http\FormRequest {
    protected function prepareForValidation() { $GLOBALS['log'][] = 'prepare'; if (is_string($this->input('name'))) { $this->merge(['name' => trim($this->input('name'))]); } }
    public function authorize(): bool { $GLOBALS['log'][] = 'authorize'; return $this->query('allow') !== 'no'; }
    public function rules(): array { $GLOBALS['log'][] = 'rules'; return ['name' => ['required', 'string', 'min:'.($this->query('mode') === 'strict' ? 5 : 2)], 'items' => ['required','array'], 'items.*.count' => ['required','integer','min:1']]; }
    public function withValidator($validator) { $validator->after(function ($validator) { $GLOBALS['log'][] = 'after'; if ($this->input('name') === 'banned') { $validator->errors()->add('name', 'banned value'); } }); }
}
class Endpoint extends \Illuminate\Routing\Controller { public function __invoke(Input $request, ScopedValue $value): array { return [$request->validated(), $value->sequence]; } }
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'HttpValidationFixture\\\\\')) { require_once __DIR__.\'/../app/Endpoint.php\'; } });');
    $config = new Configuration($root, passes: ['container', 'methods', 'controllers', 'validators', 'pipelines', 'events', 'routes'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
    Project::load($config, false);
    (new Compiler)->run($config);
    if (isset($GLOBALS['log'])) {
        throw new RuntimeException('HTTP validation compiled by executing request callbacks.');
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] === 'compiled';
$profiled = $argv[1] === 'profiled';
if ($profiled) { \Anneal\Profiling\Session::start(__DIR__); }
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; }
$type = $compiled ? \Anneal\Generated\Application::class : ($profiled ? \Anneal\Profiling\Application::class : \Illuminate\Foundation\Application::class);
$app = $type::configure(basePath: __DIR__)->withRouting(using: static function () {
    \Illuminate\Support\Facades\Route::post('/input', \HttpValidationFixture\Endpoint::class);
})->withMiddleware(function ($middleware) { $middleware->validateCsrfTokens(except: ['input']); })->withExceptions()->create();
$app->scoped(\HttpValidationFixture\ScopedValue::class);
if ($compiled) { $app->bind(\Illuminate\Routing\Contracts\ControllerDispatcher::class, \Anneal\Generated\ControllerDispatcher::class); }
$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
if ($profiled) { \Anneal\Profiling\Session::stopReport(); \Anneal\Profiling\Session::start(__DIR__); }
$GLOBALS['log'] = [];
$results = [];
foreach ([
    ['/input', ['name' => ' Ada ', 'items' => [['count' => 1]]]],
    ['/input?mode=strict', ['name' => 'Ada', 'items' => [['count' => 2]]]],
    ['/input', ['name' => 'banned', 'items' => [['count' => 1]]]],
    ['/input', ['name' => 'Grace', 'items' => [['count' => 0], []]]],
    ['/input?allow=no', ['name' => 'Grace', 'items' => [['count' => 1]]]],
    ['/input', ['name' => ' Grace ', 'items' => [['count' => 3]]]],
] as [$uri, $data]) {
    $request = \Illuminate\Http\Request::create($uri, 'POST', $data, server: ['HTTP_ACCEPT' => 'application/json']);
    $response = $kernel->handle($request);
    $results[] = [$response->getStatusCode(), json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)];
    $kernel->terminate($request, $response); $app->forgetScopedInstances();
}
if (array_column($results, 0) !== [200, 422, 422, 422, 403, 200] || $results[0][1][1] !== 1 || $results[5][1][1] !== 2) { throw new RuntimeException('HTTP validation/authorization/scope controls failed: '.json_encode($results)); }
if ($compiled) {
    if ((new ReflectionClass(\Illuminate\Validation\Validator::class))->getFileName() !== __DIR__.'/.anneal/framework/Validator.php') { throw new RuntimeException('HTTP validator overlay did not activate.'); }
    foreach (['Illuminate\\Routing\\Controller' => 'Controller.php', 'Illuminate\\Routing\\ControllerDispatcher' => 'ControllerDispatcher.php'] as $class => $file) { if ((new ReflectionClass($class))->getFileName() !== __DIR__.'/.anneal/framework/'.$file) { throw new RuntimeException('HTTP route SDK overlay did not activate.'); } }
    \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal');
}
if ($profiled) {
    $report = \Anneal\Profiling\Session::stopReport();
    if (($report['calls']['method:HttpValidationFixture\\Input::rules']['calls'] ?? null) !== 5 || ($report['calls']['method:HttpValidationFixture\\Input::authorize']['calls'] ?? null) !== 6 || ($report['resolutions']['HttpValidationFixture\\ScopedValue']['calls'] ?? null) !== 2) { throw new RuntimeException('HTTP callback and scoped-resolution attribution failed.'); }
}
echo json_encode([$results, $GLOBALS['log']], JSON_THROW_ON_ERROR);
SOURCE);
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $results = [];
    foreach (['native', 'compiled', 'profiled'] as $mode) {
        $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $results[$mode] = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '') {
            throw new RuntimeException('HTTP validation child failed: '.$results[$mode].$error);
        }
    }
    if ($results['native'] !== $results['compiled'] || $results['native'] !== $results['profiled']) {
        throw new RuntimeException('HTTP FormRequest output or callback order changed.');
    }
    echo "PASS: independent native/compiled HTTP FormRequest validation, authorization, request-dependent rules, messages, after callbacks, consecutive scope reset and profiled callback/resolution attribution.\n";
} finally {
    Filesystem::remove($root);
}
