<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\ValidationRuleParserCompiler;
use Anneal\Support\Filesystem;

$root = sys_get_temp_dir().'/anneal-rule-parser-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $compiler = new ValidationRuleParserCompiler;
    $result = $compiler->compile($root, true);
    foreach ($result['files'] as $file => $source) {
        Filesystem::write($root.'/'.$file, $source);
    }
    Filesystem::write($root.'/map.php', '<?php return '.var_export($result['map'], true).';');
    Filesystem::write($root.'/run.php', '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';'.<<<'SOURCE'
if ($argv[1] === 'compiled') {
    \Anneal\Runtime\FrameworkOverlay::install(require __DIR__.'/map.php', __DIR__);
}
class ChildRuleParser extends \Illuminate\Validation\ValidationRuleParser {}
$log = [];
$conditional = new \Illuminate\Validation\ConditionalRules(function ($data) use (&$log) { $log[] = $data->enabled; return $data->enabled; }, ['required', 'integer'], ['nullable']);
$cases = [
    [],
    ['name' => 'required|string', 'age' => ['integer', 'min:1']],
    ['age' => [3 => 'integer', 7 => 'min:1'], 'empty' => [], 'blank' => ['', '0']],
    ['items.*.id' => ['required', 'integer']],
    ['conditional' => $conditional],
    ['nested' => ['string', ['integer', 'min:1'], $conditional]],
    ['mixed' => [false, null, 0, true, 'string']],
    [0 => ['required'], 4 => 'string'],
];
$output = [];
foreach ([\Illuminate\Validation\ValidationRuleParser::class, ChildRuleParser::class] as $class) {
    foreach ([true, false] as $enabled) {
        foreach ($cases as $case) {
            $output[] = $class::filterConditionalRules($case, ['enabled' => $enabled]);
        }
    }
}
$parser = new \Illuminate\Validation\ValidationRuleParser(['items' => [['id' => 1], ['id' => 2]]]);
$output[] = $parser->explode(\Illuminate\Validation\ValidationRuleParser::filterConditionalRules(['items.*.id' => 'required|integer']));
$output[] = $log;
if ($argv[1] === 'compiled' && (new ReflectionClass(\Illuminate\Validation\ValidationRuleParser::class))->getFileName() !== __DIR__.'/framework/ValidationRuleParser.php') { throw new RuntimeException('Parser overlay inactive.'); }
echo json_encode($output, JSON_THROW_ON_ERROR);
SOURCE);
    $outputs = [];
    foreach (['native', 'compiled'] as $mode) {
        $process = proc_open([PHP_BINARY, $root.'/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['file', $root.'/child-stderr.log', 'w']], $pipes);
        $outputs[$mode] = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $error = file_get_contents($root.'/child-stderr.log');
        if ($exit !== 0 || $error !== '') {
            throw new RuntimeException($mode.' parser failed: '.$error.$outputs[$mode]);
        }
    }
    if ($outputs['native'] !== $outputs['compiled']) {
        throw new RuntimeException('Rule parser filtering changed native output or conditional callback ordering.');
    }
    if ((new ValidationRuleParserCompiler)->compile($root)['files'] !== []) {
        throw new RuntimeException('Parser optimization requires the stock-helper contract.');
    }
    echo "PASS: rule parser plain/keyed/empty/string rules, conditional callbacks, nested/object/scalar fallbacks, subclasses and wildcard expansion.\n";
} finally {
    Filesystem::remove($root);
}
