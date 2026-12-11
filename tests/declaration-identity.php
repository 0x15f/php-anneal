<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Project;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-declaration-identity-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
try {
    Filesystem::write($root.'/types/Base.php', '<?php namespace DeclarationFixture; class Base {}');
    Filesystem::write($root.'/app/Service.php', <<<'SOURCE'
<?php
namespace DeclarationFixture;
if ($GLOBALS['alternate'] ?? false) {
    class Service extends Base {
        public function __construct(public int $number = 9) {}
        public function handle(int $value = 9): array { return [$this->number, $value]; }
    }
    return;
}
class Service extends Base {
    public function __construct(public int $number = 1) {}
    public function handle(int $value = 1): array { return [$this->number, $value]; }
}
SOURCE);
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === \'DeclarationFixture\\\\Base\') { require_once __DIR__.\'/../types/Base.php\'; } elseif ($class === \'DeclarationFixture\\\\Service\') { require_once __DIR__.\'/../app/Service.php\'; } });');
    $config = new Configuration($root, passes: ['container', 'methods', 'controllers']);
    Project::load($config, false);
    $manifest = (new Compiler)->run($config);
    Filesystem::write($root.'/run.php', <<<'SOURCE'
<?php
require __DIR__.'/vendor/autoload.php';
$GLOBALS['alternate'] = $argv[2] === 'alternate';
if ($argv[1] === 'compiled') { require __DIR__.'/.anneal/autoload.php'; $container = new \Anneal\Generated\Container; $dispatcher = new \Anneal\Generated\ControllerDispatcher($container); }
else { $container = new \Illuminate\Container\Container; $dispatcher = new \Illuminate\Routing\ControllerDispatcher($container); }
$service = $container->make(DeclarationFixture\Service::class);
$route = new \Illuminate\Routing\Route(['GET'], '/', []);
$route->bind(\Illuminate\Http\Request::create('/'));
$result = [$service->number, $container->call([$service, 'handle']), $dispatcher->dispatch($route, $service, 'handle')];
$expected = $GLOBALS['alternate'] ? 9 : 1;
if ($argv[1] === 'native' && $result !== [$expected, [$expected, $expected], [$expected, $expected]]) { throw new RuntimeException('Native declaration control did not select the expected site.'); }
echo json_encode($result, JSON_THROW_ON_ERROR);
SOURCE);
    foreach (['original', 'alternate'] as $selection) {
        $outputs = [];
        foreach (['native', 'compiled'] as $mode) {
            $command = [PHP_BINARY];
            foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $option) {
                $command = [...$command, '-d', $option.'='.ini_get($option)];
            }
            $process = proc_open([...$command, '-d', 'opcache.file_update_protection=0', $root.'/run.php', $mode, $selection], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') {
                throw new RuntimeException('Declaration identity child failed: '.$output.$error);
            }
            $outputs[$mode] = $output;
        }
        if ($outputs['native'] !== $outputs['compiled']) {
            throw new RuntimeException('Same-file declaration substitution changed construction or method defaults: '.json_encode($outputs));
        }
    }
    $compiled = array_filter($manifest['diagnostics'], static fn ($entry) => $entry->status === 'compiled' && str_contains($entry->symbol, 'DeclarationFixture\\Service'));
    if ($compiled !== []) {
        throw new RuntimeException('Ambiguous declaration sites were compiled.');
    }
    echo "PASS: same-file alternative declarations retain native constructor, callback and controller defaults across cold boot selections.\n";
} finally {
    Filesystem::remove($root);
}
