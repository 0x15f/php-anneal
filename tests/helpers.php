<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

function helperChild(string $script, string $mode): array
{
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $script, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

$root = sys_get_temp_dir().'/anneal-helpers-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/app/Calls.php', <<<'SOURCE'
<?php declare(strict_types=1);
namespace HelperFixture;
use function app as service;
use function resolve as resolved;
function instance() { return \app(); }
function imported() { return service('value'); }
function canonical() { return \app('value'); }
function resolveValue() { return resolved('value'); }
function named() { return \app(parameters: ['suffix' => 'named'], abstract: 'factory'); }
function parameters() { return \resolve('factory', ['suffix' => 'array']); }
function nullAbstract() { return \app(null, ['ignored' => [1, true, null, \stdClass::class]]); }
function dynamic() { return \app(switchContainer()); }
function switchContainer() { \Illuminate\Container\Container::setInstance($GLOBALS['next']); return 'value'; }
function invalid() { return \app('value', null); }
function overflow() { return \app('value', ['MAX_INT_LITERAL' => 1, 2]); }
function missing() { return \resolve(); }
function firstClass() { return \app(...); }
function consume(&$value) { $value = 'reference'; return $value; }
function argumentReference() { return consume(\app('value')); }
function &referenceReturn() { return \app('value'); }
function namespaced() { return app('value'); }
trait NamespaceCalls { public function value() { return app('value'); } }
class First { use NamespaceCalls; }
class Second { use NamespaceCalls; }
SOURCE);
    file_put_contents($root.'/app/Calls.php', str_replace('MAX_INT_LITERAL', (string) PHP_INT_MAX, file_get_contents($root.'/app/Calls.php')));
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    $config = new Configuration($root, passes: ['helpers']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse(file_get_contents($root.'/.anneal/source/app/Calls.php'));
    $finder = new NodeFinder;
    foreach (['instance', 'imported', 'canonical', 'resolveValue', 'named', 'parameters', 'nullAbstract'] as $name) {
        $function = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Function_ && $node->name->toString() === $name);
        if ($finder->findFirst($function->stmts, static fn ($node) => $node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->class->toString() === 'Illuminate\\Container\\Container') === null) {
            throw new RuntimeException('Missing inlined helper body: '.$name);
        }
    }
    foreach (['dynamic', 'invalid', 'missing', 'firstClass', 'namespaced', 'argumentReference', 'referenceReturn', 'overflow'] as $name) {
        $function = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Function_ && $node->name->toString() === $name);
        if ($finder->findFirstInstanceOf($function->stmts, Node\Expr\Ternary::class) !== null) {
            throw new RuntimeException('Helper boundary did not retain native syntax: '.$name);
        }
    }
    $helper = (new ReflectionFunction('app'))->getFileName();
    if (($manifest['provenance']['external_files'][$helper] ?? null) !== hash_file('sha256', $helper)) {
        throw new RuntimeException('Helper source was not fingerprinted.');
    }
    Filesystem::write($root.'/override.php', <<<'SOURCE'
<?php
function app($abstract = null, array $parameters = []) { return $abstract === null ? 'custom-instance' : 'custom-'.$abstract; }
SOURCE);
    Filesystem::write($root.'/resolve-override.php', '<?php function resolve($name, array $parameters = []) { return \'custom-resolve-\'.$name; }');
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
$mode = $argv[1];
if (str_contains($mode, 'custom')) { require __DIR__.'/override.php'; }
if (str_contains($mode, 'resolve-override')) { require __DIR__.'/resolve-override.php'; }
require __DIR__.'/vendor/autoload.php';
if (str_contains($mode, 'custom')) {
    try { \Anneal\Compiler\HelperRecipe::make('app', __DIR__); throw new RuntimeException('Custom helper recipe was accepted.'); }
    catch (\LogicException $error) { if ($error->getMessage() !== 'Custom helper policy retains the original function call.') { throw $error; } }
}
$compiled = str_starts_with($mode, 'compiled');
if ($compiled) { require __DIR__.'/.anneal/autoload.php'; }
require __DIR__.($compiled ? '/.anneal/source' : '').'/app/Calls.php';
function container($value) {
    $container = new \Illuminate\Container\Container;
    $container->instance('value', $value);
    $container->bind('factory', fn ($container, $parameters) => $container->make('value').'-'.$parameters['suffix']);
    return $container;
}
\Illuminate\Container\Container::setInstance(null);
try { HelperFixture\overflow(); throw new LogicException('Expected array index overflow.'); }
catch (Error $error) {}
if ((new ReflectionProperty(\Illuminate\Container\Container::class, 'instance'))->getValue() !== null) { throw new RuntimeException('Throwing array argument moved after container initialization.'); }
$first = container('first'); $second = container('second');
\Illuminate\Container\Container::setInstance($first);
$results = [];
foreach ([fn () => HelperFixture\instance() === $first, fn () => HelperFixture\imported(), fn () => HelperFixture\canonical(), fn () => HelperFixture\resolveValue(), fn () => HelperFixture\named(), fn () => HelperFixture\parameters(), fn () => HelperFixture\nullAbstract() === $first] as $case) { $results[] = $case(); }
\Illuminate\Container\Container::setInstance($second);
$results[] = HelperFixture\canonical();
$GLOBALS['next'] = $first;
$results[] = HelperFixture\dynamic();
$results[] = HelperFixture\firstClass()('value');
$warnings = [];
set_error_handler(function ($severity, $message) use (&$warnings) { $warnings[] = $severity; return true; });
$results[] = HelperFixture\argumentReference();
$reference =& HelperFixture\referenceReturn();
$results[] = $reference;
restore_error_handler();
if (count($warnings) !== 2) { throw new RuntimeException('Reference syntax controls were not exercised.'); }

foreach ([fn () => HelperFixture\invalid(), fn () => HelperFixture\missing()] as $case) {
    try { $case(); $results[] = 'accepted'; } catch (Throwable $error) { $results[] = $error::class; }
}
$results[] = HelperFixture\namespaced();
$results[] = (new HelperFixture\First)->value();
require __DIR__.'/namespace.php';
$results[] = HelperFixture\namespaced();
$results[] = (new HelperFixture\First)->value();
$results[] = (new HelperFixture\Second)->value();
for ($i = 0; $i < 512; $i++) { HelperFixture\canonical(); }
\Illuminate\Container\Container::setInstance($second);
$results[] = HelperFixture\canonical();
if ($compiled && ! str_contains($mode, 'custom') && \Anneal\Generated\HelperGuards::$app !== true) { throw new RuntimeException('Helper path was not activated.'); }
if ($compiled && str_contains($mode, 'resolve-override') && \Anneal\Generated\HelperGuards::$resolve !== false) { throw new RuntimeException('Custom resolve definition was not rejected.'); }
if ($compiled && str_contains($mode, 'custom') && \Anneal\Generated\HelperGuards::$app !== false) { throw new RuntimeException('Custom global helper was not rejected by the guard.'); }
if ((bool) ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0' && ! (opcache_get_status(false)['jit']['on'] ?? false)) { throw new RuntimeException('Requested JIT is inactive.'); }
echo json_encode($results, JSON_THROW_ON_ERROR);
SOURCE);
    Filesystem::write($root.'/namespace.php', '<?php namespace HelperFixture; function app($value) { return "namespace-".$value; }');
    foreach (['' => [true, 'first', 'first', 'first', 'first-named', 'first-array', true, 'second', 'first', 'first', 'reference', 'first', TypeError::class, ArgumentCountError::class, 'first', 'first', 'first', 'first', 'namespace-value', 'second'], '-custom' => null, '-resolve-override' => null] as $suffix => $expected) {
        [$nativeCode, $native, $nativeError] = helperChild($root.'/run.php', 'native'.$suffix);
        [$compiledCode, $compiled, $compiledError] = helperChild($root.'/run.php', 'compiled'.$suffix);
        if ($nativeCode !== 0 || $compiledCode !== 0 || $native !== $compiled || $nativeError !== '' || $compiledError !== '') {
            throw new RuntimeException('Helper parity differs: '.$native.' '.$compiled.' '.$nativeError.$compiledError);
        }
        if ($expected !== null && json_decode($native, true, flags: JSON_THROW_ON_ERROR) !== $expected) {
            throw new RuntimeException('Helper controls did not exercise container swaps or namespace resolution caching: '.$native);
        }
    }
    Filesystem::write($root.'/policy.php', <<<'SOURCE'
<?php
function app($abstract = null, array $parameters = []) {
    if (is_null($abstract)) { return \Illuminate\Container\Container::getInstance(); }
    return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
}
SOURCE);
    Filesystem::write($root.'/policy-project/app/Calls.php', '<?php namespace HelperPolicyFixture; function current() { return \app(); }');
    Filesystem::write($root.'/policy-project/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';');
    Filesystem::write($root.'/policy-check.php', <<<'SOURCE'
<?php
require __DIR__.'/policy.php';
require __DIR__.'/vendor/autoload.php';
$config = new \Anneal\Configuration(__DIR__.'/policy-project', passes: ['helpers']);
\Anneal\Project::load($config, false);
$manifest = (new \Anneal\Compiler\Compiler)->run($config);
$file = __DIR__.'/policy.php';
if (($manifest['provenance']['external_files'][$file] ?? null) !== hash_file('sha256', $file)) { throw new RuntimeException('External helper metadata was omitted.'); }
\Anneal\Runtime\Artifact::verify(__DIR__.'/policy-project/.anneal');
file_put_contents($file, "\n// Changed helper policy file.\n", FILE_APPEND);
try { \Anneal\Runtime\Artifact::verify(__DIR__.'/policy-project/.anneal'); throw new LogicException('Stale external helper accepted.'); }
catch (RuntimeException $error) { if ($error->getMessage() !== 'Build is stale: external metadata file changed.') { throw $error; } }
echo 'verified';
SOURCE);
    [$policyCode, $policy, $policyError] = helperChild($root.'/policy-check.php', 'policy');
    if ($policyCode !== 0 || $policy !== 'verified' || $policyError !== '') {
        throw new RuntimeException('External helper provenance verification failed: '.$policy.$policyError);
    }
    echo "PASS: canonical/imported helpers, current-container swaps, argument ordering, custom globals, native signature errors and namespace/trait resolution caches.\n";
} finally {
    Filesystem::remove($root);
}
