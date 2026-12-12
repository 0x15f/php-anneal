<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\PureConstructor;
use Elide\Support\Filesystem;
use PureMultiplicationFixture\ConstantParameter;
use PureMultiplicationFixture\Parameter;

$root = sys_get_temp_dir().'/elide-pure-multiplication-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $source = <<<'PHP'
<?php
namespace PureMultiplicationFixture;
class Fields { public int $limit = 20 * 1024 * 1024; public array $sizes = [0 * 8, 2 * (3 * 4)]; }
class Parameter { public function __construct(public int $limit = 20 * 1024 * 1024) {} }
class Negative { public $limit = -2 * 4; }
class Floating { public $limit = 2.0 * 4; }
class Addition { public $limit = (2 + 3) * 4; }
class ConstantDefault { public $limit = ColdSyntheticConstants::VALUE * 4; }
class ConstantParameter { public function __construct(public int $limit = ColdSyntheticConstants::VALUE * 4) {} }
class Observable { public function __construct(public int $limit = 2 * 4) { $GLOBALS['synthetic-constructor-ran'] = true; } }
PHP;
    $source .= 'class Overflow { public $limit = '.PHP_INT_MAX.' * 2; }';
    $source .= 'class Deep { public $limit = '.str_repeat('1 * (', 66).'1'.str_repeat(')', 66).'; }';
    Filesystem::write($root.'/Fixtures.php', $source);
    require $root.'/Fixtures.php';
    $autoload = [];
    spl_autoload_register(static function ($name) use (&$autoload) {
        $autoload[] = $name;
    });
    foreach (['Fields', 'Parameter'] as $name) {
        if (! PureConstructor::supports(new ReflectionClass('PureMultiplicationFixture\\'.$name))) {
            throw new RuntimeException('Bounded literal multiplication did not compile: '.$name);
        }
    }
    $parameter = (new ReflectionClass(Parameter::class))->getConstructor()->getParameters()[0];
    if (! PureConstructor::omittedDefault($parameter)) {
        throw new RuntimeException('Bounded multiplied parameter default was not recognized without evaluation.');
    }
    foreach (['Negative', 'Floating', 'Addition', 'ConstantDefault', 'Observable', 'Overflow', 'Deep'] as $name) {
        if (PureConstructor::supports(new ReflectionClass('PureMultiplicationFixture\\'.$name))) {
            throw new RuntimeException('Unproven initializer or observable constructor entered the pure backend: '.$name);
        }
    }
    $constant = (new ReflectionClass(ConstantParameter::class))->getConstructor()->getParameters()[0];
    if (PureConstructor::omittedDefault($constant) || $autoload !== [] || isset($GLOBALS['synthetic-constructor-ran'])) {
        throw new RuntimeException('Pure default proof evaluated a cold constant or constructor.');
    }
    echo "PASS: bounded nonnegative integer multiplication, parameter/field/array defaults, overflow/depth rejection and cold/observable fallbacks.\n";
} finally {
    Filesystem::remove($root);
}
