<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use AttributeFixture\BarrierRequest;
use AttributeFixture\ChildRequest;
use AttributeFixture\CustomRequest;
use AttributeFixture\EmptyRequest;
use AttributeFixture\InheritedRequest;
use AttributeFixture\ParentRequest;
use Elide\Compiler\FormRequestAttributeRecipe;
use Elide\Compiler\FormRequestCompiler;
use Elide\Support\Filesystem;
use Illuminate\Foundation\Http\Attributes\ErrorBag;

if (! FormRequestAttributeRecipe::supported()) {
    echo "PASS: unsupported FormRequest attribute protocol declined.\n";
    exit;
}
$root = sys_get_temp_dir().'/elide-form-attributes-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/Requests.php', <<<'SOURCE'
<?php
namespace AttributeFixture;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Http\Attributes\{ErrorBag, RedirectTo, RedirectToRoute, StopOnFirstFailure, FailOnUnknownFields};
#[ErrorBag('parent')]
#[RedirectTo('/parent')]
#[StopOnFirstFailure]
#[FailOnUnknownFields(false)]
class ParentRequest extends FormRequest {
    public function probe() { $this->configureFromAttributes(); return [$this->stopOnFirstFailure, $this->redirect, $this->redirectRoute, $this->errorBag, $this->shouldFailOnUnknownFields()]; }
    public function nearest(array $a, array $p = []) { return $this->nearestClassWithAttribute($a, $p)?->name; }
}
class InheritedRequest extends ParentRequest {}
class BarrierRequest extends ParentRequest { protected $errorBag = 'property'; protected $redirectAction = 'action'; protected $stopOnFirstFailure = false; }
#[ErrorBag('child')]
#[RedirectTo('/child')]
#[RedirectToRoute('child.route')]
#[FailOnUnknownFields]
class ChildRequest extends BarrierRequest {}
class EmptyRequest extends FormRequest { public function probe() { $this->configureFromAttributes(); return [$this->stopOnFirstFailure, $this->redirect, $this->redirectRoute, $this->errorBag, $this->shouldFailOnUnknownFields()]; } }
class CustomRequest extends ParentRequest { protected function nearestClassWithAttribute(array $a, array $p = []) { $GLOBALS['attributeEffects'][] = 'custom-nearest'; return parent::nearestClassWithAttribute($a, $p); } }
SOURCE);
    Filesystem::write($root.'/Substituted.php', str_replace("ErrorBag('parent')", "ErrorBag('substituted')", file_get_contents($root.'/Requests.php')));
    require $root.'/Requests.php';
    $classes = [ParentRequest::class, InheritedRequest::class, BarrierRequest::class, ChildRequest::class, EmptyRequest::class, CustomRequest::class];
    $compiled = (new FormRequestCompiler)->compile($classes, $root);
    if ($compiled['files'] === [] || isset($GLOBALS['attributeEffects'])) {
        throw new RuntimeException('Attribute compilation eligibility or constructor effects changed.');
    }
    foreach ($compiled['files'] as $path => $source) {
        Filesystem::write($root.'/'.$path, $source);
    }
    Filesystem::write($root.'/map.php', '<?php return '.var_export($compiled['map'], true).';');
    $errorBag = file_get_contents((new ReflectionClass(ErrorBag::class))->getFileName());
    $errorBag = str_replace('//', '$GLOBALS["attributeEffects"][] = ["error-bag", $name]; //', $errorBag, $changed);
    if ($changed !== 1) {
        throw new RuntimeException('Attribute constructor fixture could not be created.');
    }
    Filesystem::write($root.'/ErrorBag.php', $errorBag);
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
require __DIR__.'/ErrorBag.php';
Elide\Runtime\DefinitionPlan::sources([], __DIR__, __DIR__);
if ($argv[1] === 'compiled') { Elide\Runtime\FrameworkOverlay::install(require __DIR__.'/map.php', __DIR__); }
$GLOBALS['autoloadEvents'] = [];
spl_autoload_register(static function ($class) { if (str_starts_with($class, 'Illuminate\\') || str_starts_with($class, 'Symfony\\')) { $GLOBALS['autoloadEvents'][] = $class; } }, true, true);
require __DIR__.($argv[2] === 'substituted' ? '/Substituted.php' : '/Requests.php');
#[Illuminate\Foundation\Http\Attributes\ErrorBag('runtime-child')]
class RuntimeChild extends AttributeFixture\InheritedRequest {}
$GLOBALS['attributeEffects'] = [];
$out = [];
foreach ([AttributeFixture\ParentRequest::class, AttributeFixture\InheritedRequest::class, AttributeFixture\BarrierRequest::class, AttributeFixture\ChildRequest::class, AttributeFixture\EmptyRequest::class, AttributeFixture\CustomRequest::class, RuntimeChild::class] as $class) {
    $v = new $class;
    foreach ([false, true, false] as $global) {
        Illuminate\Foundation\Http\FormRequest::failOnUnknownFields($global);
        $out[] = $v->probe();
    }
    if (method_exists($v, 'nearest')) {
        $out[] = $v->nearest([Illuminate\Foundation\Http\Attributes\ErrorBag::class]);
        $out[] = $v->nearest([Illuminate\Foundation\Http\Attributes\ErrorBag::class], ['errorBag']);
        $out[] = $v->nearest(['UnknownAttribute'], ['redirect']);
    }
}
if ($argv[1] === 'compiled') {
    $active = (new ReflectionMethod(Illuminate\Foundation\Http\FormRequest::class, 'nearestClassWithAttribute'))->getStaticVariables()['__elide_identity'] ?? [];
    foreach ([AttributeFixture\ParentRequest::class, AttributeFixture\InheritedRequest::class, AttributeFixture\BarrierRequest::class, AttributeFixture\ChildRequest::class, AttributeFixture\EmptyRequest::class] as $class) {
        if (($active[$class] ?? false) !== ($argv[2] !== 'substituted')) { throw new RuntimeException('Attribute plan did not activate: '.$class); }
    }
    if (isset($active[AttributeFixture\CustomRequest::class]) || isset($active[RuntimeChild::class])) { throw new RuntimeException('Unknown or custom class used attribute plan.'); }
}
echo json_encode([$out, $GLOBALS['attributeEffects'], $GLOBALS['autoloadEvents']], JSON_THROW_ON_ERROR);
SOURCE);
    foreach (['ordinary', 'substituted'] as $variant) {
        $outputs = [];
        foreach (['native', 'compiled'] as $mode) {
            $errorPath = $root.'/'.$mode.'.stderr';
            $process = proc_open([PHP_BINARY, $root.'/run.php', $mode, $variant], [1 => ['pipe', 'w'], 2 => ['file', $errorPath, 'w']], $pipes);
            $outputs[$mode] = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $code = proc_close($process);
            $error = file_get_contents($errorPath);
            if ($code !== 0 || $error !== '') {
                throw new RuntimeException($mode.': '.$error);
            }
        }
        if ($outputs['native'] !== $outputs['compiled']) {
            throw new RuntimeException('Native/compiled FormRequest attribute differential mismatch: '.$outputs['native'].' / '.$outputs['compiled']);
        }
    }
    echo "PASS: FormRequest attribute ownership, inheritance barriers, live constructors/global state, custom overrides, unknown signatures and runtime subclasses.\n";
} finally {
    Filesystem::remove($root);
}
