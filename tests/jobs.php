<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

function jobChild(string $script, string $mode, bool $ignore = false): array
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
$root = sys_get_temp_dir().'/anneal-jobs-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Jobs.php', <<<'SOURCE'
<?php
namespace JobFixture;
trait Inner { public function unused() { return 'inner'; } }
trait Outer { use Inner; }
class Base { use Outer; }
class Dependency { public function __construct(public string $value = 'default') { $GLOBALS['log'][] = ['dependency', $value]; } }
class Plain extends Base {
    public function __construct(public string $label = 'plain') {}
    public function handle(Dependency $dependency) { $GLOBALS['log'][] = ['plain', $this->label, $dependency->value]; return $dependency->value; }
}
class QueueBase implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Queue\InteractsWithQueue, \Illuminate\Bus\Queueable; }
class SelfJob extends QueueBase {
    public function __construct(public string $label = 'self') {}
    public function handle(Dependency $dependency) { $GLOBALS['log'][] = ['self', $this->label, $dependency->value, $this->job instanceof \Illuminate\Queue\Jobs\SyncJob]; return 'self-result'; }
}
class Handler { public function handle(Plain $command) { $GLOBALS['log'][] = ['handler', $command->label]; return 'handler-result'; } }
class InvokeHandler { public function __invoke(Plain $command) { $GLOBALS['log'][] = ['invoke-handler', $command->label]; return 'invoke-result'; } }
class Pipe { public function handle($command, $next) { $GLOBALS['log'][] = ['before', $command->label]; try { return $next($command); } finally { $GLOBALS['log'][] = ['after', $command->label]; } } }
class Failure extends Base { public string $label = 'failure'; public function handle() { throw new \RuntimeException('job-failure'); } }
class OverriddenBus extends \Illuminate\Bus\Dispatcher { public function dispatchNow($command, $handler = null) { $GLOBALS['log'][] = 'override'; return 'overridden'; } }
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'JobFixture\\\\\')) { require_once __DIR__.\'/../app/Jobs.php\'; } });');
    $config = new Configuration($root, passes: ['jobs', 'container', 'methods', 'pipelines'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $compiled = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === 'jobs' && $entry->status === 'compiled');
    if (count($compiled) !== 10 || isset($GLOBALS['log'])) {
        throw new RuntimeException('Job trait metadata was not compiled without constructors: '.json_encode($manifest['diagnostics']));
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] !== 'native';
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; $container = new \Anneal\Generated\Container; }
else { $container = new \Illuminate\Container\Container; }
$container->instance(\Illuminate\Contracts\Container\Container::class, $container);
$container->instance(\Illuminate\Container\Container::class, $container);
$container->bind(JobFixture\Dependency::class, fn () => new JobFixture\Dependency('first'));
$queue = new \Illuminate\Queue\SyncQueue;
$queue->setContainer($container);
$bus = new \Illuminate\Bus\Dispatcher($container, fn ($connection) => $queue);
$container->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $bus);
$GLOBALS['log'] = [];
$bus->pipeThrough([JobFixture\Pipe::class]);
$results = [$bus->dispatchNow(new JobFixture\Plain('one'))];
$container->bind(JobFixture\Dependency::class, fn () => new JobFixture\Dependency('second'));
$results[] = $bus->dispatchNow(new JobFixture\Plain('two'));
$job = new JobFixture\SelfJob('direct');
$results[] = $bus->dispatchNow($job);
$first = $job->job;
$results[] = $bus->dispatchNow($job);
if ($job->job !== $first || ! $first instanceof \Illuminate\Queue\Jobs\SyncJob) { throw new RuntimeException('Existing sync job was replaced or never initialized.'); }
$results[] = $bus->dispatchSync(new JobFixture\SelfJob('sync'));
$results[] = $bus->dispatch(new JobFixture\SelfJob('queued'));
$bus->map([JobFixture\Plain::class => JobFixture\Handler::class]);
$results[] = $bus->dispatchNow(new JobFixture\Plain('mapped'));
$container->bind(JobFixture\Handler::class, fn () => new JobFixture\InvokeHandler);
$results[] = $bus->dispatchNow(new JobFixture\Plain('mapped-live'));
$results[] = $bus->dispatchNow(new JobFixture\Plain('explicit'), new JobFixture\Handler);
$results[] = (new JobFixture\OverriddenBus($container))->dispatchNow(new JobFixture\Plain);
$failedBus = new \Illuminate\Bus\Dispatcher($container);
$weak = WeakReference::create($failedBus);
try { $failedBus->dispatchNow(new JobFixture\Failure); }
catch (RuntimeException $retained) { if ($retained->getMessage() !== 'job-failure') { throw $retained; } }
if ($compiled) {
    if ((new ReflectionClass($bus))->getFileName() !== __DIR__.'/.anneal/framework/BusDispatcher.php'
        || \Anneal\Generated\BusPlans::$helpers !== true || (\Anneal\Generated\BusPlans::$accepted[JobFixture\Plain::class] ?? null) !== true
        || (\Anneal\Generated\BusPlans::$accepted[JobFixture\SelfJob::class] ?? null) !== true) { throw new RuntimeException('Verified job trait path did not activate.'); }
    foreach ([JobFixture\Plain::class, JobFixture\SelfJob::class] as $class) {
        if (\Anneal\Generated\BusPlans::TRAITS[$class] !== \class_uses_recursive($class)) { throw new RuntimeException('Trait order or parent/nested trait expansion changed.'); }
    }
    \Anneal\Runtime\Artifact::verify(__DIR__.'/.anneal');
}
if ($argv[1] === 'helper') {
    eval('namespace Illuminate\\Bus; function class_uses_recursive($class) { return []; }');
    try { $bus->dispatchNow(new JobFixture\SelfJob('helper')); throw new RuntimeException('Late bus helper substitution was accepted.'); }
    catch (LogicException $error) { if ($error->getMessage() !== 'Framework overlays require stock helper namespaces.') { throw $error; } }
    echo 'helper'; exit;
}
unset($failedBus); gc_collect_cycles(); $results[] = $weak->get() !== null;
echo json_encode([$results, $GLOBALS['log']], JSON_THROW_ON_ERROR);
SOURCE);
    foreach ([false, true] as $ignore) {
        [$nativeCode, $native, $nativeError] = jobChild($root.'/run.php', 'native', $ignore);
        [$code, $actual, $error] = jobChild($root.'/run.php', 'compiled', $ignore);
        if ($nativeCode !== 0 || $code !== 0 || $native !== $actual || $nativeError !== '' || $error !== '') {
            throw new RuntimeException('Job dispatch parity failed: '.$nativeError.$error.' native='.$native.' compiled='.$actual);
        }
    }
    if (! $stock) {
        [$code, $actual, $error] = jobChild($root.'/run.php', 'helper');
        if ($code !== 0 || $actual !== 'helper' || $error !== '') {
            throw new RuntimeException('Bus namespace helper contract failed: '.$actual.$error);
        }
    }
    Filesystem::write($root.'/substituted.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
eval('namespace JobFixture; class Plain { use \\Illuminate\\Queue\\InteractsWithQueue, \\Illuminate\\Bus\\Queueable; public function handle() { return $this->job instanceof \\Illuminate\\Queue\\Jobs\\SyncJob; } }');
$bus = new \Illuminate\Bus\Dispatcher(new \Illuminate\Container\Container);
$result = $bus->dispatchNow(new JobFixture\Plain);
if ($argv[1] === 'compiled' && (\Anneal\Generated\BusPlans::$accepted[JobFixture\Plain::class] ?? null) !== false) { throw new RuntimeException('Alternative job definition was accepted.'); }
echo json_encode($result, JSON_THROW_ON_ERROR);
SOURCE);
    foreach (['native', 'compiled'] as $mode) {
        [$code, $actual, $error] = jobChild($root.'/substituted.php', $mode);
        if ($code !== 0 || $actual !== 'true' || $error !== '') {
            throw new RuntimeException('Alternative job definition parity failed: '.$actual.$error);
        }
    }
    Filesystem::write($root.'/ambiguous.php', <<<'SOURCE'
<?php
if (false) { function resolve($name, array $parameters = []) { return app($name, $parameters); } } else { function resolve($name, array $parameters = []) { return 'custom'; } }
require __DIR__.'/vendor/autoload.php';
try { \Anneal\Compiler\HelperRecipe::make('resolve', __DIR__); throw new RuntimeException('Ambiguous helper source was accepted.'); }
catch (\LogicException $error) { if ($error->getMessage() !== 'Helper declaration identity is ambiguous.') { throw $error; } }
echo 'ambiguous';
SOURCE);
    [$code, $actual, $error] = jobChild($root.'/ambiguous.php', 'compiled');
    if ($code !== 0 || $actual !== 'ambiguous' || $error !== '') {
        throw new RuntimeException('Ambiguous helper declaration check failed: '.$actual.$error);
    }
    foreach (['class_uses_recursive' => '$class', 'trait_uses_recursive' => '$trait'] as $helper => $parameter) {
        $custom = '<?php function '.$helper.'('.$parameter.') { $GLOBALS[\'helperCalls\'] = ($GLOBALS[\'helperCalls\'] ?? 0) + 1; return []; }';
        Filesystem::write($root.'/custom.php', $custom.<<<'SOURCE'
require __DIR__.'/vendor/autoload.php';
if ($argv[1] === 'compile') {
    $config = new \Anneal\Configuration(__DIR__, output: '.custom', passes: ['jobs']);
    \Anneal\Project::load($config, false);
    $manifest = (new \Anneal\Compiler\Compiler)->run($config);
    if (is_file(__DIR__.'/.custom/BusPlans.php') || isset($GLOBALS['helperCalls'])) { throw new RuntimeException('Custom helpers were executed or compiled.'); }
    echo 'fallback'; exit;
}
if ($argv[1] === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
$container = new \Illuminate\Container\Container;
$bus = new \Illuminate\Bus\Dispatcher($container);
$GLOBALS['helperCalls'] = 0;
$GLOBALS['log'] = [];
$results = [$bus->dispatchNow(new JobFixture\Plain), $bus->dispatchNow(new JobFixture\Plain)];
if ($argv[1] === 'compiled' && \Anneal\Generated\BusPlans::$helpers !== false) { throw new RuntimeException('Custom helper identity was accepted.'); }
echo json_encode([$results, $GLOBALS['helperCalls'], $GLOBALS['log']], JSON_THROW_ON_ERROR);
SOURCE);
        [$nativeCode, $native, $nativeError] = jobChild($root.'/custom.php', 'native');
        [$code, $actual, $error] = jobChild($root.'/custom.php', 'compiled');
        if ($nativeCode !== 0 || $code !== 0 || $native !== $actual || $nativeError !== '' || $error !== '') {
            throw new RuntimeException('Custom global helper parity failed: '.$nativeError.$error.' native='.$native.' compiled='.$actual);
        }
        [$code, $actual, $error] = jobChild($root.'/custom.php', 'compile');
        if ($code !== 0 || $actual !== 'fallback' || $error !== '') {
            throw new RuntimeException('Custom helper compilation failed: '.$actual.$error);
        }
        Filesystem::remove($root.'/.custom');
    }
    echo "PASS: nested/inherited job traits, live dependencies and handlers, pipelines, sync initialization/reuse, real sync-queue delivery, subclass overrides and retained exceptions.\n";
} finally {
    Filesystem::remove($root);
}
