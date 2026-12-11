<?php

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;

class OverrideFailure
{
    public function __construct()
    {
        throw new RuntimeException('failure');
    }
}
class OverrideTrigger
{
    public function __construct()
    {
        for ($i = 0; $i < 2; $i++) {
            try {
                $GLOBALS['active']->make(OverrideFailure::class, ['label' => 'leaked']);
            } catch (RuntimeException) {
            }
        }
    }
}
class OverrideRoot
{
    public function __construct(public OverrideTrigger $trigger, public string $label = 'default') {}
}
#[Attribute(Attribute::TARGET_PARAMETER)] class OverrideAttribute implements ContextualAttribute
{
    public static function resolve(self $a, $c)
    {
        try {
            $c->make(OverrideFailure::class, ['label' => 'leaked']);
        } catch (RuntimeException) {
        }

        return 'trigger';
    }
}
class OverrideAttributedRoot
{
    public function __construct(#[OverrideAttribute] public string $trigger, public string $label = 'default') {}
}
class OverrideTemporary
{
    public function __destruct()
    {
        $GLOBALS['destructorStacks'][] = (new ReflectionProperty(Container::class, 'buildStack'))->getValue($GLOBALS['active']);
    }
}
class OverrideUnwindRoot
{
    public function __construct(OverrideTemporary $temporary, OverrideFailure $failure) {}
}
$r = sys_get_temp_dir().'/anneal-override-probe-'.bin2hex(random_bytes(5));
mkdir($r);
mkdir($r.'/app');
try {
    (new Compiler)->run(new Configuration($r, classes: [OverrideRoot::class, OverrideAttributedRoot::class, OverrideTrigger::class, OverrideFailure::class, OverrideTemporary::class, OverrideUnwindRoot::class], passes: in_array('--graphs', $argv, true) ? ['container', 'graphs'] : ['container'], intrinsics: in_array('--stock-helpers', $argv, true) ? ['framework.stock-helpers'] : []));
    require $r.'/.anneal/autoload.php';
    $results = [];
    foreach ([Container::class, Anneal\Generated\Container::class] as $type) {
        $c = new $type;
        $GLOBALS['active'] = $c;
        foreach ([OverrideRoot::class, OverrideAttributedRoot::class] as $target) {
            for ($i = 0; $i < 3; $i++) {
                $results[$type][] = $c->make($target)->label;
            }
        }
    }
    if ($results[Container::class] !== array_fill(0, 6, 'leaked') || $results[Container::class] !== $results[Anneal\Generated\Container::class]) {
        throw new RuntimeException('Constructor arguments did not preserve live parameter overrides.');
    }
    $stacks = [];
    foreach ([Container::class, Anneal\Generated\Container::class] as $type) {
        $GLOBALS['active'] = new $type;
        $GLOBALS['destructorStacks'] = [];
        for ($i = 0; $i < 3; $i++) {
            try {
                $GLOBALS['active']->make(OverrideUnwindRoot::class);
            } catch (RuntimeException) {
            }
        }
        $stacks[$type] = $GLOBALS['destructorStacks'];
    }
    if ($stacks[Container::class] !== $stacks[Anneal\Generated\Container::class]) {
        throw new RuntimeException('Temporary constructor arguments observe a different build stack during failure.');
    }
    echo "Caught dependency failures preserve live overrides in later constructor parameters.\n";

} finally {
    Filesystem::remove($r);
}
