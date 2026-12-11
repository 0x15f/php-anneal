<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Support\Filesystem;

function pureReportRun(string $root, array $arguments): array
{
    $pipes = [];
    $process = proc_open([PHP_BINARY, dirname(__DIR__).'/bin/anneal', ...$arguments, '--project='.$root, '--json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($error !== '') {
        throw new RuntimeException('Graph report CLI failed: '.substr($error, 0, 2000));
    }

    return [$status, json_decode($output, true, flags: JSON_THROW_ON_ERROR), $output];
}

$root = sys_get_temp_dir().'/anneal-pure-report-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    Filesystem::write($root.'/app/Classes.php', <<<'SOURCE'
<?php
namespace ReportFixture;
interface Port {}
class Leaf implements Port {}
class Root { public function __construct(public Port $leaf) {} }
class Impure { public function __construct(public Port $leaf) { $GLOBALS['applicationCode'] = true; } }
class Defaulted { public string $label = 'synthetic-unreported-default-value'; public function __construct(public Port $leaf) {} }
SOURCE);
    Filesystem::write($root.'/bootstrap.php', '<?php require_once __DIR__.\'/app/Classes.php\'; $c = new \\Illuminate\\Container\\Container; $c->bind(\\ReportFixture\\Port::class, \\ReportFixture\\Leaf::class); return $c;');
    Filesystem::write($root.'/anneal.php', '<?php return '.var_export(['passes' => ['container', 'graphs'], 'intrinsics' => ['framework.stock-helpers', 'graphs.stages', 'graphs.pure'], 'bootstrap' => 'bootstrap.php'], true).';');
    [$status, $analyzed, $output] = pureReportRun($root, ['analyze', '--boot']);
    if ($status !== 0 || is_dir($root.'/.anneal') || str_contains($output, 'synthetic-unreported-default-value')) {
        throw new RuntimeException('Analysis wrote artifacts or exposed a property default.');
    }
    $plans = $analyzed['pure_graphs'];
    if (($plans['ReportFixture\\Root']['allocations'] ?? null) !== 2 || ($plans['ReportFixture\\Leaf']['status'] ?? null) !== 'skipped'
        || ($plans['ReportFixture\\Defaulted']['status'] ?? null) !== 'compiled' || ($plans['ReportFixture\\Impure']['status'] ?? null) !== 'fallback' || ! str_contains($plans['ReportFixture\\Impure']['reason'], 'computed assignment')) {
        throw new RuntimeException('Analysis omitted graph eligibility or its specific boundary.');
    }
    [$status, $strict] = pureReportRun($root, ['compile', '--boot', '--strict']);
    if ($status !== 2 || is_dir($root.'/.anneal') || $strict['pure_graphs'] !== $plans) {
        throw new RuntimeException('Strict compilation did not reject the unsupported graph before writing.');
    }
    [$status, $compiled] = pureReportRun($root, ['compile', '--boot']);
    if ($status !== 0 || $compiled['pure_graphs'] !== $plans) {
        throw new RuntimeException('Compiled graph report differs from analysis.');
    }
    [$status, $explained] = pureReportRun($root, ['explain', '--no-autoload']);
    if ($status !== 0 || $explained['pure_graphs'] !== $plans) {
        throw new RuntimeException('Explain did not retain graph planning metadata.');
    }
    $single = $root.'/single';
    Filesystem::write($single.'/app/Leaf.php', '<?php namespace SingleReportFixture; class Leaf { public function __construct() { $GLOBALS["businessCode"] = true; } }');
    Filesystem::write($single.'/bootstrap.php', '<?php require_once __DIR__.\'/app/Leaf.php\'; return new \\Illuminate\\Container\\Container;');
    Filesystem::write($single.'/anneal.php', file_get_contents($root.'/anneal.php'));
    [$status, $singlePlan] = pureReportRun($single, ['compile', '--boot', '--strict']);
    if ($status !== 0 || ($singlePlan['pure_graphs']['SingleReportFixture\\Leaf']['status'] ?? null) !== 'skipped') {
        throw new RuntimeException('A single allocation incorrectly failed strict compilation.');
    }
    echo "PASS graph analysis/explain eligibility, private-default omission and strict pre-write boundaries\n";
} finally {
    Filesystem::remove($root);
}
