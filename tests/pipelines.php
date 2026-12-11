<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Compiler\FrameworkClass;
use Anneal\Compiler\PipelineStrings;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Source\Syntax;
use Anneal\Support\Filesystem;
use Illuminate\Pipeline\Pipeline;
use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

function pipelineChild(string $script, string $mode, bool $ignore = false): array
{
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', '-d', 'zend.exception_ignore_args='.($ignore ? '1' : '0'), $script, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

$stock = in_array('--stock-helpers', $argv, true);
$root = sys_get_temp_dir().'/anneal-pipelines-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Stages.php', <<<'SOURCE'
<?php
namespace PipelineFixture;
class Stage {
    public function handle($value, $next, ...$parameters) { $GLOBALS['events'][] = ['before', $parameters]; $result = $next($value + 1); $GLOBALS['events'][] = 'after'; return $result + 1; }
    public function other($value, $next) { $GLOBALS['events'][] = 'other'; return $next($value + 7); }
}
class_alias(Stage::class, __NAMESPACE__.'\\Stage:argument');
class Alternate { public function handle($value, $next, ...$parameters) { $GLOBALS['events'][] = ['alternate', $parameters]; return $next($value + 10); } }
class Invokable { public function handle($value, $next) { throw new \LogicException('Callable priority changed.'); } public function __invoke($value, $next) { $GLOBALS['events'][] = 'invoke'; return $next($value + 2); } }
class ProtectedStage { protected function handle($value, $next) { return 'unreachable'; } }
class Missing { public function __call($name, $arguments) { return 'unreachable'; } }
class Repeated { public function handle($value, $next) { return [$next($value + 1), $next($value + 2)]; } }
class Failure { public function handle($value, $next) { throw new \RuntimeException('middleware-failure'); } }
class ReferenceStage { public function handle(&$value, $next, &...$parameters) { $value += 3; $GLOBALS['events'][] = ['reference', $parameters]; return $next($value); } }
class StaticStage { public static function handle($value, $next) { return $next($value + 4); } }
class Payload extends \Spatie\LaravelData\Data { public function __construct(public string $name) {} }
class HttpStage { public function handle(\Illuminate\Http\Request $request, $next) { $GLOBALS['httpEvents'][] = 'before'; $response = $next($request); $GLOBALS['httpEvents'][] = 'after'; return $response->header('X-Stage', 'compiled'); } public function terminate($request, $response) { $GLOBALS['httpEvents'][] = 'terminate'; } }
class MagicPipeline extends \Illuminate\Pipeline\Pipeline { public function __construct($container) { parent::__construct($container); unset($this->method); } public function __get($name) { $GLOBALS['methodReads'] = ($GLOBALS['methodReads'] ?? 0) + 1; return 'handle'; } }
class HookedPipeline extends \Illuminate\Pipeline\Pipeline {
    protected function handleCarry($carry) { $GLOBALS['events'][] = 'carry'; return $carry; }
    protected function handleException($passable, \Throwable $error) { $GLOBALS['events'][] = ['caught', $passable, $error::class]; return 'caught:'.$error->getMessage(); }
    protected function parsePipeString($pipe) { $GLOBALS['events'][] = ['parse', $pipe]; return parent::parsePipeString($pipe); }
}
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'PipelineFixture\\\\\')) { require_once __DIR__.\'/../app/Stages.php\'; } });');
    $config = new Configuration($root, classes: ['PipelineFixture\\Stage:argument'], passes: ['pipelines', 'serializers'], intrinsics: ['data.scope', ...($stock ? ['framework.stock-helpers'] : [])]);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $strings = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->symbol === 'literal-pipe-strings' && $entry->status === 'compiled');
    if (count($strings) !== 1) {
        throw new RuntimeException('Literal pipe parsing did not compile.');
    }
    $sdk = new FrameworkClass('Illuminate\\Pipeline\\Pipeline', $root, 'unused.php');
    $parser = $sdk->declaration->getMethod('parsePipeString');
    (new NodeTraverser(new class extends NodeVisitorAbstract
    {
        public function enterNode(Node $node): ?Node
        {
            if ($node instanceof String_ && $node->value === ':') {
                $node->value = '|';
            }

            return null;
        }
    }))->traverse($parser->stmts);
    $before = (new Standard)->prettyPrint($sdk->declaration->getMethod('carry')->stmts);
    if (PipelineStrings::specialize($sdk->declaration, ['PipelineFixture\\Stage'], ['Illuminate\\Pipeline\\Pipeline' => []], $stock)
        || (new Standard)->prettyPrint($sdk->declaration->getMethod('carry')->stmts) !== $before) {
        throw new RuntimeException('Changed SDK parser policy was specialized.');
    }
    $sdk = new FrameworkClass('Illuminate\\Pipeline\\Pipeline', $root, 'unused.php');
    if (PipelineStrings::specialize($sdk->declaration, ['PipelineFixture\\Stage'], ['PipelineFixture\\HookedPipeline' => []], $stock)) {
        throw new RuntimeException('Overridden SDK parser policy was bypassed.');
    }
    $compiled = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === 'pipelines' && $entry->status === 'compiled' && $entry->symbol !== 'literal-pipe-strings');
    if (count($compiled) !== 9) {
        throw new RuntimeException('Middleware plans missing: '.json_encode($manifest['diagnostics']));
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] !== 'native';
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; }
$container = new \Illuminate\Container\Container;
$results = [];
$run = function ($pipeline, $pipes, $method = 'handle') use (&$results) {
    $GLOBALS['events'] = [];
    try { $result = $pipeline->send(1)->through($pipes)->via($method)->finally(function ($value) { $GLOBALS['events'][] = ['finally', $value]; })->then(function ($value) { $GLOBALS['events'][] = ['destination', $value]; return $value * 2; }); }
    catch (\Throwable $error) { $result = [$error::class, $error->getMessage()]; }
    $results[] = [$result, $GLOBALS['events']];
};
foreach ([\Illuminate\Pipeline\Pipeline::class, \Illuminate\Routing\Pipeline::class, PipelineFixture\HookedPipeline::class] as $pipeline) {
    $run(new $pipeline($container), [PipelineFixture\Stage::class.':first,,last:colon', new PipelineFixture\ReferenceStage, PipelineFixture\StaticStage::class]);
    $run(new $pipeline($container), [PipelineFixture\Stage::class]);
    $run(new $pipeline($container), ['\\'.PipelineFixture\Stage::class]);
    $run(new $pipeline($container), [PipelineFixture\Stage::class.':']);
    $run(new $pipeline($container), ['PipelineFixture\\Stage:argument']);
    $run(new $pipeline($container), [new PipelineFixture\Invokable, new PipelineFixture\Repeated]);
    $run(new $pipeline($container), [new PipelineFixture\Stage], 'other');
    $run(new $pipeline($container), [new PipelineFixture\Failure]);
    $run(new $pipeline($container), [new PipelineFixture\ProtectedStage]);
    $run(new $pipeline($container), [new PipelineFixture\Missing]);
    $run(new $pipeline($container), [function ($value, $next) { return $next($value + 12); }]);
}
$GLOBALS['methodReads'] = 0;
$magicResult = (new PipelineFixture\MagicPipeline($container))->send(1)->through([new PipelineFixture\Stage])->thenReturn();
if ($GLOBALS['methodReads'] !== 2) { throw new RuntimeException('Magic method selection was read extra times.'); }
$results[] = [$magicResult, $GLOBALS['methodReads']];
$container->bind(PipelineFixture\Stage::class, fn () => new PipelineFixture\Alternate);
$run(new \Illuminate\Pipeline\Pipeline($container), [PipelineFixture\Stage::class.':live']);
$container->bind(PipelineFixture\Stage::class, fn () => new PipelineFixture\Stage);
$run(new \Illuminate\Pipeline\Pipeline($container), [PipelineFixture\Stage::class]);
for ($i = 0; $i < 512; $i++) { (new \Illuminate\Pipeline\Pipeline($container))->send(1)->through([PipelineFixture\Stage::class])->thenReturn(); }
if ($compiled) {
    if ((new ReflectionClass(\Illuminate\Pipeline\Pipeline::class))->getFileName() !== __DIR__.'/.anneal/framework/Pipeline.php') { throw new RuntimeException('Pipeline overlay did not load.'); }
    if ((\Anneal\Generated\PipelinePlans::$accepted[PipelineFixture\Stage::class] ?? null) !== true || (\Anneal\Generated\PipelinePlans::$accepted[\Illuminate\Routing\Pipeline::class] ?? null) !== true) { throw new RuntimeException('Literal middleware dispatch did not activate.'); }
    \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal');
}
$pipeline = new \Illuminate\Pipeline\Pipeline($container);
$weak = WeakReference::create($pipeline);
try { $pipeline->send(1)->through([new PipelineFixture\Failure])->thenReturn(); }
catch (RuntimeException $retained) { if ($retained->getMessage() !== 'middleware-failure') { throw $retained; } }
unset($pipeline); gc_collect_cycles(); $results[] = $weak->get() !== null;
if ($argv[1] === 'parser-helper') {
    eval('namespace Illuminate\\Pipeline; function explode(...$arguments) { return ["wrong"]; }');
    try { (new \Illuminate\Pipeline\Pipeline($container))->send(1)->through([PipelineFixture\Stage::class])->thenReturn(); throw new RuntimeException('Literal parsing ignored helper substitution.'); }
    catch (LogicException $error) { if ($error->getMessage() !== 'Framework overlays require stock helper namespaces.') { throw $error; } }
    echo 'parser-helper'; exit;
}
if ($argv[1] === 'helper') {
    $container->bind(PipelineFixture\Stage::class, function () {
        eval('namespace Illuminate\\Pipeline; function array_merge(...$arguments) { throw new \\RuntimeException("intercepted"); }');
        return new PipelineFixture\Stage;
    });
    try { (new \Illuminate\Pipeline\Pipeline($container))->send(1)->through([PipelineFixture\Stage::class])->thenReturn(); throw new RuntimeException('Late helper substitution was accepted.'); }
    catch (LogicException $error) { if ($error->getMessage() !== 'Framework overlays require stock helper namespaces.') { throw $error; } }
    echo 'helper'; exit;
}
echo json_encode($results, JSON_THROW_ON_ERROR);
SOURCE);
    foreach ([false, true] as $ignore) {
        [$nativeCode, $native, $nativeError] = pipelineChild($root.'/run.php', 'native', $ignore);
        [$compiledCode, $actual, $compiledError] = pipelineChild($root.'/run.php', 'compiled', $ignore);
        if ($nativeCode !== 0 || $compiledCode !== 0 || $native !== $actual || $nativeError !== '' || $compiledError !== '') {
            throw new RuntimeException('Pipeline parity failed: '.$nativeError.$compiledError.' native='.$native.' compiled='.$actual);
        }
    }
    if (! $stock) {
        foreach (['helper', 'parser-helper'] as $mode) {
            [$code, $output, $error] = pipelineChild($root.'/run.php', $mode);
            if ($code !== 0 || $output !== $mode || $error !== '') {
                throw new RuntimeException('Late pipeline helper guard failed: '.$output.$error);
            }
        }
    }
    foreach (['bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        mkdir($root.'/'.$directory, 0700, true);
    }
    Filesystem::write($root.'/http.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] === 'compiled';
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; }
$app = \Illuminate\Foundation\Application::configure(basePath: __DIR__)
    ->withRouting(using: function () { \Illuminate\Support\Facades\Route::middleware(PipelineFixture\HttpStage::class)->get('/example', fn () => 'pipeline-response'); })
    ->withMiddleware(function (\Illuminate\Foundation\Configuration\Middleware $middleware) { $middleware->append(PipelineFixture\HttpStage::class); })
    ->withExceptions(function (\Illuminate\Foundation\Configuration\Exceptions $exceptions) {})
    ->create();
$GLOBALS['httpEvents'] = [];
$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$request = \Illuminate\Http\Request::create('/example');
$response = $kernel->handle($request);
$kernel->terminate($request, $response);
if ($response->getStatusCode() !== 200 || $response->getContent() !== 'pipeline-response' || $response->headers->get('X-Stage') !== 'compiled') { throw new RuntimeException('HTTP middleware response failed.'); }
if ($compiled && ((\Anneal\Generated\PipelinePlans::$accepted[PipelineFixture\HttpStage::class] ?? null) !== true || (\Anneal\Generated\PipelinePlans::$accepted[\Illuminate\Routing\Pipeline::class] ?? null) !== true)) { throw new RuntimeException('HTTP middleware did not use literal dispatch.'); }
$app->register(\Spatie\LaravelData\LaravelDataServiceProvider::class);
if ((new PipelineFixture\Payload('combined'))->toArray() !== ['name' => 'combined']) { throw new RuntimeException('Combined SDK overlays failed.'); }
if ($compiled && (new ReflectionClass(\Spatie\LaravelData\Resolvers\TransformedDataResolver::class))->getFileName() !== __DIR__.'/.anneal/framework/TransformedDataResolver.php') { throw new RuntimeException('Combined serializer overlay did not activate.'); }
echo json_encode($GLOBALS['httpEvents'], JSON_THROW_ON_ERROR);
SOURCE);
    [$nativeCode, $native, $nativeError] = pipelineChild($root.'/http.php', 'native');
    [$compiledCode, $actual, $compiledError] = pipelineChild($root.'/http.php', 'compiled');
    if ($nativeCode !== 0 || $compiledCode !== 0 || $native !== $actual || $nativeError !== '' || $compiledError !== '') {
        throw new RuntimeException('HTTP middleware parity failed: '.$native.$actual.$nativeError.$compiledError);
    }
    Filesystem::write($root.'/loading.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$mode = $argv[1]; $trace = [];
$target = \Illuminate\Pipeline\Pipeline::class;
$trait = 'Illuminate\\Support\\Traits\\Macroable';
$interface = 'Illuminate\\Contracts\\Pipeline\\Pipeline';
if ($mode === 'loaded') { class_exists($target); }
if ($mode !== 'native') {
    try { require __DIR__.'/.anneal/autoload.php'; }
    catch (RuntimeException $error) { if ($mode !== 'loaded' || $error->getMessage() !== 'Framework overlays must activate before their target classes are loaded.') { throw $error; } echo 'loaded'; exit; }
    if ($mode === 'loaded') { throw new RuntimeException('Loaded pipeline was accepted.'); }
}
spl_autoload_register(static function ($class) use (&$trace, $target, $trait, $interface, $mode) {
    if (! in_array($class, [$target, $trait, $interface, 'Illuminate\\Support\\Traits\\Conditionable'], true)) { return; }
    $trace[] = $class;
    if ($class !== $target && $mode !== 'native' && ! in_array(__DIR__.'/.anneal/framework/Pipeline.php', get_included_files(), true)) { throw new RuntimeException('SDK dependencies autoloaded outside their declaration file.'); }
    if ($mode === 'trait' && $class === $trait) { eval('namespace Illuminate\\Support\\Traits; trait Macroable {}'); }
    if ($mode === 'interface' && $class === $interface) { eval('namespace Illuminate\\Contracts\\Pipeline; interface Pipeline {}'); }
}, true, true);
class_exists($target);
$file = (new ReflectionClass($target))->getFileName();
if (in_array($mode, ['trait', 'interface'], true)) {
    if ($file === __DIR__.'/.anneal/framework/Pipeline.php') { throw new RuntimeException('Substituted pipeline dependency did not select original SDK.'); }
    echo $mode;
} else {
    if ($mode === 'compiled' && $file !== __DIR__.'/.anneal/framework/Pipeline.php') { throw new RuntimeException('Stock pipeline dependency rejected.'); }
    echo json_encode($trace, JSON_THROW_ON_ERROR);
}
SOURCE);
    [$nativeCode, $native, $nativeError] = pipelineChild($root.'/loading.php', 'native');
    [$compiledCode, $actual, $compiledError] = pipelineChild($root.'/loading.php', 'compiled');
    if ($nativeCode !== 0 || $compiledCode !== 0 || $native !== $actual || $nativeError !== '' || $compiledError !== '') {
        throw new RuntimeException('Pipeline dependency autoload order changed: '.$native.$actual.$nativeError.$compiledError);
    }
    foreach (['trait', 'interface', 'loaded'] as $mode) {
        [$code, $output, $error] = pipelineChild($root.'/loading.php', $mode);
        if ($code !== 0 || $output !== $mode || $error !== '') {
            throw new RuntimeException('Pipeline dependency fallback failed: '.$mode.' '.$output.$error);
        }
    }
    Filesystem::write($root.'/substitution.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/.anneal/autoload.php';
spl_autoload_register(static function ($class) { if ($class === 'PipelineFixture\\Stage') { eval('namespace PipelineFixture; class Stage { public function __call($name, $arguments) { return "wrong"; } }'); } }, true, true);
try { (new \Illuminate\Pipeline\Pipeline(new \Illuminate\Container\Container))->send(1)->through(['PipelineFixture\\Stage'])->thenReturn(); throw new RuntimeException('Substituted middleware used literal dispatch.'); }
catch (Error $error) { if (! str_contains($error->getMessage(), 'not callable')) { throw $error; } }
if ((\Anneal\Generated\PipelinePlans::$accepted['PipelineFixture\\Stage'] ?? null) !== false) { throw new RuntimeException('Alternative middleware definition was trusted.'); }
echo 'substituted';
SOURCE);
    [$code, $output, $error] = pipelineChild($root.'/substitution.php', 'compiled');
    if ($code !== 0 || $output !== 'substituted' || $error !== '') {
        throw new RuntimeException('Middleware identity fallback failed: '.$output.$error);
    }
    Filesystem::write($root.'/sdk-policy.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/sdk-'.$argv[1].'.php';
$config = new \Anneal\Configuration(__DIR__, passes: ['pipelines']);
\Anneal\Project::load($config, false);
if ($argv[1] === 'named') {
    $GLOBALS['events'] = [];
    $pipeline = new \Illuminate\Pipeline\Pipeline(new \Illuminate\Container\Container);
    if ($pipeline->send(1)->through([PipelineFixture\Stage::class])->thenReturn() !== 3) { throw new RuntimeException('Valid named SDK arguments changed native behavior.'); }
    (new \Anneal\Compiler\Compiler)->run($config, false);
    echo 'named'; exit;
}
try { (new \Anneal\Compiler\Compiler)->run($config, false); throw new RuntimeException('Unknown SDK named arguments were optimized.'); }
catch (LogicException $error) {
    $expected = $argv[1] === 'dispatch' ? 'Installed pipeline requires one recognized middleware invocation.' : 'Pipeline string specialization requires one native parser call.';
    if ($error->getMessage() !== $expected) { throw $error; }
}
echo $argv[1];
SOURCE);
    foreach (['dispatch', 'parser', 'named'] as $mode) {
        $nodes = (new NodeTraverser(new CloningVisitor, new class($mode) extends NodeVisitorAbstract
        {
            public function __construct(private string $mode) {}

            public function leaveNode(Node $node): ?Node
            {
                if ((in_array($this->mode, ['dispatch', 'named'], true) && $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && $node->name->toString() === 'method_exists')
                    || (in_array($this->mode, ['parser', 'named'], true) && $node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toString() === 'parsePipeString')) {
                    $node->args[0]->name = new Node\Identifier($this->mode === 'named' ? ($node instanceof Node\Expr\FuncCall ? 'object_or_class' : 'pipe') : 'unrecognized_parameter');
                    if ($this->mode === 'dispatch' || ($this->mode === 'named' && $node instanceof Node\Expr\FuncCall)) {
                        $node->args[1]->name = new Node\Identifier('method');
                    }
                }

                return null;
            }
        }))->traverse(Syntax::file((new ReflectionClass(Pipeline::class))->getFileName()));
        Filesystem::write($root.'/sdk-'.$mode.'.php', (new Standard)->prettyPrintFile($nodes));
        [$code, $output, $error] = pipelineChild($root.'/sdk-policy.php', $mode);
        if ($code !== 0 || $output !== $mode || $error !== '') {
            throw new RuntimeException('SDK call-shape guard failed: '.$mode.' '.$output.$error);
        }
    }
    eval('namespace Illuminate\\Pipeline; function method_exists(...$arguments) { return false; }');
    try {
        (new Compiler)->run($config);
        throw new RuntimeException('Existing SDK namespace helper was accepted.');
    } catch (LogicException $error) {
        if ($error->getMessage() !== 'Framework overlays require stock helper namespaces.') {
            throw $error;
        }
    }
    echo "PASS: native pipeline dispatch, live bindings/parameters, callable priority, hooks, errors, reference/static methods, repeated next, retained exceptions, helper contracts and cold/substituted SDK dependencies.\n";
} finally {
    Filesystem::remove($root);
}
