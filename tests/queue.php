<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Support\Filesystem;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Facade;

final class QueueTranscript
{
    public array $entries = [];

    public static function add(array $entry): void
    {
        Container::getInstance()->make(self::class)->entries[] = $entry;
    }
}
final class JobScope
{
    public static int $next = 0;

    public int $sequence;

    public function __construct()
    {
        $this->sequence = ++self::$next;
    }
}
final class JobTrace
{
    public function handle(QueuedWork $command, Closure $next): mixed
    {
        QueueTranscript::add(['before', $command->label]);
        try {
            return $next($command);
        } finally {
            QueueTranscript::add(['after', $command->label]);
        }
    }
}
final class QueuedWork implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public bool $handled = false;

    public function __construct(public string $label, public bool $throws = false) {}

    public function middleware(): array
    {
        return [new JobTrace];
    }

    public function handle(JobScope $scope, string $suffix = 'default'): void
    {
        $this->handled = true;
        QueueTranscript::add(['handle', $this->label, $scope->sequence, $suffix, $this->job instanceof SyncJob]);
        if ($this->throws) {
            throw new RuntimeException('Expected queue failure');
        }
    }

    public function failed(?Throwable $error): void
    {
        QueueTranscript::add(['failed-hook', $this->label, $error?->getMessage()]);
    }
}

$root = sys_get_temp_dir().'/elide-queue-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
mkdir($root.'/bootstrap/cache', 0700, true);
mkdir($root.'/storage/logs', 0700, true);
Filesystem::write($root.'/composer.json', '{"name":"demo/application"}');
try {
    $manifest = (new Compiler)->run(new Configuration($root, classes: [JobScope::class, QueuedWork::class, JobTrace::class], passes: ['container', 'methods'], intrinsics: ['framework.stock-helpers']));
    if (count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'methods' && $d->status === 'compiled' && $d->symbol === QueuedWork::class.'::handle')) !== 1) {
        throw new RuntimeException('Queued handle injection was not compiled.');
    }
    require $root.'/.elide/autoload.php';
    $results = [];
    foreach ([Application::class, Elide\Generated\Application::class] as $type) {
        Facade::clearResolvedInstances();
        JobScope::$next = 0;
        $app = $type::configure(basePath: $root)->withExceptions()->create();
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('queue.connections.sync', ['driver' => 'sync']);
        $app->instance(QueueTranscript::class, new QueueTranscript);
        $app->scoped(JobScope::class);
        foreach ([JobProcessing::class, JobProcessed::class, JobExceptionOccurred::class, JobFailed::class] as $event) {
            $app['events']->listen($event, static fn ($event) => QueueTranscript::add(['event', class_basename($event)]));
        }
        $dispatcher = $app->make(Dispatcher::class);
        foreach ([new QueuedWork('first'), new QueuedWork('second'), new QueuedWork('failure', true), new QueuedWork('recovered')] as $command) {
            try {
                $dispatcher->dispatchSync($command);
            } catch (RuntimeException $error) {
                QueueTranscript::add(['caught', $error->getMessage()]);
            }
            if ($command->handled) {
                throw new RuntimeException('Sync dispatch bypassed queue serialization.');
            }
            $app->forgetScopedInstances();
        }
        $app->bindMethod(QueuedWork::class.'@handle', static function ($command, $container) {
            QueueTranscript::add(['bound', $command->label, $container->make(JobScope::class)->sequence]);
        });
        $dispatcher->dispatchSync(new QueuedWork('bound'));
        $results[$type] = $app->make(QueueTranscript::class)->entries;
    }
    if ($results[Application::class] !== $results[Elide\Generated\Application::class]) {
        throw new RuntimeException('Queue middleware, events, injection, failure or scope behavior differs.');
    }
    $transcript = $results[Application::class];
    $handles = array_values(array_filter($transcript, fn ($entry) => $entry[0] === 'handle'));
    if ($handles !== [['handle', 'first', 1, 'default', true], ['handle', 'second', 2, 'default', true],
        ['handle', 'failure', 3, 'default', true], ['handle', 'recovered', 4, 'default', true]]
        || ! in_array(['failed-hook', 'failure', 'Expected queue failure'], $transcript, true)
        || ! in_array(['event', 'JobFailed'], $transcript, true)
        || ! in_array(['bound', 'bound', 5], $transcript, true)) {
        throw new RuntimeException('Queue control fixture did not exercise the expected lifecycle.');
    }
    echo "PASS: serialized queue jobs, method injection, middleware/events, failure hooks, scope reset and method rebinding.\n";
} finally {
    Filesystem::remove($root);
}
