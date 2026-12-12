<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Generated\BuildsServices;
use Elide\Generated\CallsServices;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\SelfBuilding;
use Illuminate\Foundation\Application;

if (! interface_exists(SelfBuilding::class)) {
    echo "SKIP: installed Laravel has no SelfBuilding contract.\n";

    return;
}

final class SelfLeaf {}
final class SelfService implements SelfBuilding
{
    public static bool $fail = false;

    public function __construct(public SelfLeaf $leaf, public string $label = 'default') {}

    public static function newInstance(Container $container): self
    {
        if (self::$fail) {
            throw new RuntimeException('factory failed');
        }

        return $container->make(self::class);
    }
}
class SelfContainer extends Container
{
    public int $factories = 0;

    protected function buildSelfBuildingInstance($concrete, $reflector)
    {
        $this->factories++;

        return parent::buildSelfBuildingInstance($concrete, $reflector);
    }
}

$root = sys_get_temp_dir().'/elide-self-building-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    (new Compiler)->run(new Configuration($root, classes: [SelfService::class, SelfLeaf::class], passes: ['container', 'methods'], intrinsics: ['framework.stock-helpers']));
    $source = file_get_contents($root.'/.elide/BuildsServices.php');
    if (! str_contains($source, 'buildSelfBuildingInstance')) {
        throw new RuntimeException('Self-building construction was not compiled.');
    }
    require $root.'/.elide/autoload.php';
    $results = [];
    foreach ([new SelfContainer, new class extends SelfContainer
    {
        use BuildsServices, CallsServices;
    }] as $container) {
        $container->instance(Container::class, $container);
        $container->when(SelfService::class)->needs('$label')->give('context');
        $first = $container->make(SelfService::class);
        $override = $container->make(SelfService::class, ['label' => 'override']);
        SelfService::$fail = true;
        try {
            $container->make(SelfService::class);
            throw new LogicException('Expected factory failure.');
        } catch (RuntimeException $error) {
            $message = $error->getMessage();
        } finally {
            SelfService::$fail = false;
        }
        $last = $container->make(SelfService::class);
        $results[] = [$first->label, $override->label, $message, $last->label, $container->factories, $first !== $last];
    }
    // Laravel 12 retains callable context after failure; 13 unwinds it.
    $factoryCount = version_compare(Application::VERSION, '13.0.0', '<') ? 3 : 4;
    if ($results[0] !== $results[1] || $results[0] !== ['context', 'context', 'factory failed', 'context', $factoryCount, true]) {
        throw new RuntimeException('Self-building factory, recursion or cleanup diverged: '.json_encode($results));
    }
    echo "PASS: self-building factories retain custom hooks, recursive constructor wiring, context, overrides and failure cleanup.\n";
} finally {
    Filesystem::remove($root);
}
