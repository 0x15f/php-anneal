<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixtures/Services.php';

use Anneal\Profiling\Container;
use Anneal\Profiling\Session;
use Anneal\Tests\Fixtures\Leaf;
use Anneal\Tests\Fixtures\Port;
use Anneal\Tests\Fixtures\Root;

$container = new Container;
$container->singleton(Port::class, Leaf::class);
Session::start();
$container->make(Root::class);
$container->make(Root::class);
try {
    $container->make('SyntheticMissingClass');
} catch (Throwable) {
}
$profile = Session::stop();
if ($profile[Root::class]['calls'] !== 2 || $profile[Port::class]['calls'] !== 4
    || $profile['SyntheticMissingClass']['failed'] !== 1
    || $profile[Root::class]['inclusive_ns'] < $profile[Root::class]['exclusive_ns']) {
    throw new RuntimeException('Profiling did not retain nested/singleton/error accounting.');
}
Session::start();
$container->make(Port::class);
$reset = Session::stop();
if (count($reset) !== 1 || $reset[Port::class]['calls'] !== 1) {
    throw new RuntimeException('Profiling phases were not reset.');
}
echo "PASS: nested, singleton, failure and phase profiling.\n";
