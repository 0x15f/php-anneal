<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Support\Filesystem;

$package = dirname(__DIR__);
$root = sys_get_temp_dir().'/anneal-cli-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
$count = 0;
function run(array $arguments): array
{
    $pipes = [];
    $process = proc_open($arguments, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot launch child process.');
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out, $err];
}
function expect(bool $ok, string $message): void
{
    global $count;
    $count++;
    if (! $ok) {
        throw new RuntimeException($message);
    }
}
try {
    $cli = [PHP_BINARY, $package.'/bin/anneal'];
    [$code] = run([...$cli, 'init', '--project='.$root]);
    expect($code === 0, 'CLI init');
    Filesystem::write($root.'/app/Greeting.php', <<<'PHP'
<?php
namespace Demo;
final class Greeting
{
    public static function message(): string
    {
        return \Illuminate\Support\Facades\DB::raw('count(*)')->getValue(new \Illuminate\Database\Query\Grammars\Grammar(new \Illuminate\Database\Connection(null)));
    }
}
PHP);
    // Synthetic application autoloader: no dependency on another local project.
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export($package.'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === \'Demo\\Greeting\') { require __DIR__.\'/../app/Greeting.php\'; } });');
    Filesystem::write($root.'/anneal.php', "<?php return ['sources' => ['app'], 'output' => '.anneal', 'passes' => ['container', 'raw', 'facades'], 'intrinsics' => ['db.raw']];\n");
    [$code, $output, $error] = run([...$cli, 'analyze', '--project='.$root, '--json']);
    expect($code === 0, 'CLI analyze: '.$error);
    $analysis = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect(count(array_filter($analysis['diagnostics'], fn ($d) => $d['pass'] === 'raw' && $d['status'] === 'compiled')) === 1, 'Raw intrinsic planned');
    expect(! is_dir($root.'/.anneal'), 'Analyze does not write output');
    [$code, , $error] = run([...$cli, 'compile', '--project='.$root]);
    expect($code === 0, 'CLI compile: '.$error);
    expect(file_get_contents($root.'/.anneal/.gitignore') === "*\n", 'Application artifacts ignore their own contents by default');
    [$code, , $error] = run([...$cli, 'verify', '--project='.$root]);
    expect($code === 0, 'CLI verify: '.$error);
    Filesystem::write($root.'/activate.php', '<?php require '.var_export($package.'/vendor/autoload.php', true).'; require __DIR__.\'/.anneal/autoload.php\'; echo Demo\\Greeting::message();');
    [$code, $output, $error] = run([PHP_BINARY, $root.'/activate.php']);
    expect($code === 0 && $output === 'count(*)', 'Fresh-process overlay activation: '.$error);
    [$code] = run([...$cli, 'compile', '--project='.$root]);
    expect($code === 1, 'Existing build fails without overwrite');
    [$code] = run([...$cli, 'clean', '--project='.$root]);
    expect($code === 0 && ! is_dir($root.'/.anneal'), 'CLI clean');
    [$code] = run([...$cli, 'compile', '--project='.$root, '--strict']);
    expect($code === 2 && ! is_dir($root.'/.anneal'), 'Strict compilation refuses dynamic cases without writing');
    Filesystem::write($root.'/.anneal/unrelated', 'leave me');
    [$code] = run([...$cli, 'clean', '--project='.$root]);
    expect($code === 1 && is_file($root.'/.anneal/unrelated'), 'Clean refuses unrelated directory');
    Filesystem::remove($root.'/.anneal');
    Filesystem::write($root.'/app/includes.php', '<?php function includeFixture($path) { return require $path; }');
    [$code, $output, $error] = run([...$cli, 'compile', '--project='.$root, '--json']);
    expect($code === 0, 'Conservative include build: '.$error);
    $manifest = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect(count(array_filter($manifest['diagnostics'], fn ($d) => $d['pass'] === 'source-overlay' && $d['status'] === 'fallback')) === 1, 'Include limitation is explicit');
    expect(! is_dir($root.'/.anneal/source'), 'Unsupported file identity does not silently rewrite other source files');
    [$code] = run([...$cli, 'clean', '--project='.$root]);
    expect($code === 0, 'Clean owned fallback build');
    $lock = fopen($root.'/.anneal.lock', 'c');
    flock($lock, LOCK_EX);
    [$code, , $error] = run([...$cli, 'compile', '--project='.$root]);
    expect($code === 1 && str_contains($error, 'Another compiler process'), 'Concurrent build lock respected');
    expect(! is_dir($root.'/.anneal') && glob($root.'/.anneal-staging-*') === [], 'Failed build leaves no partial artifact');
    flock($lock, LOCK_UN);
    fclose($lock);
    Filesystem::write($root.'/anneal.php', "<?php return ['sources' => ['app'], 'bootstrap' => 'bootstrap.php'];\n");
    Filesystem::write($root.'/bootstrap.php', '<?php return new \\Anneal\\Profiling\\Container;');
    Filesystem::write($root.'/runner.php', '<?php return static function ($app) { $app->make(\\stdClass::class); $app->make(\\stdClass::class); $app->call(static fn ($value) => 2, [\'value\' => \'synthetic-profile-secret\']); };');
    [$code, $output, $error] = run([...$cli, 'profile', '--project='.$root, '--boot', '--runner=runner.php']);
    expect($code === 0, 'CLI profile: '.$error);
    $profile = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect($profile['workload']['stdClass']['calls'] === 2, 'CLI profile captures workload separately');
    expect($profile['profile_format'] === 1 && $profile['calls']['boot'] === [] && $profile['calls']['workload']['closure:runner.php:1']['calls'] === 1, 'CLI callback attribution has separate boot/workload phases');
    expect($profile['duration_ns']['workload'] > 0 && ! str_contains($output, 'synthetic-profile-secret') && ! str_contains($output, $root), 'CLI profile records duration without argument values or absolute project paths');
    echo "PASS: $count CLI checks.\n";
} finally {
    Filesystem::remove($root);
}
