<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Compiler\ReceiverHints;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Runtime\Artifact;
use Anneal\Source\Syntax;
use Anneal\Support\Filesystem;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;

function receiverChild(array $command): array
{
    if (ini_get('opcache.enable_cli')) {
        $command = [$command[0], '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0',
            '-d', 'opcache.jit='.ini_get('opcache.jit'), '-d', 'opcache.jit_buffer_size='.ini_get('opcache.jit_buffer_size'), ...array_slice($command, 1)];
    }
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

function receiverHasPath(array $nodes, string $function, string $helper): bool
{
    $finder = new NodeFinder;
    foreach ($finder->findInstanceOf($nodes, Node\Stmt\Function_::class) as $candidate) {
        if ($candidate->name->toString() !== $function) {
            continue;
        }

        return $finder->findFirst($candidate->stmts, static fn ($node) => ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->class->toString() === $helper)
            || ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Expr\StaticPropertyFetch
                && $node->name->class instanceof Node\Name && $node->name->class->toString() === $helper)) !== null;
    }

    throw new RuntimeException('Receiver fixture function is missing.');
}

// A long alias chain requires convergence, rather than a small fixed number of scans.
$chain = '<?php function chain(int $iterations): void {';
for ($i = 0; $i < 48; $i++) {
    $chain .= '$v'.$i.' = new \\NeverLoadReceiverA;';
}
$chain .= 'while ($iterations-- > 0) { $v0->probe();';
for ($i = 0; $i < 47; $i++) {
    $chain .= '$v'.$i.' = $v'.($i + 1).';';
}
$chain .= '$v47 = new \\NeverLoadReceiverB; }}';
$chainNodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($chain);
$unexpectedAutoloads = [];
$autoloadProbe = static function (string $class) use (&$unexpectedAutoloads): void {
    $unexpectedAutoloads[] = $class;
};
spl_autoload_register($autoloadProbe);
try {
    (new NodeTraverser(new ReceiverHints([$chainNodes])))->traverse($chainNodes);
} finally {
    spl_autoload_unregister($autoloadProbe);
}
$chainCall = (new NodeFinder)->findFirstInstanceOf($chainNodes, Node\Expr\MethodCall::class);
$chainTypes = $chainCall->var->getAttribute('annealReceivers');
if ($chainTypes !== ['NeverLoadReceiverA', 'NeverLoadReceiverB'] || $unexpectedAutoloads !== []) {
    throw new RuntimeException('Long loop alias chain did not converge without autoloading candidate classes.');
}

$root = sys_get_temp_dir().'/anneal-receivers-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
try {
    Filesystem::write($root.'/vendor/receiver-types.php', <<<'PHP'
<?php
namespace ReceiverVendorFixture;
#[\Attribute]
class MetadataProbe { public function __construct() { $GLOBALS['externalAttributeCalls'] = ($GLOBALS['externalAttributeCalls'] ?? 0) + 1; } }
interface HolderContract { public function get(): \ReceiverFixture\Counter|\ReceiverFixture\OtherCounter; }
class Ancestor {}
class BaseHolder extends Ancestor implements HolderContract {
    #[MetadataProbe]
    public \ReceiverFixture\Counter|\ReceiverFixture\OtherCounter $counter;
    public int $reads = 0;
    public function __construct(\ReceiverFixture\Counter|\ReceiverFixture\OtherCounter $counter) { $GLOBALS['externalConstructorCalls'] = ($GLOBALS['externalConstructorCalls'] ?? 0) + 1; $this->counter = $counter; }
    public function get(): \ReceiverFixture\Counter|\ReceiverFixture\OtherCounter { $this->reads++; return $this->counter; }
    public function lexicalSelf(): self { return $this; }
    public function fluent(): static { return $this; }
    public function lexicalParent(): parent { return $this; }
    public function untyped() { return $this->counter; }
}
trait Access {
    public function traitGet(): \ReceiverFixture\Counter|\ReceiverFixture\OtherCounter { $this->reads++; return $this->counter; }
    public function traitSelf(): self { return $this; }
    public function traitParent(): parent { return $this; }
}
PHP);
    Filesystem::write($root.'/app/Types.php', <<<'PHP'
<?php
namespace ReceiverFixture;
use Illuminate\Database\Eloquent\Builder;
class PlainModel extends \Illuminate\Database\Eloquent\Model { protected $table = 'items'; }
class Counter {
    use \Illuminate\Support\Traits\Macroable;
    public function __construct(private int $base = 5) {}
}
class OtherCounter {
    use \Illuminate\Support\Traits\Macroable;
    public function __construct(private int $base = 11) {}
}
interface HolderContract { public function get(): Counter|OtherCounter; }
interface ChildHolderContract extends HolderContract {}
class Holder implements ChildHolderContract {
    public int $reads = 0;
    public Counter $plain;
    public function __construct(public Counter|OtherCounter $counter) { $this->plain = new Counter; }
    public function get(): Counter|OtherCounter { $this->reads++; return $this->counter; }
}
function propertyAlias(Holder $holder): int { $counter = $holder->counter; $number = 3; return $counter->add($number); }
function declaredPropertyAlias(Holder $holder): int { $counter = $holder->plain; return $counter->add(3); }
function methodAlias(Holder $holder): int { $counter = $holder->get(); $number = 3; return $counter->add($number); }
class ChildHolder extends Holder {}
function interfaceMethodAlias(ChildHolderContract $holder): int { $counter = $holder->get(); $number = 3; return $counter->add($number); }
function inheritedPropertyAlias(ChildHolder $holder): int { $counter = $holder->counter; $number = 3; return $counter->add($number); }
function inheritedMethodAlias(ChildHolder $holder): int { $counter = $holder->get(); $number = 3; return $counter->add($number); }
trait HolderMembers {
    public Counter|OtherCounter $traitCounter;
    public function provided(): Counter|OtherCounter { return $this->traitCounter; }
    public function fluent(): self { return $this; }
}
trait NestedHolderMembers { use HolderMembers; }
trait AlternateHolderMembers { public function provided(): OtherCounter { return new OtherCounter; } }
class TraitHolder {
    use NestedHolderMembers, AlternateHolderMembers {
        NestedHolderMembers::provided insteadof AlternateHolderMembers;
        AlternateHolderMembers::provided as alternate;
        NestedHolderMembers::provided as renamed;
    }
    public Counter|OtherCounter $ownCounter;
    public function __construct(Counter|OtherCounter $counter) { $this->traitCounter = $this->ownCounter = $counter; }
}
class ChildTraitHolder extends TraitHolder { public function provided(): Counter { return new Counter(20); } }
class OtherTraitHolder {
    use NestedHolderMembers { provided as renamed; }
    public OtherCounter $ownCounter;
    public function __construct() { $this->traitCounter = $this->ownCounter = new OtherCounter; }
}
function traitPropertyAlias(TraitHolder $holder): int { $counter = $holder->traitCounter; $number = 3; return $counter->add($number); }
function traitMethodAlias(TraitHolder $holder): int { $counter = $holder->provided(); $number = 3; return $counter->add($number); }
function traitRenamedAlias(TraitHolder $holder): int { $counter = $holder->renamed(); $number = 3; return $counter->add($number); }
function traitAlternateAlias(TraitHolder $holder): int { $counter = $holder->alternate(); return $counter->add(3); }
function traitSelfAlias(TraitHolder $holder): int { $alias = $holder->fluent(); $counter = $alias->ownCounter; $number = 3; return $counter->add($number); }
function otherTraitSelfAlias(OtherTraitHolder $holder): int { $alias = $holder->fluent(); $counter = $alias->ownCounter; return $counter->add(3); }
function traitUnqualifiedAlias(OtherTraitHolder $holder): int { $counter = $holder->renamed(); return $counter->add(3); }
function traitOverrideAlias(ChildTraitHolder $holder): int { $counter = $holder->provided(); return $counter->add(3); }
class RelativeBaseHolder {
    public Counter $ownCounter;
    public function __construct() { $this->ownCounter = new Counter(7); }
    public function fluent(): static { return $this; }
    public function rawCounter(): Counter|OtherCounter { return $this->ownCounter; }
}
class ParentDeclaredHolder extends RelativeBaseHolder {
    public function parentOwner(): parent { return new RelativeBaseHolder; }
    public function rawCounter(): OtherCounter { return new OtherCounter; }
}
class DeeperParentHolder extends ParentDeclaredHolder {}
class StaticChildHolder extends RelativeBaseHolder {
    public OtherCounter $childCounter;
    public function __construct() { parent::__construct(); $this->childCounter = new OtherCounter; }
}
trait RelativeHolderMembers {
    public parent $parentHolder;
    public function toParent(): parent { return $this->parentHolder; }
    public function toStatic(): static { return $this; }
}
class RelativeTraitHolder extends RelativeBaseHolder {
    use RelativeHolderMembers;
    public function __construct() { parent::__construct(); $this->parentHolder = new RelativeBaseHolder; }
    public function rawCounter(): OtherCounter { return new OtherCounter; }
}
class RelativeTraitChild extends RelativeTraitHolder {
    public OtherCounter $deepCounter;
    public function __construct() { parent::__construct(); $this->deepCounter = new OtherCounter; }
}
function parentMemberAlias(DeeperParentHolder $holder): int { $parent = $holder->parentOwner(); $counter = $parent->rawCounter(); return $counter->add(3); }
function lateStaticMemberAlias(StaticChildHolder $holder): int { $alias = $holder->fluent(); $counter = $alias->childCounter; return $counter->add(3); }
function traitParentMemberAlias(RelativeTraitChild $holder): int { $parent = $holder->toParent(); $counter = $parent->rawCounter(); return $counter->add(3); }
function traitParentPropertyAlias(RelativeTraitChild $holder): int { $parent = $holder->parentHolder; $counter = $parent->rawCounter(); return $counter->add(3); }
function traitLateStaticAlias(RelativeTraitChild $holder): int { $alias = $holder->toStatic(); $counter = $alias->deepCounter; return $counter->add(3); }
trait RelativeParameterCalls {
    public function selfParameter(self $counter): int { $number = 3; return $counter->add($number); }
    public function parentParameter(parent $counter): int { $number = 3; return $counter->add($number); }
    public function nullableParent(?parent $counter): int { if ($counter === null) { return 0; } $number = 3; return $counter->add($number); }
    public function thisReceiver(): int { $number = 3; return $this->add($number); }
}
trait NestedRelativeParameterCalls { use RelativeParameterCalls; }
class ParentParameterConsumer extends Counter {
    use NestedRelativeParameterCalls;
    protected static $macros = [];
}
class OtherParameterConsumer extends OtherCounter {
    use NestedRelativeParameterCalls;
    protected static $macros = [];
}
class ParameterReferenceConsumer extends ParentParameterConsumer {
    public function add(int &$number): int { $number += 500; return $number; }
}
class ClassParentParameterConsumer extends Counter {
    public function parentParameter(parent $counter): int { $number = 3; return $counter->add($number); }
}
class ThirdCounter {
    use \Illuminate\Support\Traits\Macroable;
    public function __construct(private int $base = 13) {}
}
class FourthCounter {
    use \Illuminate\Support\Traits\Macroable;
    public function __construct(private int $base = 17) {}
}
function wideMacroAlias(Counter|OtherCounter|ThirdCounter|FourthCounter $counter): array { $number = 3; $result = $counter->add($number); return [$result, $number]; }
class ReferenceCounter extends Counter {
    public function add(int &$number): int { $number += 100; return $number; }
}
class ReferenceBuilder extends Builder {
    public function selectRaw(&$expression, array $bindings = []) { $expression = 'reference'; return $this; }
}
class ThrowingQuery extends \Illuminate\Database\Query\Builder {
    public function limit($value) { throw new \BadMethodCallException('Call to undefined method '.static::class.'::limit()'); }
}
class LexicalCalls {
    private function selectRaw(string &$value): string { $value = 'query-mutated'; return 'private-query'; }
    private function add(int &$value): int { $value *= 10; return $value; }
    public function query(Builder $builder): array {
        $swap = function () use (&$builder) { $builder = $this; };
        $swap(); $value = 'before'; $result = $builder->selectRaw($value); return [$result, $value];
    }
    public function macro(Counter $counter): array {
        $swap = function () use (&$counter) { $counter = $this; };
        $swap(); $value = 3; $result = $counter->add($value); return [$result, $value];
    }
}
function register(): void {
    Counter::macro('add', function (int $number): int { return $this->base + $number; });
    OtherCounter::macro('add', function (int $number): int { return $this->base + $number; });
    ThirdCounter::macro('add', function (int $number): int { return $this->base + $number; });
    FourthCounter::macro('add', function (int $number): int { return $this->base + $number; });
    ParentParameterConsumer::macro('add', function (int $number): int { return $number + 100; });
    OtherParameterConsumer::macro('add', function (int $number): int { return $number + 200; });
}
function choose(bool $other): Counter|OtherCounter { return $other ? new OtherCounter : new Counter; }
function factoryAlias(bool $other): int { $counter = choose($other); $alias = $counter; return $alias->add(3); }
function branchAlias(int $branch): int {
    $counter = new Counter;
    if ($branch === 1) { $counter = new OtherCounter; }
    elseif ($branch === 2) { $counter = new Counter(20); }
    else { $counter = new Counter(30); }
    return $counter->add(3);
}
function nestedBranchAlias(bool $outer, bool $inner): int {
    $counter = new Counter;
    if ($outer) { if ($inner) { $counter = new OtherCounter; } }
    return $counter->add(3);
}
function switchAlias(int $branch): array {
    $counter = new Counter;
    switch ($branch) {
        case 1: $counter = new OtherCounter; break;
        case 2: $counter = new OtherCounter;
        case 3: $inside = $counter->add(4); break;
        default: $counter = new Counter(30);
    }
    return [$inside ?? null, $counter->add(3)];
}
function unmatchedSwitchAlias(int $branch): int {
    $counter = new Counter;
    switch ($branch) { case 1: $counter = new OtherCounter; break; }
    return $counter->add(3);
}
function matchAlias(int|string $branch): array {
    $events = [];
    $counter = match ($branch) {
        1 => new OtherCounter($events[] = 11),
        '1' => new Counter($events[] = 20),
        default => new Counter($events[] = 30),
    };
    return [$events, $counter->add(3)];
}
function unmatchedMatchAlias(int $branch): int {
    $counter = match ($branch) { 1 => new Counter, 2 => new OtherCounter };
    return $counter->add(3);
}
function coalesceAlias(Counter|OtherCounter|null $first): int {
    $counter = $first ?? new Counter(30);
    $number = 3;
    return $counter->add($number);
}
function exceptionAlias(int $branch): array {
    $counter = new Counter;
    try {
        $counter = new OtherCounter;
        if ($branch === 1) { throw new \RuntimeException('first'); }
        $counter = new Counter(20);
        if ($branch === 2) { throw new \LogicException('second'); }
    } catch (\LogicException $error) { $counter = new Counter(30); }
    catch (\RuntimeException $error) { $caught = $counter->add(4); }
    finally { $final = $counter->add(5); }
    return [$caught ?? null, $final, $counter->add(3)];
}
function finallyAlias(): void {
    $counter = new Counter;
    try {
        $counter = new OtherCounter;
        throw new \RuntimeException('unhandled');
        $counter = new Counter(30);
    } finally { $GLOBALS['finallyResult'] = $counter->add(3); }
}
function forAlias(int $iterations): int {
    $counter = new Counter;
    for ($i = 0; $i < $iterations; $i++) { $counter = new OtherCounter; }
    return $counter->add(3);
}
function foreachAlias(array $items): int {
    $counter = new Counter;
    foreach ($items as $item) { $counter = new OtherCounter; }
    return $counter->add(3);
}
function whileAlias(int $iterations): int {
    $counter = new Counter;
    while ($iterations-- > 0) {
        $counter = new OtherCounter;
        break;
        $counter = new Counter(30);
    }
    return $counter->add(3);
}
function doAlias(int $iterations): int {
    $counter = new Counter;
    do { $counter = new OtherCounter; $iterations--; } while ($iterations > 0);
    return $counter->add(3);
}
function loopCarried(int $iterations, Counter|OtherCounter $replacement): array {
    $counter = new Counter;
    $second = new Counter;
    $third = new Counter;
    $results = [];
    for ($i = 0, $counter = new Counter; $i < $iterations; $i++) {
        $number = 3;
        $results[] = $counter->add($number);
        $counter = $second;
        $second = $third;
        $third = $replacement;
    }
    return $results;
}
function nestedLoopCarried(int $iterations): array {
    $counter = new Counter;
    $next = new Counter;
    $results = [];
    while ($iterations-- > 0) {
        foreach ([1] as $item) { $results[] = $counter->add(3); $counter = $next; }
        $next = new OtherCounter;
    }
    return $results;
}
function doLoopCarried(int $iterations): array {
    $counter = new Counter;
    $next = new Counter;
    $results = [];
    do {
        $results[] = $counter->add(3);
        $counter = $next;
        $next = new OtherCounter;
    } while ($iterations-- > 0 && $counter->add(3) > 0);
    return $results;
}
function forHeaderCarried(int $iterations): array {
    $results = [];
    for ($i = 0, $counter = new Counter; $i < $iterations && $counter->add(0) > 0; $i++, $counter->add(0)) {
        $results[] = $counter->add(3);
        $counter = new OtherCounter;
    }
    return $results;
}
class VendorHolder extends \ReceiverVendorFixture\BaseHolder { use \ReceiverVendorFixture\Access; }
function vendorProperty(VendorHolder $holder): int { $counter = $holder->counter; $number = 3; return $counter->add($number); }
function vendorMethod(VendorHolder $holder): int { $counter = $holder->get(); $number = 3; return $counter->add($number); }
function vendorTrait(VendorHolder $holder): int { $counter = $holder->traitGet(); $number = 3; return $counter->add($number); }
function vendorFluent(VendorHolder $holder): int { $alias = $holder->fluent(); $counter = $alias->get(); $number = 3; return $counter->add($number); }
function vendorTraitSelf(VendorHolder $holder): int { $alias = $holder->traitSelf(); $counter = $alias->get(); $number = 3; return $counter->add($number); }
function vendorInterface(\ReceiverVendorFixture\HolderContract $holder): int { $counter = $holder->get(); $number = 3; return $counter->add($number); }
function vendorUntyped(VendorHolder $holder): int { $counter = $holder->untyped(); return $counter->add(3); }
function vendorScopeHints(VendorHolder $holder): void {
    $self = $holder->lexicalSelf();
    $parent = $holder->lexicalParent();
    $traitParent = $holder->traitParent();
}
function caseParameterAlias(cOuNtEr $counter): int { return $counter->add(3); }
function localNew(): int { $counter = new Counter(7); $alias = $counter; return $alias->add(3); }
function closureAliases(Counter $counter): array {
    $arrow = fn () => $counter->add(3);
    $closure = function () use ($counter) { $alias = $counter; return $alias->add(4); };
    return [$arrow(), $closure()];
}
function macroReference(Counter $counter): array { $value = 3; $result = $counter->add($value); return [$result, $value]; }
function queryFactory(Builder $query): Builder { return $query; }
function queryAlias(Builder $query): array { $alias = $query; $alias->selectRaw('1 AS n'); return [$alias === $query, $alias->toSql()]; }
function queryFactoryAlias(Builder $query): string { $alias = queryFactory($query); $alias->selectRaw('2 AS n'); return $alias->toSql(); }
function queryNew(Builder $query): string {
    $local = new Builder($query->getQuery()); $local->setModel($query->getModel());
    $local->selectRaw('3 AS n'); return $local->toSql();
}
function queryException(Builder $query): array {
    try { $query->limit(1); return ['unexpected']; }
    catch (\BadMethodCallException $error) { return [$error::class, $error->getMessage()]; }
}
function queryLimit(Builder $query) { return $query->limit(1); }
function queryReference(Builder $query): string { $value = 'before'; $query->selectRaw($value); return $value; }
function sink(&$value): string { $value = 'replaced'; return 'called'; }
function argumentPosition(Builder $query): string { return sink($query->selectRaw('4 AS n')); }
function directReference(Builder $query): bool { $alias =& $query->selectRaw('5 AS n'); return $alias === $query; }
function &referenceReturn(Builder $query) { return $query->selectRaw('6 AS n'); }
PHP);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; require_once __DIR__.\'/receiver-types.php\'; spl_autoload_register(static function ($class) { if (str_starts_with($class, '.var_export('ReceiverFixture\\', true).')) { require_once __DIR__.\'/../app/Types.php\'; } });');
    $config = new Configuration($root, passes: ['macros', 'eloquent'], intrinsics: ['macros.static']);
    Project::load($config, false);
    (new Compiler)->run($config);
    if (isset($GLOBALS['externalAttributeCalls']) || isset($GLOBALS['externalConstructorCalls'])) {
        throw new RuntimeException('External member discovery executed user metadata or constructed a holder.');
    }
    $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse(file_get_contents($root.'/.anneal/source/app/Types.php'));
    foreach (['factoryAlias', 'localNew', 'closureAliases', 'macroReference', 'propertyAlias', 'declaredPropertyAlias', 'methodAlias', 'inheritedPropertyAlias', 'inheritedMethodAlias', 'interfaceMethodAlias', 'branchAlias', 'nestedBranchAlias', 'switchAlias', 'unmatchedSwitchAlias', 'matchAlias', 'unmatchedMatchAlias', 'coalesceAlias', 'exceptionAlias', 'finallyAlias', 'forAlias', 'foreachAlias', 'whileAlias', 'doAlias', 'traitPropertyAlias', 'traitMethodAlias', 'traitRenamedAlias', 'traitAlternateAlias', 'traitSelfAlias', 'otherTraitSelfAlias', 'traitOverrideAlias', 'traitUnqualifiedAlias', 'parentMemberAlias', 'lateStaticMemberAlias', 'traitParentMemberAlias', 'traitParentPropertyAlias', 'traitLateStaticAlias', 'caseParameterAlias', 'wideMacroAlias', 'loopCarried', 'nestedLoopCarried', 'doLoopCarried', 'forHeaderCarried', 'vendorProperty', 'vendorMethod', 'vendorTrait', 'vendorFluent', 'vendorTraitSelf', 'vendorInterface'] as $function) {
        if (! receiverHasPath($nodes, $function, 'Anneal\Generated\MacroDispatch')) {
            throw new RuntimeException('Missing compiled macro receiver path: '.$function);
        }
    }
    if (receiverHasPath($nodes, 'vendorUntyped', 'Anneal\Generated\MacroDispatch')) {
        throw new RuntimeException('Untyped external member acquired an invented receiver type.');
    }
    $hintNodes = Syntax::file($root.'/app/Types.php');
    (new NodeTraverser(new ReceiverHints([$hintNodes])))->traverse($hintNodes);
    $scopeFunction = (new NodeFinder)->findFirst($hintNodes, static fn ($node) => $node instanceof Node\Stmt\Function_ && $node->name->toString() === 'vendorScopeHints');
    $scopes = [];
    foreach ((new NodeFinder)->findInstanceOf($scopeFunction->stmts, Node\Expr\Assign::class) as $assignment) {
        $scopes[$assignment->var->name] = $assignment->expr->getAttribute('annealReceivers');
    }
    if ($scopes !== ['self' => ['ReceiverVendorFixture\\BaseHolder'], 'parent' => ['ReceiverVendorFixture\\Ancestor'], 'traitParent' => ['ReceiverVendorFixture\\BaseHolder']]) {
        throw new RuntimeException('External declaring/trait-consumer scope was lost: '.json_encode($scopes));
    }
    $manifest = json_decode(file_get_contents($root.'/.anneal/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    if (($manifest['provenance']['files']['vendor/receiver-types.php'] ?? null) !== hash_file('sha256', $root.'/vendor/receiver-types.php')) {
        throw new RuntimeException('External member metadata source was omitted from artifact provenance.');
    }
    $vendorOriginal = file_get_contents($root.'/vendor/receiver-types.php');
    try {
        file_put_contents($root.'/vendor/receiver-types.php', $vendorOriginal."\n// Changed metadata input.\n");
        try {
            Artifact::verify($root.'/.anneal');
            throw new LogicException('Changed external member metadata was accepted.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Build is stale: metadata input changed: vendor/receiver-types.php') {
                throw $error;
            }
        }
    } finally {
        file_put_contents($root.'/vendor/receiver-types.php', $vendorOriginal);
    }
    $finder = new NodeFinder;
    foreach (['branchAlias', 'nestedBranchAlias', 'switchAlias', 'unmatchedSwitchAlias', 'matchAlias', 'unmatchedMatchAlias', 'coalesceAlias', 'exceptionAlias', 'finallyAlias', 'forAlias', 'foreachAlias', 'whileAlias', 'doAlias', 'parentMemberAlias', 'traitParentMemberAlias', 'traitParentPropertyAlias'] as $function) {
        $body = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Function_ && $node->name->toString() === $function);
        foreach (['ReceiverFixture\\Counter', 'ReceiverFixture\\OtherCounter'] as $candidate) {
            if ($finder->findFirst($body->stmts, static fn ($node) => $node instanceof Node\Expr\ClassConstFetch
                && $node->class instanceof Node\Name && $node->class->toString() === $candidate) === null) {
                throw new RuntimeException('Branch join lost a generated receiver candidate: '.$function.' '.$candidate);
            }
        }
    }
    foreach (['loopCarried', 'nestedLoopCarried', 'doLoopCarried', 'forHeaderCarried'] as $function) {
        $body = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Function_ && $node->name->toString() === $function);
        $loop = $finder->findFirst($body->stmts, static fn ($node) => $node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_);
        $candidate = 'ReceiverFixture\\OtherCounter';
        if ($finder->findFirst($loop->stmts, static fn ($node) => $node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->class->toString() === $candidate) === null) {
            throw new RuntimeException('Loop fixed point did not reach its early call site: '.$function);
        }
    }
    $headerFunction = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Function_ && $node->name->toString() === 'forHeaderCarried');
    $headerLoop = $finder->findFirst($headerFunction->stmts, static fn ($node) => $node instanceof Node\Stmt\For_);
    foreach ([$headerLoop->cond, $headerLoop->loop] as $expressions) {
        if ($finder->findFirst($expressions, static fn ($node) => $node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->class->toString() === 'ReceiverFixture\\OtherCounter') === null) {
            throw new RuntimeException('Loop condition/update lost its carried receiver candidate.');
        }
    }
    $fallthrough = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Case_ && $node->cond instanceof Node\Scalar\Int_ && $node->cond->value === 3);
    foreach (['ReceiverFixture\\Counter', 'ReceiverFixture\\OtherCounter'] as $candidate) {
        if ($finder->findFirst($fallthrough->stmts, static fn ($node) => $node instanceof Node\Expr\ClassConstFetch
            && $node->class instanceof Node\Name && $node->class->toString() === $candidate) === null) {
            throw new RuntimeException('Switch fallthrough lost a receiver candidate: '.$candidate);
        }
    }
    foreach (['traitOverrideAlias' => 'ReceiverFixture\\OtherCounter', 'otherTraitSelfAlias' => 'ReceiverFixture\\Counter', 'lateStaticMemberAlias' => 'ReceiverFixture\\Counter', 'traitLateStaticAlias' => 'ReceiverFixture\\Counter'] as $function => $unexpected) {
        $body = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Function_ && $node->name->toString() === $function);
        if ($finder->findFirst($body->stmts, static fn ($node) => $node instanceof Node\Expr\ClassConstFetch
            && $node->class instanceof Node\Name && $node->class->toString() === $unexpected) !== null) {
            throw new RuntimeException('Trait precedence or consumer-specific cache leaked candidates: '.$function);
        }
    }
    $trait = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Trait_ && $node->name->toString() === 'RelativeParameterCalls');
    foreach ($trait->getMethods() as $method) {
        if ($finder->findFirst($method->stmts, static fn ($node) => $node instanceof Node\Expr\StaticCall
            && $node->class instanceof Node\Name && $node->class->toString() === 'Anneal\\Generated\\MacroDispatch') === null) {
            throw new RuntimeException('Missing trait relative-parameter/this receiver path: '.$method->name->toString());
        }
    }
    $class = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Class_ && $node->name->toString() === 'ClassParentParameterConsumer');
    if ($finder->findFirst($class->getMethod('parentParameter')->stmts, static fn ($node) => $node instanceof Node\Expr\StaticCall
        && $node->class instanceof Node\Name && $node->class->toString() === 'Anneal\\Generated\\MacroDispatch') === null) {
        throw new RuntimeException('Missing class parent-parameter receiver path.');
    }
    $wide = $finder->findFirst($nodes, static fn ($node) => $node instanceof Node\Stmt\Function_ && $node->name->toString() === 'wideMacroAlias');
    if ($finder->findFirstInstanceOf($wide->stmts, Node\Expr\Match_::class) === null) {
        throw new RuntimeException('Wide receiver dispatch did not use a match lookup.');
    }
    foreach (['queryAlias', 'queryFactoryAlias', 'queryNew', 'queryReference'] as $function) {
        if (! receiverHasPath($nodes, $function, 'Anneal\Generated\EloquentDispatch')) {
            throw new RuntimeException('Missing compiled query receiver path: '.$function);
        }
    }
    foreach (['argumentPosition', 'directReference', 'referenceReturn'] as $function) {
        if (receiverHasPath($nodes, $function, 'Anneal\Generated\EloquentDispatch')) {
            throw new RuntimeException('Reference-sensitive call syntax was replaced: '.$function);
        }
    }
    Filesystem::write($root.'/helpers.php', <<<'PHP'
<?php
namespace Illuminate\Database\Eloquent;
function strtolower(&$value): string {
    $GLOBALS['helperCalls']['lower']++;
    if ($GLOBALS['rewriteMethod'] ?? false) { $value = 'toSql'; }
    return \strtolower($value);
}
function in_array($needle, $haystack, $strict = false): bool {
    $GLOBALS['helperCalls']['membership']++;
    return \in_array($needle, $haystack, $strict);
}
function array_unshift(array &$values, ...$items): int {
    $GLOBALS['helperCalls']['prepend']++;
    return \array_unshift($values, ...$items);
}
PHP);
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
$GLOBALS['helperCalls'] = ['lower' => 0, 'membership' => 0, 'prepend' => 0];
require __DIR__.'/helpers.php';
if (($argv[1] ?? '') === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
function builder(string $type = \Illuminate\Database\Eloquent\Builder::class) {
    return (new $type((new \Illuminate\Database\Connection(null))->query()))->setModel(new ReceiverFixture\PlainModel);
}
$warnings = [];
set_error_handler(static function ($level, $message) use (&$warnings) { $warnings[] = [$level, $message]; return true; });
class_exists(ReceiverFixture\Counter::class);
ReceiverFixture\register();
$results[] = ReceiverFixture\factoryAlias(false);
$results[] = ReceiverFixture\factoryAlias(true);
$results[] = ReceiverFixture\localNew();
$results[] = ReceiverFixture\closureAliases(new ReceiverFixture\Counter);
$results[] = ReceiverFixture\macroReference(new ReceiverFixture\ReferenceCounter);
$results[] = (new ReceiverFixture\LexicalCalls)->macro(new ReceiverFixture\Counter);
$results[] = ReceiverFixture\queryAlias(builder());
$results[] = ReceiverFixture\queryFactoryAlias(builder());
$results[] = ReceiverFixture\queryNew(builder());
$results[] = ReceiverFixture\queryReference(builder(ReceiverFixture\ReferenceBuilder::class));
$results[] = (new ReceiverFixture\LexicalCalls)->query(builder());
$results[] = ReceiverFixture\argumentPosition(builder());
$results[] = ReceiverFixture\directReference(builder());
$ref =& ReceiverFixture\referenceReturn(builder());
$results[] = $ref->toSql();
$GLOBALS['helperCalls'] = ['lower' => 0, 'membership' => 0, 'prepend' => 0];
$GLOBALS['rewriteMethod'] = true;
$results[] = ReceiverFixture\queryLimit(builder());
$GLOBALS['rewriteMethod'] = false;
$local = builder();
$local->macro('limit', function ($builder, $limit) { return 'macro-'.$limit; });
$results[] = ReceiverFixture\queryLimit($local);
$results[] = $GLOBALS['helperCalls'];
$throwing = new ReceiverFixture\ThrowingQuery(new \Illuminate\Database\Connection(null));
$results[] = ReceiverFixture\queryException((new \Illuminate\Database\Eloquent\Builder($throwing))->setModel(new ReceiverFixture\PlainModel));
$hot = builder();
for ($iteration = 0; $iteration < 512; $iteration++) { ReceiverFixture\queryLimit($hot); }
$GLOBALS['rewriteMethod'] = true;
$results[] = ReceiverFixture\queryLimit($hot);
$GLOBALS['rewriteMethod'] = false;
$hot->macro('limit', function ($builder, $limit) { return 'after-hot-'.$limit; });
$results[] = ReceiverFixture\queryLimit($hot);
$holder = new ReceiverFixture\Holder(new ReceiverFixture\OtherCounter);
$memberResults = [ReceiverFixture\propertyAlias($holder), ReceiverFixture\declaredPropertyAlias($holder), ReceiverFixture\methodAlias($holder), $holder->reads];
$holder->counter = new ReceiverFixture\ReferenceCounter;
$memberResults[] = ReceiverFixture\propertyAlias($holder);
$memberResults[] = ReceiverFixture\methodAlias($holder);
$memberResults[] = $holder->reads;
if ($memberResults !== [14, 8, 14, 1, 103, 103, 2]) { throw new RuntimeException('Member hint dispatch changed evaluation or subclass fallback.'); }
$child = new ReceiverFixture\ChildHolder(new ReceiverFixture\OtherCounter);
if ([ReceiverFixture\inheritedPropertyAlias($child), ReceiverFixture\inheritedMethodAlias($child), ReceiverFixture\interfaceMethodAlias($child), $child->reads] !== [14, 14, 14, 2]) { throw new RuntimeException('Inherited member dispatch changed evaluation.'); }
if ([ReceiverFixture\branchAlias(0), ReceiverFixture\branchAlias(1), ReceiverFixture\branchAlias(2), ReceiverFixture\nestedBranchAlias(false, true), ReceiverFixture\nestedBranchAlias(true, false), ReceiverFixture\nestedBranchAlias(true, true)] !== [33, 14, 23, 8, 8, 14]) { throw new RuntimeException('Branch candidate join changed dispatch.'); }
if ([ReceiverFixture\switchAlias(0), ReceiverFixture\switchAlias(1), ReceiverFixture\switchAlias(2), ReceiverFixture\switchAlias(3), ReceiverFixture\unmatchedSwitchAlias(0), ReceiverFixture\unmatchedSwitchAlias(1)] !== [[null, 33], [null, 14], [15, 14], [9, 8], 8, 14]) { throw new RuntimeException('Switch candidate joins changed fallthrough or unmatched-case behavior.'); }
if ([ReceiverFixture\matchAlias(1), ReceiverFixture\matchAlias('1'), ReceiverFixture\matchAlias(0), ReceiverFixture\unmatchedMatchAlias(1), ReceiverFixture\unmatchedMatchAlias(2), ReceiverFixture\coalesceAlias(null), ReceiverFixture\coalesceAlias(new ReceiverFixture\OtherCounter), ReceiverFixture\coalesceAlias(new ReceiverFixture\ReferenceCounter)] !== [[[11], 14], [[20], 23], [[30], 33], 8, 14, 33, 14, 103]) { throw new RuntimeException('Expression joins changed strict matching, lazy arms, null selection or references.'); }
try { ReceiverFixture\unmatchedMatchAlias(0); throw new RuntimeException('Missing unmatched error.'); } catch (\UnhandledMatchError $error) {}
if ([ReceiverFixture\exceptionAlias(0), ReceiverFixture\exceptionAlias(1), ReceiverFixture\exceptionAlias(2)] !== [[null, 25, 23], [15, 16, 14], [null, 35, 33]]) { throw new RuntimeException('Exception joins changed catch/finally dispatch.'); }
try { ReceiverFixture\finallyAlias(); throw new RuntimeException('Expected propagated exception.'); }
catch (\RuntimeException $error) { if ($error->getMessage() !== 'unhandled' || $GLOBALS['finallyResult'] !== 14) { throw new RuntimeException('Finally lost an intermediate receiver or exception.'); } }
if ([ReceiverFixture\forAlias(0), ReceiverFixture\forAlias(2), ReceiverFixture\foreachAlias([]), ReceiverFixture\foreachAlias([1, 2]), ReceiverFixture\whileAlias(0), ReceiverFixture\whileAlias(2), ReceiverFixture\doAlias(0), ReceiverFixture\doAlias(2)] !== [8, 14, 8, 14, 8, 14, 14, 14]) { throw new RuntimeException('Loop-exit joins changed zero/repeated iterations or early breaks.'); }
if ([ReceiverFixture\loopCarried(0, new ReceiverFixture\Counter(20)), ReceiverFixture\loopCarried(5, new ReceiverFixture\OtherCounter(20)), ReceiverFixture\loopCarried(5, new ReceiverFixture\ReferenceCounter), ReceiverFixture\nestedLoopCarried(4), ReceiverFixture\doLoopCarried(3), ReceiverFixture\forHeaderCarried(3)] !== [[], [8, 8, 8, 23, 23], [8, 8, 8, 103, 103], [8, 8, 14, 14], [8, 8, 14, 14], [8, 14, 14]]) { throw new RuntimeException('Loop-carried aliases changed iteration or reference fallback behavior.'); }
$vendor = new ReceiverFixture\VendorHolder(new ReceiverFixture\OtherCounter);
if ([ReceiverFixture\vendorProperty($vendor), ReceiverFixture\vendorMethod($vendor), ReceiverFixture\vendorTrait($vendor), ReceiverFixture\vendorFluent($vendor), ReceiverFixture\vendorTraitSelf($vendor), ReceiverFixture\vendorInterface($vendor), ReceiverFixture\vendorUntyped($vendor), $vendor->reads] !== [14, 14, 14, 14, 14, 14, 14, 5]) { throw new RuntimeException('External metadata specialization changed member evaluation.'); }
$vendor->counter = new ReceiverFixture\ReferenceCounter;
if ([ReceiverFixture\vendorProperty($vendor), ReceiverFixture\vendorMethod($vendor), ReceiverFixture\vendorTrait($vendor), ReceiverFixture\vendorFluent($vendor), ReceiverFixture\vendorTraitSelf($vendor), ReceiverFixture\vendorInterface($vendor), $vendor->reads] !== [103, 103, 103, 103, 103, 103, 10]) { throw new RuntimeException('External member hints bypassed subclass reference fallback.'); }
$trait = new ReceiverFixture\TraitHolder(new ReceiverFixture\Counter(7));
if ([ReceiverFixture\traitPropertyAlias($trait), ReceiverFixture\traitMethodAlias($trait), ReceiverFixture\traitRenamedAlias($trait), ReceiverFixture\traitAlternateAlias($trait), ReceiverFixture\traitSelfAlias($trait), ReceiverFixture\otherTraitSelfAlias(new ReceiverFixture\OtherTraitHolder), ReceiverFixture\traitOverrideAlias(new ReceiverFixture\ChildTraitHolder(new ReceiverFixture\OtherCounter)), ReceiverFixture\traitUnqualifiedAlias(new ReceiverFixture\OtherTraitHolder)] !== [10, 10, 10, 14, 10, 14, 23, 14]) { throw new RuntimeException('Trait members, aliases, precedence or self context changed dispatch.'); }
$trait->traitCounter = $trait->ownCounter = new ReceiverFixture\ReferenceCounter;
if ([ReceiverFixture\traitPropertyAlias($trait), ReceiverFixture\traitMethodAlias($trait), ReceiverFixture\traitRenamedAlias($trait), ReceiverFixture\traitSelfAlias($trait)] !== [103, 103, 103, 103]) { throw new RuntimeException('Trait receiver candidates bypassed reference-taking subclass fallback.'); }
if ([ReceiverFixture\parentMemberAlias(new ReceiverFixture\DeeperParentHolder), ReceiverFixture\lateStaticMemberAlias(new ReceiverFixture\StaticChildHolder), ReceiverFixture\traitParentMemberAlias(new ReceiverFixture\RelativeTraitChild), ReceiverFixture\traitParentPropertyAlias(new ReceiverFixture\RelativeTraitChild), ReceiverFixture\traitLateStaticAlias(new ReceiverFixture\RelativeTraitChild)] !== [10, 14, 10, 10, 14]) { throw new RuntimeException('Parent or late-static member scope changed dispatch.'); }
$parentConsumer = new ReceiverFixture\ParentParameterConsumer;
$otherConsumer = new ReceiverFixture\OtherParameterConsumer;
if ([$parentConsumer->selfParameter($parentConsumer), $otherConsumer->selfParameter($otherConsumer), $parentConsumer->parentParameter(new ReceiverFixture\Counter), $otherConsumer->parentParameter(new ReceiverFixture\OtherCounter), $parentConsumer->nullableParent(null), $otherConsumer->nullableParent(new ReceiverFixture\OtherCounter), $parentConsumer->thisReceiver(), $otherConsumer->thisReceiver(), (new ReceiverFixture\ClassParentParameterConsumer)->parentParameter(new ReceiverFixture\Counter)] !== [103, 203, 8, 14, 0, 14, 103, 203, 8]) { throw new RuntimeException('Relative parameter or trait this scope changed dispatch.'); }
$referenceConsumer = new ReceiverFixture\ParameterReferenceConsumer;
if ([$referenceConsumer->selfParameter($referenceConsumer), $referenceConsumer->thisReceiver(), $parentConsumer->parentParameter(new ReceiverFixture\ReferenceCounter)] !== [503, 503, 103]) { throw new RuntimeException('Relative parameter candidates bypassed subclass reference fallback.'); }
if (ReceiverFixture\caseParameterAlias(new ReceiverFixture\Counter) !== 8) { throw new RuntimeException('Parameter name canonicalization changed dispatch.'); }
if ([ReceiverFixture\wideMacroAlias(new ReceiverFixture\Counter), ReceiverFixture\wideMacroAlias(new ReceiverFixture\OtherCounter), ReceiverFixture\wideMacroAlias(new ReceiverFixture\ThirdCounter), ReceiverFixture\wideMacroAlias(new ReceiverFixture\FourthCounter), ReceiverFixture\wideMacroAlias(new ReceiverFixture\ReferenceCounter)] !== [[8, 3], [14, 3], [16, 3], [20, 3], [103, 103]]) { throw new RuntimeException('Wide match dispatch changed selected paths or reference fallback.'); }
$wideTargets = [new ReceiverFixture\Counter, new ReceiverFixture\OtherCounter, new ReceiverFixture\ThirdCounter, new ReceiverFixture\FourthCounter];
for ($i = 0; $i < 512; $i++) { ReceiverFixture\wideMacroAlias($wideTargets[$i % 4]); }
ReceiverFixture\FourthCounter::macro('add', function (int $number): int { return $this->base + $number + 100; });
if (ReceiverFixture\wideMacroAlias($wideTargets[3]) !== [120, 3]) { throw new RuntimeException('Wide match froze a registration after JIT warmup.'); }
restore_error_handler();
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
echo json_encode([$results, $warnings, ['cache' => $status['opcache_enabled'] ?? false, 'jit' => $status['jit']['on'] ?? false]], JSON_THROW_ON_ERROR);
PHP);
    [$code, $original, $error] = receiverChild([PHP_BINARY, $root.'/run.php']);
    if ($code !== 0) {
        throw new RuntimeException('Original receiver fixture failed: '.$error);
    }
    [$code, $compiled, $error] = receiverChild([PHP_BINARY, $root.'/run.php', 'compiled']);
    if ($code !== 0 || $original !== $compiled) {
        throw new RuntimeException('Receiver scope/reference parity differs: '.$error.' original='.$original.' compiled='.$compiled);
    }
    [$values, $warnings, $runtime] = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    if (array_slice($values, 0, 6) !== [8, 14, 10, [8, 9], [103, 103], [30, 30]]
        || array_slice($values, 18) !== ['select * from "items" limit 1', 'after-hot-1']
        || $values[17] !== [BadMethodCallException::class, 'Call to undefined method Illuminate\\Database\\Eloquent\\Builder::limit()']
        || $values[14] !== 'select * from "items"' || $values[15] !== 'macro-1' || $values[16] !== ['lower' => 1, 'membership' => 1, 'prepend' => 1]
        || $values[9] !== 'reference' || $values[10] !== ['private-query', 'query-mutated'] || count($warnings) !== 3) {
        throw new RuntimeException('Receiver control did not exercise reference/scope behavior.');
    }
    $parent = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    if ((($parent['opcache_enabled'] ?? false) && ! $runtime['cache']) || (($parent['jit']['on'] ?? false) && ! $runtime['jit'])) {
        throw new RuntimeException('Child receiver checks did not retain the requested OPcache/JIT runtime.');
    }
    echo "PASS: local/new/factory/closure/property/method-result receiver hints, union candidates, lexical fallbacks, subclass references and reference-sensitive syntax.\n";
} finally {
    Filesystem::remove($root);
}
