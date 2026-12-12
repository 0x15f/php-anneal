<?php

declare(strict_types=1);

namespace Anneal\Support {
    function realpath(string $path): string|false
    {
        if (($GLOBALS['annealVanishingPath'] ?? null) === $path) {
            $GLOBALS['annealVanishingPath'] = null;
            \rmdir($path);
        }

        return \realpath($path);
    }
}

namespace {
    require dirname(__DIR__).'/vendor/autoload.php';

    use Anneal\Support\Filesystem;

    $root = sys_get_temp_dir().'/anneal-path-race-'.bin2hex(random_bytes(6));
    $outside = $root.'-outside';
    mkdir($root, 0700);
    mkdir($outside, 0700);
    $root = realpath($root);
    try {
        mkdir($root.'/generated');
        $GLOBALS['annealVanishingPath'] = $root.'/generated';
        $path = Filesystem::within($root, 'generated');
        if ($path !== $root.'/generated' || file_exists($path)) {
            throw new RuntimeException('A concurrently removed target was not resolved through its remaining parent.');
        }
        foreach (['escape' => $outside, 'dangling' => $outside.'/missing'] as $name => $destination) {
            symlink($destination, $root.'/'.$name);
            try {
                Filesystem::within($root, $name.'/child');
                throw new RuntimeException('An escaping or dangling symlink was accepted.');
            } catch (RuntimeException $error) {
                if (! str_contains($error->getMessage(), 'Path escapes')) {
                    throw $error;
                }
            }
        }
        echo "PASS disappearing path validation and preserved escaping/dangling symlink rejection\n";
    } finally {
        unset($GLOBALS['annealVanishingPath']);
        Filesystem::remove($root);
        Filesystem::remove($outside);
    }
}
