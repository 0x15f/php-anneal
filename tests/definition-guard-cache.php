<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\ContainerCompiler;
use Elide\Compiler\MethodCompiler;
use Elide\Generated\BuildsServices;
use Elide\Generated\CallsServices;
use Elide\Runtime\DefinitionPlan;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;

final class GuardAccepted
{
    public function handle(int $value = 4): int
    {
        return $value;
    }
}

final class GuardRejected
{
    public function handle(int $value = 5): int
    {
        return $value;
    }
}

final class GuardRetry
{
    public function handle(int $value = 6): int
    {
        return $value;
    }
}

/** Instrument emitted proof calls, retaining real definition checks for accepted classes. */
function countedDefinitionGuard(string $class, array $expected): bool
{
    $GLOBALS['definitionGuardCalls'][$class] = ($GLOBALS['definitionGuardCalls'][$class] ?? 0) + 1;
    if (($GLOBALS['definitionGuardThrow'] ?? null) === $class) {
        $GLOBALS['definitionGuardThrow'] = null;
        throw new BindingResolutionException('Synthetic unresolved declaration.');
    }

    return $class !== GuardRejected::class && DefinitionPlan::accepts($class, $expected);
}

$classes = [GuardAccepted::class, GuardRejected::class, GuardRetry::class];
$build = (new ContainerCompiler)->compile($classes, stockHelpers: true);
$methods = (new MethodCompiler)->compile($classes, null, true);
foreach ([$build, $methods] as $source) {
    if (substr_count($source, '??= \\Elide\\Runtime\\DefinitionPlan::accepts(') !== count($classes)) {
        throw new RuntimeException('Expected a cached identity proof for each compiled class.');
    }
    eval(substr(str_replace('\\Elide\\Runtime\\DefinitionPlan::accepts', '\\countedDefinitionGuard', $source), 5));
}

final class GuardContainer extends Container
{
    use BuildsServices;
    use CallsServices;
}

$compiled = new GuardContainer;
$native = new Container;
foreach (['build', 'call'] as $operation) {
    $GLOBALS['definitionGuardCalls'] = [];
    foreach ([GuardAccepted::class, GuardRejected::class] as $class) {
        for ($iteration = 0; $iteration < 3; $iteration++) {
            if ($operation === 'build') {
                if ($compiled->build($class)::class !== $native->build($class)::class) {
                    throw new RuntimeException('Construction parity failed.');
                }
            } elseif ($compiled->call([new $class, 'handle']) !== $native->call([new $class, 'handle'])) {
                throw new RuntimeException('Method parity failed.');
            }
        }
        if (($GLOBALS['definitionGuardCalls'][$class] ?? 0) !== 1) {
            throw new RuntimeException('A warm accepted/rejected declaration repeated its identity proof.');
        }
    }
    $GLOBALS['definitionGuardThrow'] = GuardRetry::class;
    try {
        $operation === 'build' ? $compiled->build(GuardRetry::class) : $compiled->call([new GuardRetry, 'handle']);
        throw new RuntimeException('Missing synthetic resolution exception.');
    } catch (BindingResolutionException) {
        // An unresolved declaration must not become a cached rejection.
    }
    for ($iteration = 0; $iteration < 2; $iteration++) {
        $operation === 'build' ? $compiled->build(GuardRetry::class) : $compiled->call([new GuardRetry, 'handle']);
    }
    if (($GLOBALS['definitionGuardCalls'][GuardRetry::class] ?? 0) !== 2) {
        throw new RuntimeException('A failed proof was cached or a successful retry was not cached.');
    }
}
echo "PASS: immutable definition proofs run once, native fallback parity and retry after unresolved declarations.\n";
