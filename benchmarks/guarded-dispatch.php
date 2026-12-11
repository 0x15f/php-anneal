<?php

declare(strict_types=1);

ini_set('opcache.file_update_protection', '0');
require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\GuardedCall;
use Anneal\Support\Filesystem;
use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;

final class GuardBenchmark
{
    public static bool $enabled = true;

    public static function allows(): bool
    {
        return self::$enabled;
    }

    public static function call($receiver, int $value): int
    {
        return $receiver->handle($value);
    }
}

$root = sys_get_temp_dir().'/anneal-guard-bench-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $source = "<?php\n";
    for ($i = 0; $i < 16; $i++) {
        $source .= 'class GuardType'.$i.' { public function handle(int $value): int { return $value; } }'."\n";
    }
    $printer = new Standard;
    $original = new Node\Expr\MethodCall(new Node\Expr\Variable('receiver'), 'handle', [new Node\Arg(new Node\Expr\Variable('value'))]);
    foreach ([3, 4, 8, 16] as $width) {
        $paths = [];
        $linear = '$receiver->handle($value)';
        for ($i = $width - 1; $i >= 0; $i--) {
            $class = 'GuardType'.$i;
            $linear = '(\\is_object($receiver ?? null) && $receiver::class === \\'.$class.'::class && \\GuardBenchmark::allows()'
                .' ? \\GuardBenchmark::call($receiver, $value) : '.$linear.')';
            $guard = new Node\Expr\StaticCall(new Node\Name\FullyQualified('GuardBenchmark'), 'allows');
            $guard->setAttribute('annealStableReceiverGuard', true);
            array_unshift($paths, ['class' => $class,
                'guard' => $guard,
                'call' => new Node\Expr\StaticCall(new Node\Name\FullyQualified('GuardBenchmark'), 'call', [
                    new Node\Arg(new Node\Expr\Variable('receiver')), new Node\Arg(new Node\Expr\Variable('value')),
                ])]);
        }
        $source .= 'function linear_'.$width.'($receiver, $value) { return '.$linear.'; }'."\n";
        $source .= 'function selected_'.$width.'($receiver, $value) { return '.$printer->prettyPrintExpr(GuardedCall::wrap($original, $paths)).'; }'."\n";
    }
    Filesystem::write($root.'/calls.php', $source);
    require $root.'/calls.php';
    $cases = [];
    foreach ([3, 4, 8, 16] as $width) {
        $receivers = [];
        for ($i = 0; $i < $width; $i++) {
            $class = 'GuardType'.$i;
            $receivers[] = new $class;
        }
        foreach (['linear', 'selected'] as $mode) {
            $function = $mode.'_'.$width;
            $first = $receivers[0];
            $last = $receivers[$width - 1];
            $cases[$mode.' '.$width.' first'] = static fn ($i) => $function($first, 31);
            $cases[$mode.' '.$width.' last'] = static fn ($i) => $function($last, 31);
            $cases[$mode.' '.$width.' rotating'] = static fn ($i) => $function($receivers[$i % $width], 31);
        }
    }
    foreach ($cases as $case) {
        for ($i = 0; $i < 512; $i++) {
            $case($i);
        }
    }
    $samples = [];
    for ($round = 0; $round < 9; $round++) {
        foreach ($round % 2 ? array_reverse($cases, true) : $cases as $name => $case) {
            $start = hrtime(true);
            for ($i = 0; $i < 20000; $i++) {
                $result = $case($i);
            }
            $samples[$name][] = (hrtime(true) - $start) / 20000;
            if ($result !== 31) {
                throw new RuntimeException('Guard benchmark result changed.');
            }
        }
    }
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    printf("PHP %s; OPcache %s; JIT %s; guard selection plus a trivial method, no Laravel IO; nine alternating rounds of 20,000 calls.\n", PHP_VERSION,
        ($status['opcache_enabled'] ?? false) ? 'on' : 'off', ($status['jit']['on'] ?? false) ? 'on' : 'off');
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%-25s median %.1f ns/call; range %.1f–%.1f\n", $name, $times[4], min($times), max($times));
    }
} finally {
    Filesystem::remove($root);
}
