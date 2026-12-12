<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixtures/Services.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Runtime\Artifact;
use Elide\Source\ApplicationMetadata;
use Elide\Support\Filesystem;
use Elide\Tests\Fixtures\AttributedService;
use Elide\Tests\Fixtures\CustomFacade;
use Elide\Tests\Fixtures\Leaf;
use Elide\Tests\Fixtures\Left;
use Elide\Tests\Fixtures\OptionalService;
use Elide\Tests\Fixtures\OtherLeaf;
use Elide\Tests\Fixtures\Port;
use Elide\Tests\Fixtures\PrimitiveService;
use Elide\Tests\Fixtures\ReferenceService;
use Elide\Tests\Fixtures\Right;
use Elide\Tests\Fixtures\Root;
use Elide\Tests\Fixtures\Target;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Synthetic\Location;

$count = 0;
function check(bool $condition, string $message): void
{
    global $count;
    $count++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
function rejects(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (Throwable) {
        check(true, $message);

        return;
    }
    check(false, $message);
}

$root = sys_get_temp_dir().'/elide-test-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    $config = new Configuration($root, classes: [Leaf::class, OtherLeaf::class, Left::class, Right::class, Root::class,
        OptionalService::class, PrimitiveService::class, AttributedService::class, ReferenceService::class], intrinsics: ['framework.stock-helpers']);
    $manifest = (new Compiler)->run($config);
    check(count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'container' && $d->status === 'compiled')) === 9, 'Expected constructor eligibility');
    check(count(array_filter($manifest['diagnostics'], fn ($d) => $d->status === 'fallback')) === 0, 'Supported constructor forms compile');
    require $root.'/.elide/autoload.php';
    $normal = new Container;
    $generated = new Elide\Generated\Container;
    $metadataContainer = new Container;
    $metadataContainer->bind(Port::class, Leaf::class);
    $metadataContainer->bind('opaque', static function () {
        throw new RuntimeException('Must not instantiate during compilation');
    });
    $metadata = ApplicationMetadata::capture($metadataContainer);
    check($metadata['classes'] === [Leaf::class], 'Class registration recipe captured');
    check($metadata['registrations']['opaque']['recipe'] === null, 'Arbitrary factory remains opaque');
    foreach ([$normal, $generated] as $container) {
        $container->bind(Port::class, Leaf::class);
        $first = $container->make(Root::class);
        check($first->left->leaf !== $first->right->leaf, 'Transient identity');
        $container->when(Left::class)->needs(Port::class)->give(OtherLeaf::class);
        check($container->make(Left::class)->leaf instanceof OtherLeaf, 'Contextual binding');
        $override = new Leaf;
        check($container->make(Left::class, ['leaf' => $override])->leaf === $override, 'Parameter override');
        $container->scoped(Root::class);
        $scoped = $container->make(Root::class);
        check($scoped === $container->make(Root::class), 'Scoped identity');
        $container->forgetScopedInstances();
        check($scoped !== $container->make(Root::class), 'Scope reset');
        $container->singleton(Right::class);
        check($container->make(Right::class) === $container->make(Right::class), 'Singleton identity');
        $container->forgetInstance(Right::class);
        $container->bind(Right::class);
        $container->bind(Port::class, OtherLeaf::class);
        check($container->make(Right::class)->leaf instanceof OtherLeaf, 'Rebinding');
        $seen = 0;
        $container->resolving(Right::class, function () use (&$seen) {
            $seen++;
        });
        $container->make(Right::class);
        check($seen === 1, 'Resolving hooks');
        $container->when(PrimitiveService::class)->needs('$name')->give('synthetic');
        check($container->make(PrimitiveService::class)->name === 'synthetic', 'Required primitive compilation');
        check($container->make(OptionalService::class) instanceof OptionalService, 'Optional fallback');
        check($container->make(AttributedService::class) instanceof AttributedService, 'Class attribute construction');
    }
    Filesystem::remove($root.'/.elide');
    $source = <<<'PHP'
<?php
namespace Synthetic;
use Elide\Tests\Fixtures\CustomFacade as F;
function run($name) { return F::greet(name: $name, suffix: '?'); }
function changed($callback) { return F::greet($callback()); }
function reference(&$value) { return F::reference($value); }
function missing() { return F::greet('missing'); }
function location() { return [__FILE__, __DIR__, __LINE__]; }
final class Location { public const FILE = __FILE__; public string $directory = __DIR__; }
PHP;
    Filesystem::write($root.'/app/example.php', $source);
    $manifest = (new Compiler)->run(new Configuration($root, passes: ['facades']));
    check(count(array_filter($manifest['diagnostics'], fn ($d) => $d->pass === 'facades' && $d->status === 'compiled')) === 4, 'Facade rewrite count');
    // A second artifact's proxy class names are stable and not already loaded.
    require $root.'/.elide/Facades.php';
    Artifact::activate($root.'/.elide');
    $app = new Container;
    $app->instance('fixture', new Target);
    Facade::setFacadeApplication($app);
    Facade::clearResolvedInstances();
    require $root.'/.elide/source/app/example.php';
    check(Synthetic\run('Ada') === 'first:Ada?', 'Named facade arguments');
    check(Synthetic\run(12) === 'first:12?', 'Facade magic retains weak scalar coercion');
    check(Synthetic\changed(function () {
        CustomFacade::swap(new Target('second'));

        return 'Ada';
    }) === 'second:Ada!', 'Facade root selected after argument evaluation');
    CustomFacade::swap(new Target('third'));
    check(Synthetic\run('Ada') === 'third:Ada?', 'Facade swap');
    $value = 'original';
    $originalResult = CustomFacade::reference($value);
    check($value === 'original', 'Control facade reference semantics');
    $compiledResult = Synthetic\reference($value);
    check($compiledResult === $originalResult && $value === 'original', 'Compiled reference semantics');
    check(Synthetic\location() === [$root.'/app/example.php', $root.'/app', 8], 'Original file and line identity');
    check($root.'/app/example.php' === Location::FILE && (new Location)->directory === $root.'/app', 'Constant-expression source locations');
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
    rejects(fn () => Synthetic\missing(), 'Missing root failure');
    check(Artifact::verify($root.'/.elide')['compiler'] === Compiler::VERSION, 'Artifact integrity');
    $originalManifest = file_get_contents($root.'/.elide/manifest.json');
    foreach (['format' => 0, 'compiler' => 'incompatible', 'php' => '0.0.0'] as $field => $value) {
        $changed = json_decode($originalManifest, true, flags: JSON_THROW_ON_ERROR);
        $changed[$field] = $value;
        Filesystem::write($root.'/.elide/manifest.json', json_encode($changed, JSON_THROW_ON_ERROR));
        rejects(fn () => Artifact::verify($root.'/.elide'), 'Incompatible artifact metadata rejected: '.$field);
    }
    Filesystem::write($root.'/.elide/manifest.json', $originalManifest);

    Filesystem::write($root.'/app/added.php', '<?php');
    rejects(fn () => Artifact::verify($root.'/.elide'), 'New source invalidates build');
    unlink($root.'/app/added.php');
    Filesystem::write($root.'/app/example.php', $source."\n// changed\n");
    rejects(fn () => Artifact::verify($root.'/.elide'), 'Changed source invalidates build');
    Filesystem::write($root.'/app/example.php', $source);
    rejects(fn () => (new Compiler)->run(new Configuration($root)), 'Existing output not overwritten');
    rejects(fn () => new Configuration($root, output: '../escape'), 'Traversal rejected');
    rejects(fn () => new Configuration($root, output: 'app'), 'Source output collision rejected');
    if (function_exists('symlink')) {
        symlink(dirname($root), $root.'/escape');
        rejects(fn () => Filesystem::within($root, 'escape/destination'), 'Output symlink escape rejected');
        unlink($root.'/escape');
    }
    echo "PASS: $count checks.\n";
} finally {
    Filesystem::remove($root);
}
