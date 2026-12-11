<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Generated\BuildsServices;
use Anneal\Generated\CallsServices;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;

interface HookPort {}
final class HookLeaf implements HookPort {}
final class HookOther implements HookPort {}
final class HookService
{
    public function __construct(public string $label = 'default') {}
}
final class HookAction
{
    public function label(string $label = 'default'): string
    {
        return $label;
    }

    public function dependency(HookPort $port): string
    {
        return $port::class;
    }
}
class HookMissing
{
    public function __construct(public string $required) {}
}
class MissingHookContainer extends Container
{
    protected function unresolvablePrimitive(ReflectionParameter $parameter)
    {
        throw new BindingResolutionException('custom-missing');
    }
}
class CallbackHookContainer extends Container
{
    public array $events = [];

    public function fireAfterResolvingAttributeCallbacks(array $attributes, $object)
    {
        $this->events[] = [count($attributes), is_object($object) ? $object::class : $object];

        return parent::fireAfterResolvingAttributeCallbacks($attributes, $object);
    }
}
class PrimitiveHookContainer extends Container
{
    protected function resolvePrimitive(ReflectionParameter $parameter)
    {
        return $parameter->getName() === 'label' ? 'custom' : parent::resolvePrimitive($parameter);
    }
}
class CallableHookContainer extends Container
{
    protected function getClassForCallable($callback)
    {
        return 'hook.context';
    }
}

$root = sys_get_temp_dir().'/anneal-wiring-overrides-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
$root = realpath($root);
try {
    (new Compiler)->run(new Configuration($root, classes: [HookService::class, HookMissing::class, HookAction::class, HookLeaf::class, HookOther::class], passes: ['container', 'methods'], intrinsics: in_array('--stock-helpers', $argv, true) ? ['framework.stock-helpers'] : []));
    require $root.'/.anneal/autoload.php';
    $pairs = [
        [new CallbackHookContainer, new class extends CallbackHookContainer
        {
            use BuildsServices, CallsServices;
        }],
        [new PrimitiveHookContainer, new class extends PrimitiveHookContainer
        {
            use BuildsServices, CallsServices;
        }],
        [new CallableHookContainer, new class extends CallableHookContainer
        {
            use BuildsServices, CallsServices;
        }],
    ];
    foreach ($pairs as [$normal, $compiled]) {
        $results = [];
        foreach ([$normal, $compiled] as $container) {
            $container->bind(HookPort::class, HookLeaf::class);
            $container->when('hook.context')->needs(HookPort::class)->give(HookOther::class);
            $service = $container->make(HookService::class);
            $row = [$service->label, $container->call([new HookAction, 'label']), $container->call([new HookAction, 'dependency'])];
            if ($container instanceof CallbackHookContainer) {
                $row[] = $container->events;
            }
            $results[] = $row;
        }
        if ($results[0] !== $results[1]) {
            throw new RuntimeException('Generated wiring bypassed a container policy override: '.json_encode($results));
        }
        if (($normal instanceof PrimitiveHookContainer && $results[0][0] !== 'custom')
            || ($normal instanceof CallableHookContainer && $results[0][2] !== HookOther::class)
            || ($normal instanceof CallbackHookContainer && count($results[0][3]) < 3)) {
            throw new RuntimeException('Container policy controls were not exercised.');
        }
    }
    foreach ([new MissingHookContainer, new class extends MissingHookContainer
    {
        use BuildsServices;
    }] as $missing) {
        try {
            $missing->make(HookMissing::class);
            throw new RuntimeException('Missing primitive unexpectedly resolved.');
        } catch (BindingResolutionException $error) {
            if ($error->getMessage() !== 'custom-missing') {
                throw new RuntimeException('Custom missing-primitive policy was bypassed.');
            }
        }
    }
    echo "PASS: custom empty-attribute callbacks, constructor primitive resolution and callable consumer-context overrides retain native wiring.\n";
} finally {
    Filesystem::remove($root);
}
