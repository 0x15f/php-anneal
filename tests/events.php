<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Source\Syntax;
use Elide\Support\Filesystem;
use Illuminate\Events\Dispatcher;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

function eventChild(string $script, string $mode, bool $ignore = false): array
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
$root = sys_get_temp_dir().'/elide-events-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Cold.php', '<?php namespace EventFixture; class Cold { public function handle($event) { return $event; } }');
    Filesystem::write($root.'/app/Listeners.php', <<<'SOURCE'
<?php
namespace EventFixture;
class Payload {
    public function __construct(public string $name, public bool $queue = true) {}
    public function __clone() { $GLOBALS['log'][] = ['clone', $this->name]; }
}
class DeferredPayload extends Payload implements \Illuminate\Contracts\Events\ShouldDispatchAfterCommit {}
class Plain {
    public function __construct() { $GLOBALS['log'][] = 'plain-ctor'; }
    public function handle(Payload $event) { $GLOBALS['log'][] = ['plain', $event->name]; return 'plain-result'; }
    public function custom(Payload $event) { $GLOBALS['log'][] = ['custom', $event->name]; return 'custom-result'; }
}
class Replacement { public function handle(Payload $event) { $GLOBALS['log'][] = ['replacement', $event->name]; return 'replacement-result'; } }
class Invokable { public function __invoke(Payload $event) { $GLOBALS['log'][] = ['invoke', $event->name]; return 'invoke-result'; } }
class Queued implements \Illuminate\Contracts\Queue\ShouldQueue {
    public $queue = 'example'; public $connection = 'fake'; public $delay = 2;
    public function __construct() { $GLOBALS['log'][] = 'queued-ctor'; }
    public function shouldQueue(Payload $event) { $GLOBALS['log'][] = ['should-queue', $event->name, $event->queue]; $event->name .= '-checked'; return $event->queue; }
    public function handle(Payload $event) { $GLOBALS['log'][] = ['queued-handle', $event->name]; }
}
class AfterCommit implements \Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit {
    public function __construct() { $GLOBALS['log'][] = 'after-ctor'; }
    public function handle(Payload $event) { $GLOBALS['log'][] = ['commit', $event->name]; }
}
class Wildcard { public function handle($name, $payload) { $GLOBALS['log'][] = ['wildcard', $name, $payload[0]->name]; return 'wild-result'; } }
class Subscriber { public function subscribe($events) { return ['subscriber' => 'custom']; } public function custom(Payload $event) { $GLOBALS['log'][] = ['subscriber', $event->name]; } }
class Stops { public function handle(Payload $event) { $GLOBALS['log'][] = 'stop'; return false; } }
class Failure { public function handle(Payload $event) { throw new \RuntimeException('event-failure'); } }
class CustomDispatcher extends \Illuminate\Events\Dispatcher {
    protected function handlerShouldBeQueued($class) { $GLOBALS['log'][] = ['custom-policy', $class]; return false; }
}
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === \'EventFixture\\\\Cold\') { require_once __DIR__.\'/../app/Cold.php\'; } elseif (str_starts_with($class, \'EventFixture\\\\\')) { require_once __DIR__.\'/../app/Listeners.php\'; } });');
    $config = new Configuration($root, passes: ['events'], intrinsics: $stock ? ['framework.stock-helpers'] : []);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $compiled = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->pass === 'events' && $entry->status === 'compiled' && $entry->symbol === 'handlerShouldBeQueued');
    if (count($compiled) !== 1 || isset($GLOBALS['log'])) {
        throw new RuntimeException('Event metadata plans were not compiled without constructors: '.json_encode($manifest['diagnostics']));
    }
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] !== 'native';
if ($compiled) { require __DIR__.'/.elide/autoload.php'; }
$container = new \Illuminate\Container\Container;
$dispatcher = new \Illuminate\Events\Dispatcher($container);
$GLOBALS['log'] = [];
$queue = new class {
    public array $jobs = [];
    public function connection($name) { $GLOBALS['log'][] = ['connection', $name]; return $this; }
    public function pushOn($queue, $job) { $GLOBALS['log'][] = ['push', $queue, $job->class, $job->method, $job->data[0]->name]; $this->jobs[] = $job; }
    public function laterOn($queue, $delay, $job) { $GLOBALS['log'][] = ['later', $queue, $delay, $job->class, $job->method, $job->data[0]->name]; $this->jobs[] = $job; }
};
$transactions = new class {
    public array $callbacks = [];
    public function addCallback($callback) { $GLOBALS['log'][] = 'defer'; $this->callbacks[] = $callback; }
    public function flush() { foreach ($this->callbacks as $callback) { $callback(); } $this->callbacks = []; }
};
$dispatcher->setQueueResolver(fn () => $queue);
$dispatcher->setTransactionManagerResolver(fn () => $transactions);
$dispatcher->listen('plain', EventFixture\Plain::class);
$dispatcher->listen('plain', EventFixture\Plain::class.'@custom');
$dispatcher->listen('plain', EventFixture\Invokable::class);
$results = [$dispatcher->dispatch('plain', [new EventFixture\Payload('first')])];
$container->bind(EventFixture\Plain::class, fn () => new EventFixture\Replacement);
$dispatcher->forget('plain'); $dispatcher->listen('plain', [EventFixture\Plain::class, 'handle']);
$results[] = $dispatcher->dispatch('plain', [new EventFixture\Payload('rebound')]);
$container->bind(EventFixture\Plain::class, fn () => new EventFixture\Plain);
$dispatcher->listen('queued', EventFixture\Queued::class);
$event = new EventFixture\Payload('queued');
$results[] = $dispatcher->dispatch('queued', [$event]);
$results[] = $dispatcher->dispatch('queued', [new EventFixture\Payload('not-queued', false)]);
if ($event->name !== 'queued' || count($queue->jobs) !== 1) { throw new RuntimeException('Queue cloning/preference controls failed.'); }
foreach ($queue->jobs as $job) { $job->setJob(new \Illuminate\Queue\Jobs\SyncJob($container, '{}', 'fake', 'example')); $job->handle($container); }
$container->bind(EventFixture\Queued::class, fn () => new EventFixture\Replacement);
$results[] = $dispatcher->dispatch('queued', [new EventFixture\Payload('queued-rebound')]);
if (count($queue->jobs) !== 2) { throw new RuntimeException('Queue eligibility incorrectly used the replacement instance class.'); }
$queue->jobs[1]->setJob(new \Illuminate\Queue\Jobs\SyncJob($container, '{}', 'fake', 'example'));
$queue->jobs[1]->handle($container);
$dispatcher->listen('commit', EventFixture\AfterCommit::class);
$commit = new EventFixture\Payload('before');
$results[] = $dispatcher->dispatch('commit', [$commit]);
$commit->name = 'after'; $transactions->flush();
$dispatcher->listen(EventFixture\DeferredPayload::class, EventFixture\Plain::class);
$deferred = new EventFixture\DeferredPayload('event-before');
$results[] = $dispatcher->dispatch($deferred);
$deferred->name = 'event-after'; $transactions->flush();
$dispatcher->listen('topic.*', EventFixture\Wildcard::class);
$results[] = $dispatcher->dispatch('topic.example', [new EventFixture\Payload('wild')]);
$dispatcher->subscribe(EventFixture\Subscriber::class);
$results[] = $dispatcher->dispatch('subscriber', [new EventFixture\Payload('sub')]);
$dispatcher->listen('stop', EventFixture\Stops::class);
$dispatcher->listen('stop', EventFixture\Plain::class);
$results[] = $dispatcher->dispatch('stop', [new EventFixture\Payload('stop')]);
$custom = new EventFixture\CustomDispatcher($container);
$custom->listen('custom', EventFixture\Queued::class);
$results[] = $custom->dispatch('custom', [new EventFixture\Payload('custom')]);
$dispatcher->listen('failure', EventFixture\Failure::class);
$weak = WeakReference::create($dispatcher);
try { $dispatcher->dispatch('failure', [new EventFixture\Payload('failure')]); }
catch (RuntimeException $retained) { if ($retained->getMessage() !== 'event-failure') { throw $retained; } }
if ($compiled) {
    if ((new ReflectionClass(\Illuminate\Events\Dispatcher::class))->getFileName() !== __DIR__.'/.elide/framework/Dispatcher.php'
        || ! class_exists(EventFixture\Plain::class, false) || ! interface_exists(\Illuminate\Contracts\Queue\ShouldQueue::class, false)) { throw new RuntimeException('Event reflection fast path did not activate.'); }
    \Elide\Runtime\Artifact::verify(__DIR__.'/.elide');
}
if ($argv[1] === 'helper') {
    $container->bind(EventFixture\AfterCommit::class, function () { eval('namespace Illuminate\\Events; function in_array(...$arguments) { return true; }'); return new EventFixture\AfterCommit; });
    try { $dispatcher->dispatch('commit', [new EventFixture\Payload('helper')]); throw new RuntimeException('Late event namespace helper was accepted.'); }
    catch (LogicException $error) { if ($error->getMessage() !== 'Framework overlays require stock helper namespaces.') { throw $error; } }
    echo 'helper'; exit;
}
unset($dispatcher); gc_collect_cycles();
$results[] = $weak->get() !== null;
echo json_encode([$results, $GLOBALS['log']], JSON_THROW_ON_ERROR);
SOURCE);
    foreach ([false, true] as $ignore) {
        [$nativeCode, $native, $nativeError] = eventChild($root.'/run.php', 'native', $ignore);
        [$code, $actual, $error] = eventChild($root.'/run.php', 'compiled', $ignore);
        if ($nativeCode !== 0 || $code !== 0 || $native !== $actual || $nativeError !== '' || $error !== '') {
            throw new RuntimeException('Event parity failed: '.$nativeError.$error.' native='.$native.' compiled='.$actual);
        }
    }
    if (! $stock) {
        [$code, $actual, $error] = eventChild($root.'/run.php', 'helper');
        if ($code !== 0 || $actual !== 'helper' || $error !== '') {
            throw new RuntimeException('Event helper contract failed: '.$actual.$error);
        }
    }
    Filesystem::write($root.'/cold.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$compiled = $argv[1] !== 'native';
if ($compiled) { require __DIR__.'/.elide/autoload.php'; }
class QueueProbe extends \Illuminate\Events\Dispatcher { public function inspect($class) { return parent::handlerShouldBeQueued($class); } }
$trace = []; $attempts = 0;
spl_autoload_register(static function ($class) use (&$trace, &$attempts) {
    if (! in_array($class, ['EventFixture\\Cold', 'Illuminate\\Contracts\\Queue\\ShouldQueue'], true)) { return; }
    $cause = null;
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) { if (($frame['class'] ?? '') === ReflectionClass::class) { $cause = $frame['function']; break; } }
    $trace[] = [$class, $cause];
    if ($class === 'Illuminate\\Contracts\\Queue\\ShouldQueue' && ++$attempts === 1) { throw new RuntimeException('interface-autoload-failure'); }
}, true, true);
if (class_exists('EventFixture\\Cold', false) || interface_exists('Illuminate\\Contracts\\Queue\\ShouldQueue', false)) { throw new RuntimeException('Event activation eagerly loaded queue metadata.'); }
$probe = new QueueProbe(new \Illuminate\Container\Container);
$results = [$probe->inspect('EventFixture\\Cold'), $probe->inspect('EventFixture\\Cold'), $probe->inspect('EventFixture\\Cold'), $probe->inspect(new EventFixture\Cold), $probe->inspect('EventFixture\\Missing')];
if ($results !== [false, false, false, false, false] || $trace !== [['EventFixture\\Cold', '__construct'], ['Illuminate\\Contracts\\Queue\\ShouldQueue', 'implementsInterface'], ['Illuminate\\Contracts\\Queue\\ShouldQueue', 'implementsInterface']]) { throw new RuntimeException('Queue reflection autoload ordering or exception policy changed: '.json_encode([$results, $trace])); }
interface DerivedQueueMarker extends \Illuminate\Contracts\Queue\ShouldQueue {}
abstract class AbstractQueueType implements DerivedQueueMarker {}
trait PlainTraitType {}
enum QueueEnumType implements \Illuminate\Contracts\Queue\ShouldQueue { case Example; }
class QueueStringableType implements \Illuminate\Contracts\Queue\ShouldQueue { public function __toString(): string { $GLOBALS['casts']++; return 'stdClass'; } }
class_alias(AbstractQueueType::class, 'Queue:Alias');
$GLOBALS['casts'] = 0;
$anonymous = new class implements \Illuminate\Contracts\Queue\ShouldQueue {};
$warnings = [];
set_error_handler(static function ($level, $message) use (&$warnings) { $warnings[] = [$level, $message]; return true; });
$matrix = [];
foreach ([stdClass::class, AbstractQueueType::class, DerivedQueueMarker::class, PlainTraitType::class, QueueEnumType::class, $anonymous::class, 'Queue:Alias', '\\QueueEnumType', 'queueenumtype', new QueueStringableType, null, [], '', 42] as $type) {
    try { $matrix[] = $probe->inspect($type); }
    catch (Throwable $error) { $matrix[] = [$error::class, $error->getMessage()]; }
}
restore_error_handler();
if ($GLOBALS['casts'] !== 0) { throw new RuntimeException('Reflection object inputs were coerced to strings.'); }
if ($compiled && (new ReflectionMethod($probe, 'handlerShouldBeQueued'))->getFileName() !== __DIR__.'/.elide/framework/Dispatcher.php') { throw new RuntimeException('Loaded-type queue intrinsic did not activate.'); }
echo json_encode([$results, $trace, $matrix, $warnings], JSON_THROW_ON_ERROR);
SOURCE);
    [$nativeCode, $native, $nativeError] = eventChild($root.'/cold.php', 'native');
    [$code, $actual, $error] = eventChild($root.'/cold.php', 'compiled');
    if ($nativeCode !== 0 || $code !== 0 || $native !== $actual || $nativeError !== '' || $error !== '') {
        throw new RuntimeException('Cold event metadata changed: '.$nativeError.$error.' native='.$native.' compiled='.$actual);
    }
    Filesystem::write($root.'/substitute.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/.elide/autoload.php';
spl_autoload_register(static function ($class) { if ($class === 'Illuminate\\Contracts\\Queue\\ShouldQueue') { eval('namespace Illuminate\\Contracts\\Queue; interface ShouldQueue {}'); } }, true, true);
class SubstitutionProbe extends \Illuminate\Events\Dispatcher { public function inspect($class) { return parent::handlerShouldBeQueued($class); } }
$probe = new SubstitutionProbe(new \Illuminate\Container\Container);
if ($probe->inspect('EventFixture\\Queued') !== true || $probe->inspect('EventFixture\\Queued') !== true) { throw new RuntimeException('Substituted queue marker did not use native reflection.'); }
echo 'substituted';
SOURCE);
    [$code, $actual, $error] = eventChild($root.'/substitute.php', 'compiled');
    if ($code !== 0 || $actual !== 'substituted' || $error !== '') {
        throw new RuntimeException('Queue marker substitution failed: '.$actual.$error);
    }
    Filesystem::write($root.'/sdk-policy.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/sdk-'.$argv[1].'.php';
$result = (new \Elide\Compiler\EventCompiler)->compile(__DIR__);
if ($argv[1] === 'named') {
    if ($result['map'] === []) { throw new RuntimeException('Valid named reflection arguments were rejected.'); }
    class NamedProbe extends \Illuminate\Events\Dispatcher { public function inspect($class) { return parent::handlerShouldBeQueued($class); } }
    if ((new NamedProbe(new \Illuminate\Container\Container))->inspect('EventFixture\\Queued') !== true) { throw new RuntimeException('Named SDK reflection control failed.'); }
} elseif ($result['map'] !== []) { throw new RuntimeException('Unknown reflection argument names were optimized.'); }
echo $argv[1];
SOURCE);
    foreach (['named', 'constructor', 'interface'] as $mode) {
        $constructorName = (new ReflectionMethod(ReflectionClass::class, '__construct'))->getParameters()[0]->getName();
        $interfaceName = (new ReflectionMethod(ReflectionClass::class, 'implementsInterface'))->getParameters()[0]->getName();
        $nodes = (new NodeTraverser(new CloningVisitor, new class($mode, $constructorName, $interfaceName) extends NodeVisitorAbstract
        {
            public function __construct(private string $mode, private string $constructorName, private string $interfaceName) {}

            public function leaveNode(Node $node): ?Node
            {
                if ($node instanceof MethodCall && $node->name instanceof Identifier && $node->name->toString() === 'implementsInterface'
                    && $node->var instanceof New_ && $node->var->class instanceof Name && $node->var->class->toString() === 'ReflectionClass') {
                    $node->var->args[0]->name = new Identifier($this->mode === 'constructor' ? 'unknown' : $this->constructorName);
                    $node->args[0]->name = new Identifier($this->mode === 'interface' ? 'unknown' : $this->interfaceName);
                }

                return null;
            }
        }))->traverse(Syntax::file((new ReflectionClass(Dispatcher::class))->getFileName()));
        Filesystem::write($root.'/sdk-'.$mode.'.php', (new Standard)->prettyPrintFile($nodes));
        [$code, $actual, $error] = eventChild($root.'/sdk-policy.php', $mode);
        if ($code !== 0 || $actual !== $mode || $error !== '') {
            throw new RuntimeException('Event SDK argument layout failed: '.$mode.' '.$actual.$error);
        }
    }
    echo "PASS: listener order/returns, live bindings, queued cloning/preferences/options/delivery, after-commit payloads, wildcard/subscriber/invokable listeners, stop propagation, subclass policies and retained exceptions.\n";
} finally {
    Filesystem::remove($root);
}
