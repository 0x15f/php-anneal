<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\GuardedCall;
use Anneal\Support\Filesystem;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

class GuardedReferenceTarget
{
    public function add(int &$value): int
    {
        return $value += 100;
    }
}
class GuardedReferenceChild extends GuardedReferenceTarget {}
class GuardedTargetB {}
class GuardedTargetC {}
class GuardedTargetD {}

function guardedPolicy(string $label): bool
{
    $GLOBALS['guardEvents'][] = $label;
    if ($label === 'unexpected') {
        throw new RuntimeException('An unrelated definition guard ran.');
    }

    return $label === 'second';
}
function &guardedArgument(): int
{
    $GLOBALS['guardEvents'][] = 'argument';

    return $GLOBALS['guardArgument'];
}
function guardedMutablePolicy(&$receiver): bool
{
    $GLOBALS['guardEvents'][] = 'mutate';
    $receiver = new GuardedTargetB;

    return false;
}
function guardedSyntheticHelper(int $value): int
{
    return 900 + $value;
}

$original = new Node\Expr\MethodCall(new Node\Expr\Variable('counter'), 'add', [
    new Node\Arg(new Node\Expr\FuncCall(new Node\Name\FullyQualified('guardedArgument'))),
]);
function guardedPath(string $class, string $label): array
{
    $guard = new Node\Expr\FuncCall(new Node\Name\FullyQualified('guardedPolicy'), [new Node\Arg(new Node\Scalar\String_($label))]);
    $guard->setAttribute('annealStableReceiverGuard', true);

    return ['class' => $class,
        'guard' => $guard,
        'call' => new Node\Expr\FuncCall(new Node\Name\FullyQualified('guardedSyntheticHelper'), [
            new Node\Arg(new Node\Expr\FuncCall(new Node\Name\FullyQualified('guardedArgument'))),
        ])];
}
$paths = [guardedPath(GuardedTargetB::class, 'unexpected'), guardedPath(GuardedTargetC::class, 'unexpected'),
    guardedPath(GuardedTargetD::class, 'unexpected'), guardedPath(GuardedReferenceTarget::class, 'reference')];
$match = GuardedCall::wrap($original, $paths);
$duplicate = GuardedCall::wrap($original, [guardedPath(GuardedReferenceTarget::class, 'first'), guardedPath(GuardedReferenceTarget::class, 'second'),
    guardedPath(GuardedTargetB::class, 'unexpected'), guardedPath(GuardedTargetC::class, 'unexpected')]);
if ((new NodeFinder)->findFirstInstanceOf([$match], Node\Expr\Match_::class) === null) {
    throw new RuntimeException('Stable wide guards did not select match dispatch.');
}
$mutablePaths = [guardedPath(GuardedReferenceTarget::class, 'reference'), guardedPath(GuardedTargetB::class, 'unexpected'),
    guardedPath(GuardedTargetC::class, 'unexpected'), guardedPath(GuardedTargetD::class, 'unexpected')];
$mutablePaths[0]['guard'] = new Node\Expr\FuncCall(new Node\Name\FullyQualified('guardedMutablePolicy'), [new Node\Arg(new Node\Expr\Variable('counter'))]);
$mutablePaths[1]['guard'] = new Node\Expr\ConstFetch(new Node\Name('true'));
$mutable = GuardedCall::wrap($original, $mutablePaths);
$printer = new Standard;
$root = sys_get_temp_dir().'/anneal-guarded-dispatch-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $body = '$result = '.$printer->prettyPrintExpr($match).'; return [$result, $GLOBALS[\'guardArgument\']];';
    $source = '<?php function guardedMatch($counter): array { '.$body.' }'."\n".
        'function guardedDuplicate($counter): array { $result = '.$printer->prettyPrintExpr($duplicate).'; return [$result, $GLOBALS[\'guardArgument\']]; }'."\n".
        'function guardedMutable($counter): array { $result = '.$printer->prettyPrintExpr($mutable).'; return [$result, $GLOBALS[\'guardArgument\']]; }'."\n".
        'class GuardedLexical { private function add(int &$value): int { return $value *= 10; } public function invoke($counter): array { '.$body.' } }';
    Filesystem::write($root.'/calls.php', $source);
    require $root.'/calls.php';
    for ($i = 0; $i < 512; $i++) {
        $GLOBALS['guardEvents'] = [];
        $GLOBALS['guardArgument'] = 3;
        guardedMatch(new GuardedReferenceTarget);
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    if (ini_get('opcache.enable_cli') && ! ($status['opcache_enabled'] ?? false)) {
        throw new RuntimeException('Requested OPcache is inactive.');
    }
    if (ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0' && ! in_array(ini_get('opcache.jit'), ['', '0', 'off', 'disable'], true) && ! ($status['jit']['on'] ?? false)) {
        throw new RuntimeException('Requested JIT is inactive.');
    }
    foreach ([new GuardedReferenceTarget, new GuardedReferenceChild] as $target) {
        $GLOBALS['guardEvents'] = [];
        $GLOBALS['guardArgument'] = 3;
        $result = guardedMatch($target);
        $expected = $target::class === GuardedReferenceTarget::class ? ['reference', 'argument'] : ['argument'];
        if ($result !== [103, 103] || $GLOBALS['guardEvents'] !== $expected) {
            throw new RuntimeException('Match changed selected-guard timing, reference fallback or argument count.');
        }
    }
    $GLOBALS['guardEvents'] = [];
    $GLOBALS['guardArgument'] = 3;
    if (guardedDuplicate(new GuardedReferenceTarget) !== [903, 3] || $GLOBALS['guardEvents'] !== ['first', 'second', 'argument']) {
        throw new RuntimeException('Duplicate receiver paths lost ordered guard fallthrough.');
    }
    $GLOBALS['guardEvents'] = [];
    $GLOBALS['guardArgument'] = 3;
    if (guardedMutable(new GuardedReferenceTarget) !== [903, 3] || $GLOBALS['guardEvents'] !== ['mutate', 'argument']) {
        throw new RuntimeException('Unproven guard lost receiver mutation and ordered fallthrough.');
    }
    $GLOBALS['guardEvents'] = [];
    $GLOBALS['guardArgument'] = 3;
    $lexical = new GuardedLexical;
    if ($lexical->invoke($lexical) !== [30, 30] || $GLOBALS['guardEvents'] !== ['argument']) {
        throw new RuntimeException('Match default lost private lexical access or reference binding.');
    }
    $GLOBALS['guardEvents'] = [];
    try {
        guardedMatch(null);
        throw new RuntimeException('Expected native null receiver error.');
    } catch (Error $error) {
        if ($GLOBALS['guardEvents'] !== [] || ! str_contains($error->getMessage(), 'on null')) {
            throw new RuntimeException('Match evaluated arguments before the native receiver error.');
        }
    }
    echo "PASS: wide match selection, rejected-definition reference fallback, argument order, lexical private access and duplicate-path priority.\n";
} finally {
    Filesystem::remove($root);
}
