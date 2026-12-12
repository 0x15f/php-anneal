<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Runtime\Artifact;
use Elide\Support\Filesystem;

if (($argv[1] ?? '') === '--activate') {
    require $argv[2].'/autoload.php';
    if (constant('Elide\\Generated\\PROJECT_ROOT') !== $argv[3]) {
        throw new RuntimeException('Generated activation selected the wrong project root.');
    }
    exit;
}

$root = sys_get_temp_dir().'/elide-artifact-review-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
$root = realpath($root);
mkdir($root.'/app');
$failures = [];
try {
    foreach (['.elide', './dot-build', 'nested/./dot-build', '0/build', 'link/build'] as $output) {
        foreach ([[], ['release.immutable']] as $intrinsics) {
            $caseRoot = $root.'/case-'.bin2hex(random_bytes(4));
            mkdir($caseRoot, 0700);
            mkdir($caseRoot.'/app');
            if ($output === 'link/build') {
                mkdir($caseRoot.'/nested/parent', 0700, true);
                symlink($caseRoot.'/nested/parent', $caseRoot.'/link');
            }
            (new Compiler)->run(new Configuration($caseRoot, output: $output, passes: [], intrinsics: $intrinsics));
            $directory = realpath($caseRoot.'/'.$output);
            try {
                $manifest = Artifact::verify($directory);
                // Check the header root calculation without activating a process-global root.
                if (dirname($directory, $manifest['project_depth']) !== $caseRoot) {
                    throw new RuntimeException('Artifact depth does not recover the project root.');
                }
                $process = proc_open([PHP_BINARY, __FILE__, '--activate', $directory, $caseRoot], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $outputText = stream_get_contents($pipes[1]);
                $errorText = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($process) !== 0 || $outputText !== '' || $errorText !== '') {
                    throw new RuntimeException('Generated activation failed: '.$outputText.$errorText);
                }
            } catch (Throwable $error) {
                $failures[] = $output.' ['.implode(',', $intrinsics).']: '.$error->getMessage();
            }
        }
    }
    if ($failures !== []) {
        throw new RuntimeException(implode("\n", $failures));
    }
    foreach (['./.', 'root-link'] as $output) {
        if ($output === 'root-link') {
            symlink($root, $root.'/root-link');
        }
        try {
            (new Compiler)->run(new Configuration($root, output: $output, passes: []), write: false);
            throw new RuntimeException('Output resolving to the project root was accepted.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Output must be a directory inside the project root.') {
                throw $error;
            }
        }
    }
    echo "PASS: accepted output path spellings preserve deployment root depth.\n";
} finally {
    Filesystem::remove($root);
}
