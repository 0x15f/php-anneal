<?php

declare(strict_types=1);

namespace Anneal\Profiling;

/** Synchronous build/development profiling; never serialize argument values. */
final class Session
{
    private static bool $enabled = false;

    private static array $stack = [];

    private static array $metrics = [];

    public static function start(): void
    {
        self::$stack = [];
        self::$metrics = [];
        self::$enabled = true;
    }

    public static function enabled(): bool
    {
        return self::$enabled;
    }

    public static function enter(string $abstract): void
    {
        self::$stack[] = ['abstract' => $abstract, 'start' => hrtime(true), 'children' => 0];
    }

    public static function leave(bool $failed): void
    {
        $frame = array_pop(self::$stack);
        $elapsed = hrtime(true) - $frame['start'];
        if (self::$stack !== []) {
            self::$stack[array_key_last(self::$stack)]['children'] += $elapsed;
        }
        $entry = self::$metrics[$frame['abstract']] ?? ['calls' => 0, 'failed' => 0, 'inclusive_ns' => 0, 'exclusive_ns' => 0];
        $entry['calls']++;
        $entry['failed'] += (int) $failed;
        $entry['inclusive_ns'] += $elapsed;
        $entry['exclusive_ns'] += max(0, $elapsed - $frame['children']);
        self::$metrics[$frame['abstract']] = $entry;
    }

    public static function stop(): array
    {
        self::$enabled = false;
        if (self::$stack !== []) {
            throw new \RuntimeException('Profiling stopped while resolutions are still active.');
        }
        $metrics = self::$metrics;
        uasort($metrics, static fn ($a, $b) => $b['exclusive_ns'] <=> $a['exclusive_ns']);

        return $metrics;
    }
}
