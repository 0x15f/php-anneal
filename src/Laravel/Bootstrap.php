<?php

declare(strict_types=1);

namespace Elide\Laravel;

use Elide\BuildContext;
use Elide\Support\Filesystem;
use Illuminate\Foundation\Application;
use RuntimeException;

final class Bootstrap
{
    /** @return class-string<Application> */
    public static function application(string $root, string $output = '.elide'): string
    {
        if (BuildContext::mode() === 'profile') {
            return \Elide\Profiling\Application::class;
        }
        if (BuildContext::mode() !== null) {
            return Application::class;
        }
        $root = realpath($root) ?: throw new RuntimeException('Application directory does not exist.');
        $directory = Filesystem::within($root, $output);
        if (! is_dir($directory)) {
            return Application::class;
        }
        if (! is_file($directory.'/autoload.php')) {
            throw new RuntimeException('Generated application build is incomplete.');
        }
        require_once $directory.'/autoload.php';
        if (! is_file($directory.'/Application.php')) {
            return Application::class;
        }
        $generated = 'Elide\\Generated\\Application';
        if (! is_a($generated, Application::class, true)) {
            throw new RuntimeException('Generated application type is not compatible with Laravel.');
        }

        return $generated;
    }
}
