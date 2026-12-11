<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\ClassResolutionPolicy;
use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;

interface ApplicationDiPort
{
    public function value(): int;
}
class ApplicationDiLeaf implements ApplicationDiPort
{
    public function value(): int
    {
        return 2;
    }
}
class ApplicationDiOther implements ApplicationDiPort
{
    public function value(): int
    {
        return 9;
    }
}
class ApplicationDiBranch
{
    public function __construct(public ApplicationDiPort $port) {}
}
class ApplicationDiRoot
{
    public function __construct(public ApplicationDiBranch $branch, public ApplicationDiPort $port) {}

    public function value(): int
    {
        return $this->branch->port->value() + $this->port->value();
    }
}
class ApplicationDiOptional
{
    public function __construct(public ?ApplicationDiPort $port = null) {}
}
class ApplicationDiScope
{
    public function __construct(public int $value) {}
}
class ApplicationDiScopedConsumer
{
    public function __construct(public ApplicationDiScope $scope) {}
}
class ApplicationDiProvider extends ServiceProvider implements DeferrableProvider
{
    public function register()
    {
        $this->app->singleton(ApplicationDiPort::class, ApplicationDiLeaf::class);
    }

    public function provides()
    {
        return [ApplicationDiPort::class];
    }
}
class ApplicationDiAudit extends Application
{
    public array $observed = [];

    public function bound($abstract)
    {
        $this->observed[] = $abstract;

        return parent::bound($abstract);
    }
}

$root = sys_get_temp_dir().'/anneal-application-di-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    $classes = [ApplicationDiLeaf::class, ApplicationDiOther::class, ApplicationDiBranch::class, ApplicationDiRoot::class, ApplicationDiOptional::class, ApplicationDiScope::class, ApplicationDiScopedConsumer::class];
    (new Compiler)->run(new Configuration($root, classes: $classes, passes: ['container']));
    require $root.'/.anneal/autoload.php';
    eval('class ApplicationDiCompiledAudit extends \\Anneal\\Generated\\Application { public array $observed = []; public function bound($abstract) { $this->observed[] = $abstract; return parent::bound($abstract); } }');
    $outputs = [];
    foreach ([new ApplicationDiAudit($root), new ApplicationDiCompiledAudit($root)] as $app) {
        $app->observed = [];
        $row = [$app->make(ApplicationDiOptional::class)->port];
        $app->setDeferredServices([ApplicationDiPort::class => ApplicationDiProvider::class]);
        $row[] = $app->make(ApplicationDiOptional::class)->port->value();
        $row[] = $app->make(ApplicationDiRoot::class)->value();
        $app->bind(ApplicationDiPort::class, ApplicationDiOther::class);
        $row[] = $app->make(ApplicationDiRoot::class)->value();
        $app->when(ApplicationDiRoot::class)->needs(ApplicationDiPort::class)->give(ApplicationDiLeaf::class);
        $row[] = $app->make(ApplicationDiRoot::class)->value();
        $next = 0;
        $app->scoped(ApplicationDiScope::class, static function () use (&$next) {
            return new ApplicationDiScope(++$next);
        });
        $first = $app->make(ApplicationDiScopedConsumer::class)->scope;
        $second = $app->make(ApplicationDiScopedConsumer::class)->scope;
        $app->forgetScopedInstances();
        $third = $app->make(ApplicationDiScopedConsumer::class)->scope;
        $row[] = [$first->value, $second->value, $third->value, $first === $second, $first !== $third];
        $outputs[] = [$row, $app->observed];
    }
    if ($outputs[0] !== $outputs[1] || $outputs[0][0] !== [null, 2, 4, 18, 11, [1, 1, 2, true, true]]) {
        throw new RuntimeException('Real application DI or bound() call ordering changed: '.json_encode($outputs));
    }
    $policy = (new ReflectionClass(Anneal\Generated\Application::class))->getStaticPropertyValue('__annealBuildCallbacks');
    if (($policy[ApplicationDiCompiledAudit::class] ?? null) !== ClassResolutionPolicy::boundOnlyForDefaults()) {
        throw new RuntimeException('Application constructor specialization did not match the proven protocol.');
    }
    $source = file_get_contents((new ReflectionClass(Container::class))->getFileName());
    $source = preg_replace('/(\$className\s*(?:\?\?=|=)\s*Util::getParameterClassName\(\$parameter\);)/', '$1 $this->bound(\'compiler-probe\');', $source, 1, $sites);
    if ($sites !== 1) {
        throw new RuntimeException('SDK policy fixture requires one class-name assignment.');
    }
    Filesystem::write($root.'/sdk.php', $source);
    Filesystem::write($root.'/probe.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; require __DIR__.\'/sdk.php\';'.<<<'SOURCE'
class ProbeLeaf {}
class ProbeRoot { public function __construct(public ProbeLeaf $leaf) {} }
class ProbeApplication extends \Illuminate\Foundation\Application { public array $calls = []; public function bound($abstract) { $this->calls[] = $abstract; return parent::bound($abstract); } }
if (\Anneal\Compiler\ClassResolutionPolicy::boundOnlyForDefaults()) { throw new RuntimeException('Modified SDK policy was accepted.'); }
(new \Anneal\Compiler\Compiler)->run(new \Anneal\Configuration(__DIR__, output: '.probe', classes: [ProbeLeaf::class, ProbeRoot::class], passes: ['container']));
require __DIR__.'/.probe/autoload.php';
eval('class GeneratedProbeApplication extends \\Anneal\\Generated\\Application { public array $calls = []; public function bound($abstract) { $this->calls[] = $abstract; return parent::bound($abstract); } }');
$rows = [];
foreach ([new ProbeApplication(__DIR__), new GeneratedProbeApplication(__DIR__)] as $app) { $app->calls = []; if (! $app->make(ProbeRoot::class)->leaf instanceof ProbeLeaf) { throw new RuntimeException('Modified policy lost its result.'); } $rows[] = $app->calls; }
if ($rows[0] !== $rows[1] || ! in_array('compiler-probe', $rows[0], true)) { throw new RuntimeException('Modified bound() call ordering was lost.'); }
$policy = (new ReflectionClass(\Anneal\Generated\Application::class))->getStaticPropertyValue('__annealBuildCallbacks');
if (($policy[GeneratedProbeApplication::class] ?? null) !== false) { throw new RuntimeException('Unproven application policy did not retain native construction.'); }
echo 'fallback';
SOURCE);
    $command = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $root.'/probe.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $output !== 'fallback' || $error !== '') {
        throw new RuntimeException('Unproven SDK policy fallback failed: '.$output.$error);
    }
    echo "PASS: real Application constructor plans, live bound() overrides, optional/deferred services, rebinding/contextual bindings and scoped lifetime reset.\n";
} finally {
    Filesystem::remove($root);
}
