<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;

final class HttpService
{
    public static int $next = 0;

    public int $sequence;

    public function __construct()
    {
        $this->sequence = ++self::$next;
    }
}
final class GreetingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string']];
    }
}
final class GreetingEndpoint
{
    public function __invoke(GreetingRequest $request, HttpService $service): array
    {
        return ['message' => 'Hello '.$request->validated('name'), 'sequence' => $service->sequence];
    }
}
final class DeniedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return false;
    }

    public function rules(): array
    {
        return [];
    }
}
final class DeniedEndpoint
{
    public function __invoke(DeniedRequest $request): array
    {
        return ['unexpected' => true];
    }
}

$root = sys_get_temp_dir().'/anneal-http-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
mkdir($root.'/bootstrap/cache', 0700, true);
mkdir($root.'/storage/framework/views', 0700, true);
mkdir($root.'/storage/logs', 0700, true);
Filesystem::write($root.'/composer.json', '{"name":"demo/application","autoload":{"psr-4":{"Demo\\\\":"app/"}}}');
try {
    (new Compiler)->run(new Configuration($root, classes: [HttpService::class, GreetingEndpoint::class, DeniedEndpoint::class],
        passes: ['container', 'methods', 'controllers']));
    require $root.'/.anneal/autoload.php';
    $results = [];
    foreach ([Application::class, Anneal\Generated\Application::class] as $type) {
        Facade::clearResolvedInstances();
        HttpService::$next = 0;
        $app = $type::configure(basePath: $root)
            ->withRouting(using: static function () {
                Route::get('/greeting', GreetingEndpoint::class);
                Route::get('/denied', DeniedEndpoint::class);
            })
            ->withMiddleware()
            ->withExceptions()
            ->create();
        $app->scoped(HttpService::class);
        if ($type !== Application::class) {
            $app->bind(ControllerDispatcher::class, Anneal\Generated\ControllerDispatcher::class);
        }
        $kernel = $app->make(Kernel::class);
        $requests = [
            Request::create('/greeting?name=Ada', server: ['HTTP_ACCEPT' => 'application/json']),
            Request::create('/greeting?name=Grace', server: ['HTTP_ACCEPT' => 'application/json']),
            Request::create('/greeting', server: ['HTTP_ACCEPT' => 'application/json']),
            Request::create('/denied', server: ['HTTP_ACCEPT' => 'application/json']),
        ];
        foreach ($requests as $request) {
            $response = $kernel->handle($request);
            $results[$type][] = [$response->getStatusCode(), json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)];
            $kernel->terminate($request, $response);
            $app->forgetScopedInstances();
        }
    }
    if ($results[Application::class] !== $results[Anneal\Generated\Application::class]) {
        throw new RuntimeException('HTTP output differs between original and generated application.');
    }
    $response = $results[Application::class];
    if ($response[0] !== [200, ['message' => 'Hello Ada', 'sequence' => 1]]
        || $response[1] !== [200, ['message' => 'Hello Grace', 'sequence' => 2]]
        || $response[2][0] !== 422 || $response[3][0] !== 403) {
        throw new RuntimeException('HTTP validation/authorization/scope control fixture failed.');
    }
    echo "PASS: original/generated HTTP parity, validation, authorization and consecutive scope reset.\n";
} finally {
    Filesystem::remove($root);
}
