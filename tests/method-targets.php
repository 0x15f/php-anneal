<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\MethodCompiler;
use Elide\Generated\CallsServices;
use Elide\Runtime\DefinitionPlan;
use Elide\Support\Filesystem;
use Illuminate\Container\Container;

$root = sys_get_temp_dir().'/elide-method-targets-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
mkdir($root.'/vendor');
$checks = 0;
function expectTarget(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
class MethodTargetNative extends Container
{
    public int $nativeCalls = 0;

    public function call($callback, array $parameters = [], $defaultMethod = null)
    {
        $this->nativeCalls++;

        return parent::call($callback, $parameters, $defaultMethod);
    }
}
try {
    Filesystem::write($root.'/vendor/Parent.php', <<<'SOURCE'
<?php
class TargetExternalParent {
    public function external(string $label = 'default'): array { return [$label, static::class]; }
    public static function factory(string $label = 'static'): array { return [$label, static::class]; }
    public function required(string $value): string { return $value; }
}
SOURCE);
    Filesystem::write($root.'/app/Targets.php', <<<'SOURCE'
<?php
class TargetProjectParent extends TargetExternalParent {
    public function inherited(string $label = 'project'): array { return [$label, static::class]; }
}
class TargetProjectChild extends TargetProjectParent {
    public function own(): string { return 'own'; }
}
SOURCE);
    require $root.'/vendor/Parent.php';
    require $root.'/app/Targets.php';
    $compiler = new MethodCompiler;
    $source = $compiler->compile([TargetProjectChild::class], $root, true);
    expectTarget(str_contains($source, "case 'TargetProjectChild::own':"), 'Receiver methods compile');
    expectTarget(str_contains($source, "case 'TargetProjectChild::inherited':"), 'Unlisted project parent methods compile');
    expectTarget(! str_contains($source, "case 'TargetProjectChild::external':"), 'Unselected vendor parent stays native');
    expectTarget(count(array_filter($compiler->diagnostics, static fn ($diagnostic) => $diagnostic->status === 'fallback' && $diagnostic->symbol === 'TargetProjectChild::external' && str_contains($diagnostic->reason, 'dispatcher'))) === 1, 'Profitability fallback is reported');
    $explicit = (new MethodCompiler)->compile([TargetProjectChild::class, TargetExternalParent::class], $root, true);
    expectTarget(str_contains($explicit, "case 'TargetProjectChild::external':"), 'Explicit external owner specializes inherited methods');
    $legacy = (new MethodCompiler)->compile([TargetProjectChild::class], null, true);
    expectTarget(str_contains($legacy, "case 'TargetProjectChild::external':"), 'Rootless direct API retains inherited compilation');
    Filesystem::write($root.'/CallsServices.php', $source);
    require $root.'/CallsServices.php';
    DefinitionPlan::sources([], $root, $root);
    $native = new MethodTargetNative;
    $compiled = new class extends MethodTargetNative
    {
        use CallsServices;
    };
    $receiver = new TargetProjectChild;
    foreach ([['own', []], ['inherited', []], ['external', []], ['external', ['label' => 'named']], ['factory', []]] as [$method, $parameters]) {
        expectTarget($compiled->call([$receiver, $method], $parameters) === $native->call([$receiver, $method], $parameters), 'Native parity: '.$method);
    }
    expectTarget($compiled->nativeCalls === 3, 'Only omitted inherited methods use native call');
    expectTarget($compiled->call(TargetProjectChild::class.'::factory') === $native->call(TargetProjectChild::class.'::factory'), 'Static callback fallback preserves late binding');
    foreach ([$native, $compiled] as $container) {
        $container->bindMethod(TargetProjectChild::class.'@external', static fn () => ['live']);
        expectTarget($container->call([$receiver, 'external']) === ['live'], 'Native method binding remains live');
    }
    $errors = [];
    foreach ([$native, $compiled] as $container) {
        try {
            $container->call([$receiver, 'required']);
        } catch (Throwable $error) {
            $errors[] = [$error::class, $error->getMessage()];
        }
    }
    expectTarget(count($errors) === 2 && $errors[0] === $errors[1], 'Native omitted-method error parity');
    echo 'PASS: '.$checks." method target ownership, explicit opt-in, native fallback and compatibility checks.\n";
} finally {
    Filesystem::remove($root);
}
