<?php

declare(strict_types=1);

namespace Anneal;

final class BuildContext
{
    private static array $modes = [];

    public static function enter(string $mode = 'compile'): void
    {
        if (! in_array($mode, ['compile', 'profile'], true)) {
            throw new \InvalidArgumentException('Unknown build context.');
        }
        self::$modes[] = $mode;
    }

    public static function leave(): void
    {
        array_pop(self::$modes);
    }

    public static function mode(): ?string
    {
        return self::$modes[array_key_last(self::$modes)] ?? null;
    }

    public static function run(callable $callback, ?string $mode = null): mixed
    {
        self::enter($mode ?? self::mode() ?? 'compile');
        try {
            return $callback();
        } finally {
            self::leave();
        }
    }
}
