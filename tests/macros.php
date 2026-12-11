<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$package = dirname(__DIR__);
$root = sys_get_temp_dir().'/anneal-macros-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
function macroChild(array $command): array
{
    if (ini_get('opcache.enable_cli')) {
        $command = [$command[0], '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0',
            '-d', 'opcache.jit='.ini_get('opcache.jit'), '-d', 'opcache.jit_buffer_size='.ini_get('opcache.jit_buffer_size'), ...array_slice($command, 1)];
    }
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out, $err];
}
try {
    Filesystem::write($root.'/app/Counter.php', <<<'PHP'
<?php
namespace MacroFixture;
class Counter
{
    use \Illuminate\Support\Traits\Macroable;
    public array $events = [];
    public function __construct(private int $base = 5) {}
}
function register(): void
{
    Counter::macro('add', function (int $receiver = 1): int { return $this->base + $receiver; });
    Counter::macro('steps', function (int $start = 1): \Generator {
        $this->events[] = 'start';
        try {
            $sent = yield 'first' => $this->base + $start;
            yield from ['second' => $sent];
            return $sent;
        } finally { $this->events[] = 'finally'; }
    });
}
function alternate(): void
{
    Counter::macro('add', function (int $receiver = 1): int { return $this->base * $receiver; });
}
function captured(int $value): void
{
    Counter::macro('captured', function () use ($value): int { return $value; });
}
function execute(Counter $counter): int { return $counter->add(receiver: 3); }
function executeSteps(Counter $counter): \Generator { return $counter->steps(start: 2); }
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('MacroFixture\\', true).')) { require_once __DIR__.\'/../app/Counter.php\'; } });');
    $config = new Configuration($root, passes: ['macros'], intrinsics: ['macros.static']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    if (count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'macros' && $d->status === 'compiled')) !== 5) {
        throw new RuntimeException('Macro recipe/call-site eligibility failed.');
    }
    if (count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'macros' && $d->status === 'fallback')) !== 1) {
        throw new RuntimeException('Captured macro must fall back.');
    }
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
if (($argv[1] ?? '') === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
$counter = new MacroFixture\Counter;
MacroFixture\register();
$warm = new MacroFixture\Counter;
for ($iteration = 0; $iteration < 512; $iteration++) { iterator_to_array(MacroFixture\executeSteps($warm)); }
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
if (ini_get('opcache.enable_cli') && ! ($status['opcache_enabled'] ?? false)) { throw new RuntimeException('Requested OPcache is inactive.'); }
if (ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0' && ! in_array(ini_get('opcache.jit'), ['', '0', 'off', 'disable'], true) && ! ($status['jit']['on'] ?? false)) { throw new RuntimeException('Requested JIT is inactive.'); }
$results[] = MacroFixture\execute($counter);
MacroFixture\alternate();
$results[] = MacroFixture\execute($counter);
MacroFixture\Counter::macro('add', function (int $receiver) { return 99 + $receiver; });
$results[] = MacroFixture\execute($counter);
MacroFixture\captured(7);
$results[] = $counter->captured();
$steps = MacroFixture\executeSteps($counter);
if ($counter->events !== []) { throw new RuntimeException('Generator body ran eagerly.'); }
if (($argv[1] ?? '') === 'compiled' && ! str_starts_with((new ReflectionGenerator($steps))->getFunction()->getName(), '__anneal_body_')) { throw new RuntimeException('Generator did not use its compiled body.'); }
$results[] = [$steps->key(), $steps->current(), $counter->events];
$results[] = $steps->send(17);
MacroFixture\Counter::flushMacros();
$steps->next();
$results[] = [$steps->valid(), $steps->getReturn(), $counter->events];
MacroFixture\register();
$throwing = MacroFixture\executeSteps($counter);
$throwing->current();
try { $throwing->throw(new RuntimeException('sent into generator')); }
catch (RuntimeException $error) { $results[] = [$error->getMessage(), $counter->events]; }
$closing = MacroFixture\executeSteps($counter);
$closing->current();
unset($closing);
$results[] = $counter->events;
MacroFixture\Counter::macro('steps', function (int $start): \Generator { yield 'replacement' => $start * 10; });
$results[] = iterator_to_array(MacroFixture\executeSteps($counter));
MacroFixture\Counter::flushMacros();
try { MacroFixture\execute($counter); } catch (Throwable $error) { $results[] = [$error::class, $error->getMessage()]; }
echo json_encode($results, JSON_THROW_ON_ERROR);
PHP);
    [$code, $original, $error] = macroChild([PHP_BINARY, $root.'/run.php']);
    if ($code !== 0) {
        throw new RuntimeException('Original macro fixture failed: '.$error);
    }
    [$code, $compiled, $error] = macroChild([PHP_BINARY, $root.'/run.php', 'compiled']);
    if ($code !== 0 || $original !== $compiled) {
        throw new RuntimeException('Macro parity failed: '.$error);
    }
    $values = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    if (array_slice($values, 0, 7) !== [8, 15, 102, 7, ['first', 7, ['start']], 17, [false, 17, ['start', 'finally']]]
        || $values[9] !== ['replacement' => 20]) {
        throw new RuntimeException('Generator macro controls were not exercised.');
    }
    echo "PASS: compiled private-scope macro bodies, named arguments, registration changes, capture fallback, lazy generators, send/throw/return/finally, replacement and flush.\n";
} finally {
    Filesystem::remove($root);
}
