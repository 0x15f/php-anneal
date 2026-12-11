<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

$root = sys_get_temp_dir().'/anneal-config-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root.'/app');
try {
    Filesystem::write($root.'/app/keys.php', <<<'PHP'
<?php
function configKeys() {
    config('demo.path'); config('null.value'); config('flat.key'); config('objects.value');
    config('arrays.0.value'); config('deep..value'); config(''); config('123'); config('absent.key');
    config(key: 'named.key', default: 'ignored');
    \Illuminate\Support\Facades\Config::get('facade.path');
}
PHP);
    $application = new Container;
    $marker = 'fixture-runtime-only-config-value';
    $application->instance('config', new Repository(['private' => ['token' => $marker]]));
    $manifest = (new Compiler)->run(new Configuration($root, passes: ['config'], intrinsics: in_array('--stock-helpers', $argv, true) ? ['framework.stock-helpers'] : []), application: $application);
    if (str_contains(json_encode($manifest, JSON_THROW_ON_ERROR), $marker)) {
        throw new RuntimeException('Configuration metadata captured a runtime value.');
    }
    $combined = (new Compiler)->run(new Configuration($root, output: '.combined', passes: ['config', 'serializers'], intrinsics: ['data.scope']), write: false);
    if (isset($manifest['framework_overlays']['Illuminate\\Config\\Repository']) && ! isset($combined['framework_overlays']['Illuminate\\Config\\Repository'])) {
        throw new RuntimeException('Scoped serialization replaced the configuration ownership map.');
    }
    $facades = (new Compiler)->run(new Configuration($root, output: '.facades', passes: ['config', 'facades']), write: false);
    if (isset($manifest['framework_overlays']['Illuminate\\Config\\Repository'])
        && array_filter($facades['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'config' && $diagnostic->symbol === 'facade.path' && $diagnostic->status === 'compiled') === []) {
        throw new RuntimeException('Facade lowering hid the original configuration key.');
    }
    foreach (['ConfigPlans.php', 'framework/ConfigRepository.php', 'manifest.json'] as $file) {
        if (is_file($root.'/.anneal/'.$file) && str_contains(file_get_contents($root.'/.anneal/'.$file), $marker)) {
            throw new RuntimeException('Configuration compilation captured a runtime value.');
        }
    }
    $compiled = isset($manifest['framework_overlays']['Illuminate\\Config\\Repository']);
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'PHP'
if ($argv[1] === 'compiled') { require __DIR__.'/.anneal/autoload.php'; }
class ConfigEvents { public static array $events = []; }
class ConfigObject implements \ArrayAccess {
    public function __construct(private array $values) {}
    public function offsetExists(mixed $offset): bool { ConfigEvents::$events[] = 'has:'.$offset; return array_key_exists($offset, $this->values); }
    public function offsetGet(mixed $offset): mixed { ConfigEvents::$events[] = 'get:'.$offset; return $this->values[$offset]; }
    public function offsetSet(mixed $offset, mixed $value): void { throw new LogicException('Unexpected write'); }
    public function offsetUnset(mixed $offset): void { throw new LogicException('Unexpected unset'); }
}
class ConfigMagic extends \Illuminate\Config\Repository {
    public function __construct() { unset($this->items); }
    public function __get($name) { ConfigEvents::$events[] = 'magic-get:'.$name; return ['demo' => ['path' => 'magic']]; }
    public function __isset($name) { ConfigEvents::$events[] = 'magic-isset:'.$name; return false; }
}
class ConfigMutable extends \Illuminate\Config\Repository { public function replace($value) { $this->items = $value; } }
class ConfigMany extends \Illuminate\Config\Repository {
    public function getMany($keys) { ConfigEvents::$events[] = 'many'; return parent::getMany($keys); }
}
$config = new \Illuminate\Config\Repository(['demo' => ['path' => 'first'], 'null' => ['value' => null], 'flat.key' => 'literal', 'flat' => ['key' => 'nested'], 'objects' => new ConfigObject(['value' => 'object']), 'arrays' => [['value' => 'zero']], 'deep' => ['' => ['value' => 'empty-segment']], '' => 'empty-key', 123 => 'numeric', 'named' => ['key' => 'named']]);
$values = [];
foreach (['demo.path', 'demo.path', 'null.value', 'flat.key', 'objects.value', 'arrays.0.value', 'deep..value', '', '123', 'named.key'] as $key) {
    $values[] = $config->get($key, static function () { ConfigEvents::$events[] = 'unexpected-default'; return 'bad'; });
}
$config->set('demo.path', 'second'); $values[] = $config['demo.path'];
$config->offsetUnset('demo.path'); $values[] = $config->get('demo.path', 'fallback');
$values[] = $config->get('absent.key', static function () { ConfigEvents::$events[] = 'default'; return 'lazy'; });
$values[] = (new ConfigMagic)->get('demo.path');
$mutable = new ConfigMutable(['demo' => ['path' => 'array']]);
$values[] = $mutable->get('demo.path');
$mutable->replace(new ConfigObject(['demo.path' => 'object-root'])); $values[] = $mutable->get('demo.path');
$mutable->replace(['demo' => ['path' => 'array-again']]); $values[] = $mutable->get('demo.path');
$values[] = (new ConfigMany(['demo' => ['path' => 'many']]))->get(['demo.path' => 'fallback']);
$app = new \Illuminate\Container\Container;
$app->instance('config', $config);
$manager = new \Illuminate\Database\DatabaseManager($app, new \Illuminate\Database\Connectors\ConnectionFactory($app));
$config->set('database.default', 'before'); $values[] = $manager->getDefaultConnection();
$config->set('database.default', 'after'); $values[] = $manager->getDefaultConnection();
if ($argv[2] === 'guarded') {
    eval('namespace Illuminate\\Support; function is_null($value) { \\ConfigEvents::$events[] = "support-null"; return \\is_null($value); }');
    $values[] = $config->get('demo.path', 'still-null');
}
$flags = class_exists('Anneal\\Generated\\ConfigPlans', false) ? \Anneal\Generated\ConfigPlans::$accepted : [];
$owned = (new ReflectionClass(\Illuminate\Config\Repository::class))->getFileName() === __DIR__.'/.anneal/framework/ConfigRepository.php';
echo json_encode(['values' => $values, 'events' => ConfigEvents::$events, 'owned' => $owned, 'active' => $flags[\Illuminate\Config\Repository::class] ?? null, 'magic' => $flags[ConfigMagic::class] ?? null], JSON_THROW_ON_ERROR);
PHP);
    $results = [];
    $command = [PHP_BINARY, '-d', 'opcache.file_update_protection=0'];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size', 'zend.exception_ignore_args'] as $option) {
        $command = [...$command, '-d', $option.'='.ini_get($option)];
    }
    foreach (['native', 'compiled'] as $mode) {
        $pipes = [];
        $process = proc_open([...$command, $root.'/run.php', $mode, in_array('--stock-helpers', $argv, true) ? 'stock' : 'guarded'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '') {
            throw new RuntimeException('Configuration child failed: '.$output.$error);
        }
        $results[$mode] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
    if ($results['native']['values'] !== $results['compiled']['values'] || $results['native']['events'] !== $results['compiled']['events']) {
        throw new RuntimeException('Literal configuration values, mutations, defaults or object/magic policies changed: '.json_encode($results));
    }
    if ($compiled && (! $results['compiled']['owned'] || $results['compiled']['active'] !== true || $results['compiled']['magic'] !== false)) {
        throw new RuntimeException('Configuration test did not activate owned storage and magic fallback: '.json_encode($results));
    }
    $expected = ['first', 'first', null, 'literal', 'object', 'zero', 'empty-segment', 'empty-key', 'numeric', 'named', 'second', null, 'lazy', 'magic', 'array', 'object-root', 'array-again', ['demo.path' => 'many'], 'before', 'after'];
    if (! in_array('--stock-helpers', $argv, true)) {
        $expected[] = null;
    }
    if ($results['native']['values'] !== $expected) {
        throw new RuntimeException('Configuration fixture did not exercise the intended policies.');
    }
    eval('namespace Illuminate\\Support; function is_null($value) { return \\is_null($value); }');
    $unsupported = (new Compiler)->run(new Configuration($root, output: '.unsupported', passes: ['config']), write: false);
    if (isset($unsupported['framework_overlays']['Illuminate\\Config\\Repository'])
        || array_filter($unsupported['diagnostics'], static fn ($diagnostic) => $diagnostic->pass === 'config' && $diagnostic->status === 'fallback') === []) {
        throw new RuntimeException('Existing array-helper namespace overrides were not an explicit native fallback.');
    }
    echo "PASS: literal configuration paths, nulls, dotted-key precedence, mutation, lazy defaults, object-backed storage, getMany and magic fallback.\n";
} finally {
    Filesystem::remove($root);
}
