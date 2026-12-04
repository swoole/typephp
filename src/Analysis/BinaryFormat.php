<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Analysis;

/** Compile literal binary formats into operations; never execute user code. */
final class BinaryFormat
{
    public const NUMERIC = 'cCsSiIlLnNvVqQJPfgGdeE';
    public const TEXT = 'aAZhH';
    // Bound generated source growth, independently of data values or workloads.
    public const MAX_FIELDS = 256;

    public static function width(string $code): int
    {
        return match ($code) {
            'c', 'C' => 1,
            's', 'S', 'n', 'v' => 2,
            'i', 'I', 'l', 'L', 'N', 'V', 'f', 'g', 'G' => 4,
            'q', 'Q', 'J', 'P', 'd', 'e', 'E' => 8,
            default => 0,
        };
    }

    /** @return list<array{code:string,count:int,arg:int}>|null */
    public static function pack(string $format, int $arguments): ?array
    {
        $ops = [];
        $argument = 0;
        for ($i = 0; $i < strlen($format);) {
            $code = $format[$i++];
            if (!str_contains(self::NUMERIC . self::TEXT . 'xX@', $code)) {
                return null;
            }
            $count = self::count($format, $i);
            if ($count === null || ($count < 0 && str_contains('xX@', $code))) {
                return null;
            }
            $numeric = str_contains(self::NUMERIC, $code);
            if ($numeric && $count < 0) {
                $count = $arguments - $argument;
            }
            $used = $numeric ? $count : (str_contains(self::TEXT, $code) ? 1 : 0);
            if ($used > $arguments - $argument) {
                return null;
            }
            $ops[] = ['code' => $code, 'count' => $count, 'arg' => $argument];
            $argument += $used;
            if (count($ops) > self::MAX_FIELDS || $argument > self::MAX_FIELDS) {
                return null;
            }
        }
        // Preserve native unused-argument warnings and malformed-arity errors.
        return $argument === $arguments ? $ops : null;
    }

    /** @return list<array{code:string,count:int,name:string}>|null */
    public static function unpack(string $format): ?array
    {
        $ops = [];
        $expanded = 0;
        for ($i = 0; $i < strlen($format);) {
            $code = $format[$i++];
            if (!str_contains(self::NUMERIC . self::TEXT . 'xX@', $code)) {
                return null;
            }
            $count = self::count($format, $i);
            if ($count === null || ($count < 0 && str_contains('X@', $code))
                || (str_contains('hH', $code) && $count === 2147483647)) {
                return null;
            }
            $start = $i;
            while ($i < strlen($format) && $format[$i] !== '/') {
                $i++;
            }
            $name = substr($format, $start, min(200, $i - $start));
            $i++;
            $expanded += str_contains(self::NUMERIC, $code) ? max(0, $count) : 1;
            if ($expanded > self::MAX_FIELDS || count($ops) >= self::MAX_FIELDS) {
                return null;
            }
            $ops[] = ['code' => $code, 'count' => $count, 'name' => $name];
        }
        return $ops;
    }

    /** Maximum cursor/read boundary for validated fixed unpack operations. */
    public static function unpackReadExtent(array $ops): ?int
    {
        $position = 0;
        $extent = 0;
        foreach ($ops as $op) {
            $count = $op['count'];
            $code = $op['code'];
            if ($count < 0) {
                return null;
            }
            if ($code === 'X') {
                $position = max(0, $position - $count);
            } elseif ($code === '@') {
                // PHP unpack treats @0 as a no-op, unlike a positive seek.
                if ($count > 0) {
                    $position = $count;
                }
            } else {
                $position += str_contains(self::NUMERIC, $code) ? self::width($code) * $count
                    : (str_contains('hH', $code) ? intdiv($count + 1, 2) : $count);
            }
            $extent = max($extent, $position);
        }
        return $extent;
    }

    private static function count(string $format, int &$position): ?int
    {
        if ($position < strlen($format) && $format[$position] === '*') {
            $position++;
            return -1;
        }
        $count = 0;
        $digits = false;
        while ($position < strlen($format) && $format[$position] >= '0' && $format[$position] <= '9') {
            $digits = true;
            $count = $count * 10 + (ord($format[$position++]) - 48);
            if ($count > 2147483647) {
                return null;
            }
        }
        return $digits ? $count : 1;
    }
}
