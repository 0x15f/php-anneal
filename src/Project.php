<?php

declare(strict_types=1);

namespace Anneal;

use Anneal\Support\Filesystem;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

final class Project
{
    public static function load(Configuration $config, bool $boot): mixed
    {
        return BuildContext::run(static fn () => self::loadInContext($config, $boot));
    }

    private static function loadInContext(Configuration $config, bool $boot): mixed
    {
        $autoload = Filesystem::within($config->root, 'vendor/autoload.php');
        if (is_file($autoload)) {
            require_once $autoload;
        }
        if (! $boot) {
            return null;
        }
        $bootstrap = Filesystem::within($config->root, $config->bootstrap ?? 'bootstrap/app.php');
        if (! is_file($bootstrap)) {
            throw new RuntimeException('Application bootstrap does not exist.');
        }
        $application = require $bootstrap;
        if ($application instanceof Application) {
            $application->make(Kernel::class)->bootstrap();
        } elseif (! $application instanceof Container) {
            throw new RuntimeException('Bootstrap must return a Laravel application or container.');
        }

        return $application;
    }
}
