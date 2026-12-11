<?php

declare(strict_types=1);

namespace Anneal\Profiling;

use LogicException;
use RuntimeException;

/** Synchronous development profiling; retain only requested symbols, counts and timings. */
final class Session
{
    private static bool $enabled = false;

    private static array $stack = [];

    private static array $metrics = [];

    private static ?string $root = null;

    private static int|float $started = 0;

    private static array $report = ['resolutions' => [], 'calls' => [], 'duration_ns' => 0];

    public static function start(?string $root = null): void
    {
        if (self::$enabled) {
            throw new LogicException('A profiling session is already active.');
        }
        self::$stack = [];
        self::$metrics = ['resolution' => [], 'call' => []];
        self::$root = $root === null ? null : rtrim($root, '/');
        self::$started = hrtime(true);
        self::$enabled = true;
    }

    public static function enabled(): bool
    {
        return self::$enabled;
    }

    public static function enter(string $abstract): void
    {
        self::push('resolution', $abstract);
    }

    public static function enterCall(mixed $callback, mixed $defaultMethod = null): void
    {
        self::push('call', CallbackName::of($callback, $defaultMethod, self::$root));
    }

    private static function push(string $kind, string $symbol): void
    {
        if (! self::$enabled) {
            throw new LogicException('Profiling requires an active session.');
        }
        self::$stack[] = ['kind' => $kind, 'symbol' => $symbol, 'start' => hrtime(true), 'children' => 0];
    }

    public static function leave(bool $failed): void
    {
        $frame = array_pop(self::$stack);
        if ($frame === null) {
            throw new LogicException('No profiling operation is active.');
        }
        $elapsed = hrtime(true) - $frame['start'];
        if (self::$stack !== []) {
            self::$stack[array_key_last(self::$stack)]['children'] += $elapsed;
        }
        $entry = self::$metrics[$frame['kind']][$frame['symbol']] ?? ['calls' => 0, 'failed' => 0, 'inclusive_ns' => 0, 'exclusive_ns' => 0];
        $entry['calls']++;
        $entry['failed'] += (int) $failed;
        $entry['inclusive_ns'] += $elapsed;
        $entry['exclusive_ns'] += max(0, $elapsed - $frame['children']);
        self::$metrics[$frame['kind']][$frame['symbol']] = $entry;
    }

    /** Compatibility API: resolution metrics only. */
    public static function stop(): array
    {
        return self::stopReport()['resolutions'];
    }

    /** Cross-category child time is subtracted once, including calls made during resolution. */
    public static function stopReport(): array
    {
        if (self::$stack !== []) {
            throw new RuntimeException('Profiling stopped while operations are still active.');
        }
        if (! self::$enabled) {
            return self::$report;
        }
        $duration = hrtime(true) - self::$started;
        self::$enabled = false;

        return self::$report = [
            'resolutions' => self::rank(self::$metrics['resolution']),
            'calls' => self::rank(self::$metrics['call']),
            'duration_ns' => $duration,
        ];
    }

    private static function rank(array $metrics): array
    {
        uasort($metrics, static fn ($a, $b) => $b['exclusive_ns'] <=> $a['exclusive_ns']);

        return $metrics;
    }
}
