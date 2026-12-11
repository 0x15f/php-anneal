<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Profiling\CallbackName;
use Anneal\Profiling\Container;
use Anneal\Profiling\Session;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container as NativeContainer;

final class ProfilingCallTarget
{
    public function outer(NativeContainer $container): int
    {
        return $container->make('during-call');
    }

    public function leaf(): int
    {
        return 7;
    }

    public function handle(int $value = 2): int
    {
        return $value;
    }

    public function __invoke(int $value = 2): int
    {
        return $value;
    }

    public static function staticHandle(int $value = 2): int
    {
        return $value;
    }

    public function reference(&$value)
    {
        $value++;

        return $value;
    }

    public function failure()
    {
        throw new RuntimeException('sensitive-exception-body');
    }
}
final class ProfilingSensitiveValue
{
    public static int $serialized = 0;

    public static int $converted = 0;

    public function __construct(private string $secret) {}

    public function __serialize(): array
    {
        self::$serialized++;
        throw new RuntimeException('Values must never be serialized.');
    }

    public function __toString(): string
    {
        self::$converted++;
        throw new RuntimeException('Values must never be formatted.');
    }
}

$container = new Container;
$target = new ProfilingCallTarget;
$container->bind('during-call', static fn ($container) => $container->call([$target, 'leaf']));
Session::start(dirname(__DIR__));
if ($container->call([$target, 'outer'], ['container' => $container]) !== 7) {
    throw new RuntimeException('Nested profiling changed callback results.');
}
$report = Session::stopReport();
$outer = $report['calls']['method:ProfilingCallTarget::outer'];
$inner = $report['calls']['method:ProfilingCallTarget::leaf'];
$resolution = $report['resolutions']['during-call'];
if ($outer['calls'] !== 1 || $inner['calls'] !== 1 || $resolution['calls'] !== 1
    || $resolution['inclusive_ns'] !== $outer['inclusive_ns'] - $outer['exclusive_ns']
    || $inner['inclusive_ns'] !== $resolution['inclusive_ns'] - $resolution['exclusive_ns']
    || $report['duration_ns'] < $outer['inclusive_ns']) {
    throw new RuntimeException('Cross-category child time was not subtracted once.');
}
if (Session::stopReport() !== $report) {
    throw new RuntimeException('Stopped report changed without another phase.');
}

$secret = 'synthetic-private-value-'.bin2hex(random_bytes(8));
$value = new ProfilingSensitiveValue($secret);
$closure = static fn ($value) => $secret !== '' ? 4 : 0;
$results = [];
foreach (['native', 'disabled', 'profiled'] as $mode) {
    $app = $mode === 'native' ? new NativeContainer : new Container;
    if ($mode === 'profiled') {
        Session::start(dirname(__DIR__));
    }
    $results[$mode][] = $app->call([$target, 'handle'], ['value' => 5]);
    $results[$mode][] = $app->call([ProfilingCallTarget::class, 'staticHandle'], ['value' => 6]);
    $results[$mode][] = $app->call(ProfilingCallTarget::class.'::staticHandle');
    $results[$mode][] = $app->call(ProfilingCallTarget::class.'@handle');
    $results[$mode][] = $app->call(ProfilingCallTarget::class, [], 'handle');
    $results[$mode][] = $app->call(ProfilingCallTarget::class);
    $results[$mode][] = $app->call($target);
    $results[$mode][] = $app->call($closure, ['value' => $value]);
    $app->bindMethod([ProfilingCallTarget::class, 'handle'], static fn () => 11);
    $results[$mode][] = $app->call([$target, 'handle']);
    $app->bindMethod([ProfilingCallTarget::class, 'handle'], static fn () => 12);
    $results[$mode][] = $app->call([$target, 'handle']);
    $number = 1;
    $parameters = ['value' => &$number];
    $results[$mode][] = $app->call([$target, 'reference'], $parameters);
    $results[$mode][] = $number;
    try {
        $app->call([$target, 'failure']);
        throw new LogicException('Failure did not propagate.');
    } catch (RuntimeException $error) {
        $results[$mode][] = $error->getMessage();
    }
    if ($mode === 'profiled') {
        $calls = Session::stopReport();
    }
}
if ($results['native'] !== $results['disabled'] || $results['native'] !== $results['profiled']) {
    throw new RuntimeException('Requested callback shape, factory or reference semantics changed.');
}
if ($calls['calls']['method:ProfilingCallTarget::handle']['calls'] !== 3 || $calls['calls']['method:ProfilingCallTarget::failure']['failed'] !== 1
    || $calls['calls']['string:ProfilingCallTarget@handle']['calls'] !== 1
    || $calls['calls']['factory:ProfilingCallTarget::handle']['calls'] !== 1
    || $calls['calls']['invokable:ProfilingCallTarget']['calls'] !== 1
    || ProfilingSensitiveValue::$serialized !== 0 || ProfilingSensitiveValue::$converted !== 0) {
    throw new RuntimeException('Callback accounting invoked or serialized values.');
}
$json = json_encode($calls, JSON_THROW_ON_ERROR);
if (str_contains($json, $secret) || str_contains($json, 'sensitive-exception-body') || str_contains($json, dirname(__DIR__))) {
    throw new RuntimeException('Profile serialized argument values, exception text or absolute project paths.');
}
$closureKey = CallbackName::of($closure, root: dirname(__DIR__));
if (! str_starts_with($closureKey, 'closure:tests/profile-calls.php:') || ($calls['calls'][$closureKey]['calls'] ?? null) !== 1) {
    throw new RuntimeException('Project-relative closure attribution failed.');
}
$anonymous = new class
{
    public function __invoke()
    {
        return 1;
    }
};
if (CallbackName::of($anonymous) !== 'invokable:class@anonymous' || CallbackName::of([$anonymous, '__invoke']) !== 'method:class@anonymous::__invoke'
    || CallbackName::of([get_class($anonymous), '__invoke']) !== 'method:class@anonymous::__invoke'
    || CallbackName::of(get_class($anonymous)) !== 'string:class@anonymous'
    || CallbackName::of(ProfilingCallTarget::class, '0') !== 'string:ProfilingCallTarget') {
    throw new RuntimeException('Anonymous or falsy-default callback labels inspect unintended identity.');
}

Session::start();
try {
    Session::start();
    throw new RuntimeException('Nested sessions were accepted.');
} catch (LogicException $error) {
    if ($error->getMessage() !== 'A profiling session is already active.') {
        throw $error;
    }
}
try {
    $container->call(static fn () => Session::stopReport());
    throw new LogicException('Active spans were stopped.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Profiling stopped while operations are still active.') {
        throw $error;
    }
}
$failed = Session::stopReport();
if (count($failed['calls']) !== 1 || array_values($failed['calls'])[0]['failed'] !== 1) {
    throw new RuntimeException('Failed stop corrupted the active stack or lost failure accounting.');
}
Session::start();
$weak = (static function ($container) {
    $temporary = new ProfilingCallTarget;
    $weak = WeakReference::create($temporary);
    $container->call([$temporary, 'leaf']);

    return $weak;
})($container);
$retention = Session::stopReport();
gc_collect_cycles();
if ($weak->get() !== null) {
    throw new RuntimeException('Profile reports retain callback objects.');
}
if (count($retention['calls']) !== 1 || $retention['resolutions'] !== []) {
    throw new RuntimeException('Call metrics leaked across profiling phases.');
}

$events = [];
Session::start();
$generator = $container->call(static function () use (&$events) {
    $events[] = 'started';
    try {
        yield 7;
    } finally {
        $events[] = 'closed';
    }
});
$lazy = Session::stopReport();
if ($events !== [] || array_values($lazy['calls'])[0]['calls'] !== 1 || array_values($lazy['calls'])[0]['failed'] !== 0) {
    throw new RuntimeException('Profiling eagerly executed a lazy callback.');
}
if ($generator->current() !== 7) {
    throw new RuntimeException('Generator result changed.');
}
unset($generator);
gc_collect_cycles();
if ($events !== ['started', 'closed']) {
    throw new RuntimeException('Profiling changed generator finalization.');
}

$root = sys_get_temp_dir().'/anneal-profile-calls-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
$log = [];
spl_autoload_register(static function ($class) use (&$log) {
    if ($class === 'ColdCallFactory') { $log[] = $class; eval('class ColdCallFactory { public function __construct(public ColdCallDependency $dependency) {} public function handle() { return 7; } }'); }
    if ($class === 'ColdCallDependency') { $log[] = $class; eval('class ColdCallDependency {}'); }
}, true, true);
if ($argv[1] === 'profiled') { $container = new \Anneal\Profiling\Container; \Anneal\Profiling\Session::start(); }
else { $container = new \Illuminate\Container\Container; }
$result = $container->call('ColdCallFactory', [], 'handle');
if ($argv[1] === 'profiled') { $report = \Anneal\Profiling\Session::stopReport(); if (($report['calls']['factory:ColdCallFactory::handle']['calls'] ?? null) !== 1) { throw new RuntimeException('Cold factory was not attributed.'); } }
echo json_encode([$result, $log], JSON_THROW_ON_ERROR);
SOURCE);
    $outputs = [];
    foreach (['native', 'profiled'] as $mode) {
        $command = [PHP_BINARY];
        foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
            $command = [...$command, '-d', $option.'='.ini_get($option)];
        }
        $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '') {
            throw new RuntimeException('Cold callback child failed: '.$outputs[$mode].$error);
        }
    }
    if ($outputs['native'] !== $outputs['profiled'] || $outputs['native'] !== '[7,["ColdCallFactory","ColdCallDependency"]]') {
        throw new RuntimeException('Callback attribution changed cold autoload order.');
    }
} finally {
    Filesystem::remove($root);
}
echo "PASS: callback attribution, cross-category exclusive timing, live factories/references/errors, private-value redaction, callback lifetime, cold autoload and phase recovery.\n";
