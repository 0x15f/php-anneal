<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\RouteSignatureRecipe;
use Elide\Support\Filesystem;
use Illuminate\Routing\RouteSignatureParameters;
use PhpParser\PrettyPrinter\Standard;

if (! RouteSignatureRecipe::supported()) {
    echo "PASS: unsupported route signature SDK declined.\n";
    exit;
}
$root = sys_get_temp_dir().'/elide-route-signature-metadata-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/Actions.php', <<<'PHP'
<?php
namespace RouteMetadataFixture;
class Service {}
enum Kind: string { case First = 'first'; }
class ParentActions { public function inherited(Service $service) {} }
class Actions extends ParentActions {
    public function empty() {}
    public function scalar(string $value, ?int $number = null) {}
    public function typed(Service $service) {}
    public function union(Service|string $service) {}
    public function relative(self $action) {}
    public function missing(Missing $value) {}
    public function enumeration(Kind $kind) {}
    public function model(\Illuminate\Contracts\Routing\UrlRoutable $model) {}
    public function __call($method, $parameters) {}
}
PHP);
    require $root.'/Actions.php';
    $methods = RouteSignatureRecipe::methods(['RouteMetadataFixture\\Actions'], $root);
    $reflection = new ReflectionMethod(RouteSignatureParameters::class, 'fromAction');
    $lines = file($reflection->getFileName());
    array_splice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1, [(new Standard)->prettyPrint([$methods[0]])."\n"]);
    $source = implode('', $lines);
    $end = strrpos($source, '}');
    $source = substr_replace($source, (new Standard)->prettyPrint([$methods[1]])."\n", $end, 0);
    Filesystem::write($root.'/RouteSignatureParameters.php', $source);
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'PHP'
if ($argv[1] === 'compiled') { require __DIR__.'/RouteSignatureParameters.php'; }
if (($argv[2] ?? '') === 'substitute') {
    require __DIR__.'/Substituted.php';
} else { require __DIR__.'/Actions.php'; }
Elide\Runtime\DefinitionPlan::sources([], __DIR__, __DIR__);
// Warm SDK definitions, but not parameter definitions: cold parameters stay native.
foreach ([Illuminate\Routing\RouteAction::class, Illuminate\Support\Str::class, Illuminate\Support\Reflector::class] as $sdk) { class_exists($sdk); }
class CustomSignatures extends Illuminate\Routing\RouteSignatureParameters {
    protected static function fromClassMethodString($uses) { $GLOBALS['hooks'][] = $uses; return parent::fromClassMethodString($uses); }
}
$GLOBALS['loads'] = []; $GLOBALS['hooks'] = []; $GLOBALS['warnings'] = [];
set_error_handler(function ($level, $message) { $GLOBALS['warnings'][] = [$level, $message]; return true; });
spl_autoload_register(function ($class) { $GLOBALS['loads'][] = $class; });
function signature($type, $action, $conditions) {
    try { return ['ok', array_map(fn ($p) => [$p->getName(), (string) $p->getType()], $type::fromAction($action, $conditions))]; }
    catch (Throwable $e) { return ['error', $e::class, $e->getMessage()]; }
}
$output = [];
foreach (['empty', 'scalar', 'typed', 'union', 'relative', 'missing', 'enumeration', 'model', 'magic', 'inherited'] as $method) {
    $action = ['uses' => 'RouteMetadataFixture\\Actions@'.$method];
    foreach ([[], ['subClass' => Illuminate\Contracts\Routing\UrlRoutable::class], ['backedEnum' => true], ['subClass' => stdClass::class], ['backedEnum' => 1]] as $condition) {
        $output[] = signature(Illuminate\Routing\RouteSignatureParameters::class, $action, $condition);
        $output[] = signature(CustomSignatures::class, $action, $condition);
    }
}
$action = ['uses' => 'RouteMetadataFixture\\Actions@typed'];
$output[] = signature(Illuminate\Routing\RouteSignatureParameters::class, $action, ['backedEnum' => true]);
$action['uses'] = 'RouteMetadataFixture\\Actions@enumeration';
$output[] = signature(Illuminate\Routing\RouteSignatureParameters::class, $action, ['backedEnum' => true]);
$output[] = signature(Illuminate\Routing\RouteSignatureParameters::class, ['uses' => function (string $a) {}], ['backedEnum' => true]);
$output[] = signature(Illuminate\Routing\RouteSignatureParameters::class, ['uses' => 'NoSuchController@noSuchMethod'], ['backedEnum' => true]);
$output[] = signature(Illuminate\Routing\RouteSignatureParameters::class, ['uses' => 'RouteMetadataFixture\\Actions'], ['backedEnum' => true]);
if ($argv[1] === 'compiled') {
    $accepted = (new ReflectionClass(Elide\Runtime\DefinitionPlan::class))->getStaticProperties()['accepted'];
    $expected = ($argv[2] ?? '') !== 'substitute';
    if (($accepted['RouteMetadataFixture\\Actions'] ?? null) !== $expected) { throw new RuntimeException('Signature definition guard was not exercised.'); }
}
// Late helper substitutions are live, including when they turn an empty filter positive.
eval('namespace Illuminate\\Reflection; function enum_exists($name) { $GLOBALS["hooks"][] = "enum:".$name; return false; } function class_exists($name) { $GLOBALS["hooks"][] = "class:".$name; return \\class_exists($name); }');
foreach (['typed', 'scalar'] as $method) {
    foreach ([['backedEnum' => true], ['subClass' => Illuminate\Contracts\Routing\UrlRoutable::class]] as $condition) {
        $output[] = signature(Illuminate\Routing\RouteSignatureParameters::class, ['uses' => 'RouteMetadataFixture\\Actions@'.$method], $condition);
    }
}
echo json_encode([$output, $GLOBALS['loads'], $GLOBALS['hooks'], $GLOBALS['warnings']], JSON_THROW_ON_ERROR);
PHP);
    $run = file_get_contents($root.'/run.php');
    $run = str_replace('Elide\\Runtime\\DefinitionPlan::sources', 'Elide\\Runtime\\DefinitionPlan::framework('.var_export($reflection->getFileName(), true).', __DIR__.\'/RouteSignatureParameters.php\'); Elide\\Runtime\\DefinitionPlan::sources', $run);
    Filesystem::write($root.'/run.php', $run);
    Filesystem::write($root.'/Substituted.php', file_get_contents($root.'/Actions.php'));
    foreach (['normal', 'substitute'] as $scenario) {
        $results = [];
        foreach (['native', 'compiled'] as $mode) {
            $process = proc_open([PHP_BINARY, $root.'/run.php', $mode, $scenario], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $results[$mode] = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') {
                throw new RuntimeException($mode.' failed: '.$error);
            }
        }
        if ($results['native'] !== $results['compiled']) {
            throw new RuntimeException('Route signature metadata parity failed: '.$scenario."\n".json_encode($results, JSON_PRETTY_PRINT));
        }
    }
    echo "PASS: route signature metadata preserves live actions, filters, cold types, autoload, helpers, subclasses and definition substitutions.\n";
} finally {
    Filesystem::remove($root);
}
