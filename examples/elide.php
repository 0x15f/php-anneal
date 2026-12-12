<?php

// Copy to your Laravel application's root as elide.php.
// Optional profiles and their contracts are explained in examples/README.md.
return [
    'sources' => ['app'],
    'output' => '.elide',
    'passes' => ['container', 'facades'],
    'classes' => [],
    'intrinsics' => [],
];
