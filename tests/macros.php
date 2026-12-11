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
    public function __construct(private int $base = 5) {}
}
function register(): void
{
    Counter::macro('add', function (int $receiver = 1): int { return $this->base + $receiver; });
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
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('MacroFixture\\', true).')) { require_once __DIR__.\'/../app/Counter.php\'; } });');
    $config = new Configuration($root, passes: ['macros'], intrinsics: ['macros.static']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    if (count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'macros' && $d->status === 'compiled')) !== 3) {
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
$results[] = MacroFixture\execute($counter);
MacroFixture\alternate();
$results[] = MacroFixture\execute($counter);
MacroFixture\Counter::macro('add', function (int $receiver) { return 99 + $receiver; });
$results[] = MacroFixture\execute($counter);
MacroFixture\captured(7);
$results[] = $counter->captured();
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
    echo "PASS: compiled private-scope macro bodies, named arguments, registration changes, capture fallback and flush.\n";
} finally {
    Filesystem::remove($root);
}
