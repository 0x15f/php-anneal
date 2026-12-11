<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-dispatch-identity-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Counter.php', <<<'SOURCE'
<?php
namespace DispatchIdentity;
class Counter { use \Illuminate\Support\Traits\Macroable; }
SOURCE);
    Filesystem::write($root.'/app/Calls.php', <<<'SOURCE'
<?php
namespace DispatchIdentity;
class Calls
{
    public static function register(): mixed
    {
        return Counter::macro('add', function (int $amount): int { return $amount + 5; });
    }
    public static function &registerReference(): mixed
    {
        return Counter::macro('add', function (int $amount): int { return $amount + 5; });
    }
    public static function execute(Counter $counter): array
    {
        $amount = 3;
        $result = $counter->add($amount);
        return [$result, $amount];
    }
    public static function hidden(Counter $counter): mixed { return $counter->add(3); }
}
SOURCE);
    Filesystem::write($root.'/app/QueryCalls.php', <<<'SOURCE'
<?php
namespace DispatchIdentity;
class QueryCalls
{
    public static function execute(\Illuminate\Database\Eloquent\Builder $builder): array
    {
        $amount = 3;
        $result = $builder->limit($amount);
        return [$result, $amount];
    }
    public static function hidden(\Illuminate\Database\Eloquent\Builder $builder): mixed { return $builder->toSql(); }
}
SOURCE);
    Filesystem::write($root.'/query-alternative.php', <<<'SOURCE'
<?php
namespace Illuminate\Database\Eloquent;
class Builder
{
    public function limit(int &$amount): string { $amount = 29; return 'alternative-query'; }
    private function toSql(): string { return 'private-query'; }
}
SOURCE);
    Filesystem::write($root.'/alternative.php', <<<'SOURCE'
<?php
namespace DispatchIdentity;
class Counter
{
    public static string $registered = 'alternative-registration';
    public static function &macro($name, $body): string { return self::$registered; }
    public function add(int &$amount): int { $amount = 19; return 23; }
}
SOURCE);
    Filesystem::write($root.'/private.php', <<<'SOURCE'
<?php
namespace DispatchIdentity;
class Counter
{
    public static function macro($name, $body): string { return 'private-registration'; }
    private function add(int $amount): int { return 23; }
}
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if (str_starts_with($class, \'DispatchIdentity\\\\\')) { require_once __DIR__.\'/../app/\'.substr($class, strlen(\'DispatchIdentity\\\\\')).\'.php\'; } });');
    $config = new Configuration($root, passes: ['macros'], intrinsics: ['macros.static']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    if (count(array_filter($manifest['diagnostics'], static fn ($d) => $d->pass === 'macros' && $d->status === 'compiled')) !== 4) {
        throw new RuntimeException('Dispatch identity fixture did not produce two recipes and two guarded call sites.');
    }
    (new Compiler)->run(new Configuration($root, output: '.query', passes: ['eloquent'], intrinsics: ['release.immutable']));
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
if (ini_get('opcache.enable_cli')) {
    $status = opcache_get_status(false);
    if (!($status['opcache_enabled'] ?? false) || (ini_get('opcache.jit') === 'tracing' && !($status['jit']['on'] ?? false))) { throw new RuntimeException('Requested opcode cache/JIT was not active.'); }
}
if ($argv[2] === 'eloquent') {
    require __DIR__.'/query-alternative.php';
    if ($argv[1] === 'compiled') { require __DIR__.'/.query/autoload.php'; }
    $builder = new Illuminate\Database\Eloquent\Builder;
    for ($i = 0; $i < 512; $i++) { $result = DispatchIdentity\QueryCalls::execute($builder); }
    try { DispatchIdentity\QueryCalls::hidden($builder); }
    catch (Throwable $error) { $result[] = [$error::class, $error->getMessage()]; }
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}
if ($argv[1] === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
if (in_array($argv[2], ['alternative', 'private'], true)) { require __DIR__.'/'.$argv[2].'.php'; }
if ($argv[2] !== 'cold') { class_exists(DispatchIdentity\Counter::class); }
$result = DispatchIdentity\Calls::register();
$counter = new DispatchIdentity\Counter;
if ($argv[1] === 'compiled' && $argv[2] === 'hot' && !array_filter(get_class_methods($counter), static fn ($name) => str_starts_with($name, '__anneal_body_'))) { throw new RuntimeException('Hot macro fixture did not load the compiled methods.'); }
try {
    for ($i = 0; $i < 512; $i++) { $call = $argv[2] === 'private' ? DispatchIdentity\Calls::hidden($counter) : DispatchIdentity\Calls::execute($counter); }
} catch (Throwable $error) { $call = [$error::class, $error->getMessage()]; }
if ($argv[2] === 'alternative') {
    $registration =& DispatchIdentity\Calls::registerReference();
    $registration = 'changed';
    $call[] = DispatchIdentity\Counter::$registered;
}
echo json_encode([$result, $call], JSON_THROW_ON_ERROR);
SOURCE);
    foreach (['cold', 'hot', 'alternative', 'private', 'eloquent'] as $mode) {
        $results = [];
        foreach (['original', 'compiled'] as $type) {
            $command = [PHP_BINARY, $root.'/run.php', $type, $mode];
            if (ini_get('opcache.enable_cli')) {
                $command = [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0',
                    '-d', 'opcache.jit='.ini_get('opcache.jit'), '-d', 'opcache.jit_buffer_size='.ini_get('opcache.jit_buffer_size'),
                    $root.'/run.php', $type, $mode];
            }
            $pipes = [];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Dispatch identity fixture failed: '.$err);
            }
            $results[$type] = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        }
        if ($results['original'] !== $results['compiled']) {
            throw new RuntimeException('Definition substitution changed argument binding, registration return or lexical scope: '.$mode.' '.json_encode($results));
        }
        if (($mode === 'eloquent' && ($results['compiled'][0] !== 'alternative-query' || $results['compiled'][1] !== 29 || ! str_contains($results['compiled'][2][1], 'DispatchIdentity\\QueryCalls')))
            || ($mode === 'alternative' && $results['compiled'] !== ['alternative-registration', [23, 19, 'changed']])
            || ($mode === 'private' && ! str_contains($results['compiled'][1][1], 'DispatchIdentity\\Calls'))
            || (in_array($mode, ['cold', 'hot'], true) && $results['compiled'] !== [null, [8, 3]])) {
            throw new RuntimeException('Dispatch identity fixture controls failed: '.$mode);
        }
    }
    echo "PASS: dispatch definition substitution, reference binding, lexical visibility, registration return and cold-load fallback.\n";
} finally {
    Filesystem::remove($root);
}
