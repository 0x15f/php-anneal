<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Project;
use Elide\Support\Filesystem;

$root = sys_get_temp_dir().'/elide-symlinks-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
mkdir($root.'/support');
try {
    Filesystem::write($root.'/support/Real.php', '<?php namespace LinkFixture; final class Linked { public string $origin = __FILE__; public string $directory = __DIR__; public function __construct() {} }');
    if (! symlink($root.'/support/Real.php', $root.'/app/Linked.php')) {
        throw new RuntimeException('Cannot create the source-link fixture.');
    }
    Filesystem::write($root.'/vendor/autoload.php', '<?php require_once '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).'; spl_autoload_register(static function ($class) { if ($class === '.var_export('LinkFixture\\Linked', true).') { require __DIR__.\'/../app/Linked.php\'; } });');
    $config = new Configuration($root, passes: ['container']);
    Project::load($config, false);
    (new Compiler)->run($config);
    (new Compiler)->run(new Configuration($root, output: '.elide-stock', passes: ['container'], intrinsics: ['framework.stock-helpers']));
    Filesystem::write($root.'/run.php', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
class CountingBase extends \Illuminate\Container\Container {
    public int $builds = 0;
    public function build($concrete) { $this->builds++; return parent::build($concrete); }
}
if (($argv[1] ?? '') !== 'original') {
    require __DIR__.($argv[1] === 'stock' ? '/.elide-stock/autoload.php' : '/.elide/autoload.php');
    class CountingCompiled extends CountingBase { use \Elide\Generated\BuildsServices; }
    $container = new CountingCompiled;
} else { $container = new CountingBase; }
$value = $container->make(\LinkFixture\Linked::class);
echo json_encode([$value->origin, $value->directory, $container->builds], JSON_THROW_ON_ERROR);
PHP);
    $results = [];
    foreach (['original', 'compiled', 'stock'] as $mode) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Linked source fixture failed: '.$error);
        }
        $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
    if ($results[0] !== [$root.'/support/Real.php', $root.'/support', 1]
        || $results[1] !== $results[0]
        || $results[2] !== [$root.'/support/Real.php', $root.'/support', 0]) {
        throw new RuntimeException('Linked source lost canonical magic constants or constructor eligibility.');
    }
    echo "PASS: canonical linked-source constants and accepted compiled constructor identity.\n";
} finally {
    Filesystem::remove($root);
}
