<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-construction-identity-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
mkdir($root.'/alternative');
try {
    $sources = [
        'Marker' => 'interface Marker {}',
        'UsesMarker' => "final class UsesMarker implements Marker { public function __construct(public string \$value = 'ordinary') {} public static function newInstance(): self { return new self('factory'); } public function handle(int \$value = 4): array { return ['marker', \$value]; } }",
        'Simple' => "final class Simple { public function __construct(public string \$value = 'original') {} public function handle(int \$value = 1): array { return ['old', \$value]; } }",
        'Base' => "class Base { public function __construct(public string \$value = 'parent-original') {} public function handle(int \$value = 2): array { return ['old-parent', \$value]; } }",
        'Child' => 'final class Child extends Base {}',
        'Fields' => "trait Fields { public function __construct(public string \$value = 'trait-original') {} public function handle(int \$value = 3): array { return ['old-trait', \$value]; } }",
        'UsesTrait' => 'final class UsesTrait { use Fields; }',
    ];
    foreach ($sources as $name => $body) {
        $body = str_replace('public function handle(', 'public static function action(int $value = 7): int { return $value; } public function handle(', $body);
        Filesystem::write($root.'/app/'.$name.'.php', '<?php namespace IdentityFixture; '.$body);
    }
    Filesystem::write($root.'/alternative/Marker.php', '<?php namespace IdentityFixture; interface Marker extends \\Illuminate\\Contracts\\Container\\SelfBuilding {}');
    Filesystem::write($root.'/alternative/Simple.php', "<?php namespace IdentityFixture; final class Simple { public function __construct(public string \$value = 'alternative') {} public static function action(string \$value = 'alternative-static'): string { return \$value; } public function handle(string \$value = 'method-alternative'): array { return ['new', \$value]; } }");
    Filesystem::write($root.'/alternative/Base.php', "<?php namespace IdentityFixture; class Base { public function __construct(public string \$value = 'parent-alternative') {} public static function action(string \$value = 'alternative-static'): string { return \$value; } public function handle(string \$value = 'parent-method-alternative'): array { return ['new-parent', \$value]; } }");
    Filesystem::write($root.'/alternative/Fields.php', "<?php namespace IdentityFixture; trait Fields { public function __construct(public string \$value = 'trait-alternative') {} public static function action(string \$value = 'alternative-static'): string { return \$value; } public function handle(string \$value = 'trait-method-alternative'): array { return ['new-trait', \$value]; } }");
    Filesystem::write($root.'/alternative/Alias.php', "<?php namespace IdentityFixture; final class Actual { public function __construct(public string \$value = 'alias') {} public static function action(string \$value = 'alternative-static'): string { return \$value; } public function handle(string \$value = 'alias-method'): array { return ['alias', \$value]; } } class_alias(Actual::class, 'IdentityFixture\\\\Simple');");
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { $prefix = '.var_export('IdentityFixture\\', true).'; if (str_starts_with($class, $prefix)) { require_once __DIR__.\'/../app/\'.substr($class, strlen($prefix)).\'.php\'; } });');
    $config = new Configuration($root, passes: ['container', 'methods', 'controllers']);
    Project::load($config, false);
    (new Compiler)->run($config);
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
if (($argv[1] ?? '') === 'misowned') {
    require __DIR__.'/alternative/Simple.php';
    try { (new \Anneal\Compiler\Compiler)->run(new \Anneal\Configuration(__DIR__, output: '.misowned', passes: ['container', 'methods', 'controllers'])); }
    catch (RuntimeException $error) {
        if (str_contains($error->getMessage(), 'source ownership') && !is_dir(__DIR__.'/.misowned')) { echo '"rejected"'; exit; }
        throw $error;
    }
    throw new RuntimeException('Conflicting source ownership was accepted.');
}
if (($argv[1] ?? '') === 'compiled') { require __DIR__.'/.anneal/autoload.php'; $container = new \Anneal\Generated\Container; }
else { $container = new \Illuminate\Container\Container; }
$mode = $argv[2];
if ($mode !== 'original') {
    spl_autoload_register(static function ($class) use ($mode) {
        $target = match ($mode) { 'parent' => 'Base', 'trait' => 'Fields', 'interface' => 'Marker', default => 'Simple' };
        if ($class === 'IdentityFixture\\'.$target) { require __DIR__.'/alternative/'.($mode === 'alias' ? 'Alias' : $target).'.php'; }
    }, true, true);
}
$target = match ($mode) { 'parent' => 'Child', 'trait' => 'UsesTrait', 'interface' => 'UsesMarker', default => 'Simple' };
$one = $container->make('IdentityFixture\\'.$target);
$two = $container->make('IdentityFixture\\'.$target);
$route = new \Illuminate\Routing\Route(['GET'], '/', []);
$route->bind(\Illuminate\Http\Request::create('/'));
$dispatcher = ($argv[1] ?? '') === 'compiled'
    ? new \Anneal\Generated\ControllerDispatcher($container) : new \Illuminate\Routing\ControllerDispatcher($container);
echo json_encode([$one::class, $one->value, $two->value, $container->call([$one, 'handle']), $dispatcher->dispatch($route, $one, 'handle'), $container->call($one::class.'::action')], JSON_THROW_ON_ERROR);
PHP);
    $results = [];
    foreach (['original', 'alternative', 'parent', 'trait', 'interface', 'alias', 'misowned'] as $mode) {
        $outputs = [];
        foreach (['original', 'compiled'] as $type) {
            $pipes = [];
            $arguments = $mode === 'misowned' ? ['misowned'] : [$type, $mode];
            $process = proc_open([PHP_BINARY, $root.'/run.php', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Construction identity fixture failed: '.$error);
            }
            $outputs[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }
        if ($outputs[0] !== $outputs[1]) {
            throw new RuntimeException('Definition substitution changed construction: '.$mode);
        }
        $results[$mode] = $outputs[0];
    }
    if ($results['original'][1] !== 'original' || $results['alternative'][1] !== 'alternative'
        || $results['parent'][1] !== 'parent-alternative' || $results['trait'][1] !== 'trait-alternative'
        || $results['alternative'][5] !== 'alternative-static'
        || $results['alternative'][3] !== ['new', 'method-alternative'] || $results['parent'][4] !== ['new-parent', 'parent-method-alternative']
        || $results['trait'][3] !== ['new-trait', 'trait-method-alternative']
        || $results['interface'][1] !== 'factory'
        || $results['alias'][0] !== 'IdentityFixture\\Actual' || $results['misowned'] !== 'rejected') {
        throw new RuntimeException('Construction identity controls failed.');
    }
    echo "PASS: definition/parent/trait/interface/alias substitution fallback, cached decisions and conflicting ownership rejection.\n";
} finally {
    Filesystem::remove($root);
}
