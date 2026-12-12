<?php

declare(strict_types=1);

namespace Elide\Console;

use Elide\BuildContext;
use Elide\Compiler\Compiler;
use Elide\Configuration;
use Elide\Profiling\Container;
use Elide\Profiling\Session;
use Elide\Project;
use Elide\Runtime\Artifact;
use Elide\Support\BuildStore;
use Elide\Support\Filesystem;
use RuntimeException;

final class Application
{
    public function run(array $argv): int
    {
        $context = false;
        try {
            $command = $argv[1] ?? 'help';
            $options = $this->options(array_slice($argv, 2));
            if ($command === 'help' || $command === '--help') {
                echo "Elide — Ahead-of-time transpilation for Laravel applications.\n\n".
                    "Commands: init, analyze, compile, verify, explain, profile, clean, version\n".
                    "Options: --project=PATH --config=elide.php --json --boot --strict --runner=FILE --no-autoload\n\n".
                    "--no-autoload verifies framework source files without loading cold declarations (verify/explain only).\n".
                    "--boot executes the project's bootstrap and service providers.\n".
                    "Generated application source is private to the project; do not publish it.\n";

                return 0;
            }
            if ($command === 'version') {
                echo 'Elide '.Compiler::VERSION."\n";

                return 0;
            }
            BuildContext::enter($command === 'profile' ? 'profile' : 'compile');
            $context = true;
            $root = realpath($options['project'] ?? getcwd()) ?: throw new RuntimeException('Project does not exist.');
            $file = $options['config'] ?? 'elide.php';
            if (str_contains($file, '/') || str_contains($file, '\\') || $file === '') {
                throw new RuntimeException('Configuration must be a filename in the project root.');
            }
            if ($command === 'init') {
                if (file_exists($root.'/'.$file)) {
                    throw new RuntimeException('Configuration already exists.');
                }
                Filesystem::write($root.'/'.$file, "<?php\n\nreturn [\n    'sources' => ['app'],\n    'output' => '.elide',\n    'passes' => ['container', 'facades'],\n    'classes' => [],\n    'intrinsics' => [],\n];\n");
                echo "Created $file. Add /.elide/ to your project's .gitignore.\n";

                return 0;
            }
            if (isset($options['no-autoload']) && ! in_array($command, ['verify', 'explain'], true)) {
                throw new RuntimeException('--no-autoload is available only for verify and explain.');
            }
            $config = Configuration::load($root, $file);
            $directory = Filesystem::within($config->root, $config->output);
            if ($command === 'profile') {
                if (! isset($options['boot'], $options['runner'])) {
                    throw new RuntimeException('Profiling requires --boot and --runner=project-relative.php.');
                }
                Session::start($root);
                try {
                    $application = Project::load($config, true);
                    $boot = Session::stopReport();
                    if (! $application instanceof Container && ! $application instanceof \Elide\Profiling\Application) {
                        throw new RuntimeException('Use Elide\\Profiling\\Application or Container in your profiling bootstrap.');
                    }
                    $runner = require Filesystem::within($root, $options['runner']);
                    if (! is_callable($runner)) {
                        throw new RuntimeException('Profile runner must return a callable.');
                    }
                    Session::start($root);
                    $runner($application);
                    $workload = Session::stopReport();
                    echo json_encode(['profile_format' => 1, 'php' => PHP_VERSION,
                        'boot' => $boot['resolutions'], 'workload' => $workload['resolutions'],
                        'calls' => ['boot' => $boot['calls'], 'workload' => $workload['calls']],
                        'duration_ns' => ['boot' => $boot['duration_ns'], 'workload' => $workload['duration_ns']]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";

                    return 0;
                } finally {
                    if (Session::enabled()) {
                        Session::stop();
                    }
                }
            }
            if ($command === 'verify' || $command === 'explain') {
                $manifest = Artifact::verify($directory, autoloadFramework: ! isset($options['no-autoload']));
                $this->report($manifest, isset($options['json']), $command === 'explain');

                return 0;
            }
            if ($command === 'clean') {
                BuildStore::clean($config->root, $config->output);
                echo "Removed generated build.\n";

                return 0;
            }
            if (! in_array($command, ['analyze', 'compile'], true)) {
                throw new RuntimeException('Unknown command: '.$command);
            }
            $application = Project::load($config, isset($options['boot']));
            $compiler = new Compiler;
            // Strict inspection happens before any build files are written.
            $manifest = $compiler->run($config, false, $application);
            if (isset($options['strict'])) {
                foreach ($manifest['diagnostics'] as $diagnostic) {
                    if (in_array($diagnostic->status, ['fallback', 'dynamic'], true)) {
                        $this->report($manifest, isset($options['json']), true);

                        return 2;
                    }
                }
            }
            if ($command === 'compile') {
                $manifest = (new Compiler)->run($config, true, $application);
            }
            $this->report($manifest, isset($options['json']));

            return 0;
        } catch (\Throwable $error) {
            fwrite(STDERR, 'Elide: '.$error->getMessage()."\n");

            return 1;
        } finally {
            if ($context) {
                BuildContext::leave();
            }
        }
    }

    private function options(array $arguments): array
    {
        $options = [];
        foreach ($arguments as $argument) {
            if (in_array($argument, ['--json', '--boot', '--strict', '--no-autoload'], true)) {
                $options[substr($argument, 2)] = true;
            } elseif (preg_match('/^--(project|config|runner)=(.+)$/', $argument, $match)) {
                $options[$match[1]] = $match[2];
            } else {
                throw new RuntimeException('Unknown option: '.$argument);
            }
        }

        return $options;
    }

    private function report(array $manifest, bool $json, bool $details = false): void
    {
        if ($json) {
            echo json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

            return;
        }
        $counts = [];
        foreach ($manifest['diagnostics'] as $item) {
            $item = (array) $item;
            $counts[$item['status']] = ($counts[$item['status']] ?? 0) + 1;
            if ($details) {
                echo '['.$item['pass'].':'.$item['status'].'] '.$item['symbol'].' — '.$item['reason']."\n";
            }
        }
        echo count($manifest['inputs']).' files; '.json_encode($counts, JSON_THROW_ON_ERROR)."\n";
    }
}
