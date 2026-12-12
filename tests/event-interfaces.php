<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\EventInterfacesRecipe;
use Elide\Compiler\GeneratedSyntax;
use Elide\Compiler\NativeMethod;
use Elide\Support\Filesystem;
use Illuminate\Events\Dispatcher;
use PhpParser\PrettyPrinter\Standard;

$method = NativeMethod::read(Dispatcher::class, 'addInterfaceListeners');
$stock = in_array('--stock-helpers', $argv, true);
if (! EventInterfacesRecipe::apply($method, $stock)) {
    echo "PASS: unsupported SDK interface listener protocol declined.\n";
    exit;
}
$changed = GeneratedSyntax::method('protected function addInterfaceListeners($eventName, array $listeners = []) { return []; }');
if (EventInterfacesRecipe::apply($changed)) {
    throw new RuntimeException('Changed SDK protocol was accepted.');
}
$root = sys_get_temp_dir().'/elide-event-interfaces-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $reflection = new ReflectionMethod(Dispatcher::class, 'addInterfaceListeners');
    $source = file($reflection->getFileName());
    array_splice($source, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1, [(new Standard)->prettyPrint([$method])."\n"]);
    Filesystem::write($root.'/Dispatcher.php', implode('', $source));
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[1] === 'compiled') { require __DIR__.'/Dispatcher.php'; }
interface ParentEvent {}
interface FirstEvent extends ParentEvent {}
interface SecondEvent {}
class MetadataEvent implements FirstEvent, SecondEvent {}
class_alias(MetadataEvent::class, 'EventAlias');
class InspectEvents extends Illuminate\Events\Dispatcher {
    public function interfaces($event) { return $this->addInterfaceListeners($event); }
    protected function prepareListeners(string $eventName) {
        $GLOBALS['prepared'][] = $eventName;
        return parent::prepareListeners($eventName);
    }
}
$GLOBALS['helperCalls'] = [];
$helper = 'namespace Illuminate\\Events; function class_implements($class) { $GLOBALS["helperCalls"][] = is_object($class) ? get_class($class) : $class; return array_reverse(\\class_implements($class)); }';
if ($argv[2] === 'early') { eval($helper); }
$events = new InspectEvents;
$log = [];
foreach ([MetadataEvent::class, FirstEvent::class, ParentEvent::class, SecondEvent::class, 'Metadata*'] as $name) {
    $events->listen($name, static function (...$args) use (&$log, $name) { $log[] = $name; return $name; });
}
$out = [];
$out[] = $events->dispatch(new MetadataEvent);
$out[] = $events->dispatch(new MetadataEvent);
$events->forget(FirstEvent::class);
$events->listen(SecondEvent::class, static function () use (&$log) { $log[] = 'late'; return 'late'; });
$out[] = $events->dispatch(new MetadataEvent);
$out[] = count($events->interfaces('EventAlias'));
$out[] = count($events->interfaces(strtolower(MetadataEvent::class)));
$out[] = count($events->interfaces(new MetadataEvent));
$autoload = [];
spl_autoload_register(static function ($class) use (&$autoload) {
    $autoload[] = $class;
    if ($class === 'ColdMetadataEvent') { eval('class ColdMetadataEvent implements SecondEvent {}'); }
});
$out[] = count($events->interfaces('ColdMetadataEvent'));
$out[] = $autoload;
// A helper installed after a native call binds must not change that binding.
if ($argv[2] === 'late') { eval($helper); }
$out[] = $events->dispatch(new MetadataEvent);
$out[] = $GLOBALS['helperCalls'];
$out[] = $GLOBALS['prepared'];
$out[] = $log;
if ($argv[1] === 'compiled' && $argv[2] !== 'early') {
    $cache = (new ReflectionMethod(Illuminate\Events\Dispatcher::class, 'addInterfaceListeners'))->getStaticVariables()['__elideInterfaces'] ?? [];
    if (($cache[MetadataEvent::class] ?? null) !== class_implements(MetadataEvent::class)) { throw new RuntimeException('Interface cache never activated.'); }
}
echo json_encode($out, JSON_THROW_ON_ERROR);
SOURCE);
    foreach ($stock ? ['ordinary'] : ['early', 'late'] as $variant) {
        $outputs = [];
        foreach (['native', 'compiled'] as $mode) {
            $process = proc_open([PHP_BINARY, $root.'/run.php', $mode, $variant], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[$mode] = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') {
                throw new RuntimeException($mode.': '.$error);
            }
        }
        if ($outputs['native'] !== $outputs['compiled']) {
            throw new RuntimeException('Native/compiled interface listener behavior differs: '.$variant);
        }
    }
    echo "PASS: interface order, live listeners, aliases, cold autoload, subclass hooks and late namespace helpers.\n";
} finally {
    Filesystem::remove($root);
}
