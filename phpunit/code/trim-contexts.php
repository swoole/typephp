<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace {
    function trimSize(string $s): int
    {
        return strlen(trim($s));
    }
    function leftSize(string $s): int
    {
        return strlen(ltrim($s));
    }
    function rightSize(string $s): int
    {
        return strlen(rtrim($s));
    }
    function lowerTrim(string $s): string
    {
        return strtolower(trim($s));
    }
    function upperTrim(string $s): string
    {
        return strtoupper(trim($s));
    }
    function lowerLeft(string $s): string
    {
        return strtolower(ltrim($s));
    }
    function upperLeft(string $s): string
    {
        return strtoupper(ltrim($s));
    }
    function lowerRight(string $s): string
    {
        return strtolower(rtrim($s));
    }
    function upperRight(string $s): string
    {
        return strtoupper(rtrim($s));
    }
    function trimSource(): string
    {
        return ' AbC ';
    }
    function temporaryTrim(): string
    {
        return strtolower(trim(trimSource()));
    }
    function mixedTrim(mixed $s): string
    {
        return strtolower(trim($s));
    }
    function maskedTrim(string $s): string
    {
        return strtolower(trim($s, '[]'));
    }
    function rangeTrim(string $s): int
    {
        return strlen(trim($s, '0..9'));
    }
    function emptyMaskTrim(string $s): string
    {
        return strtoupper(trim($s, ''));
    }
    function twoMaskTrims(string $s): string
    {
        return strtolower(trim($s, '[]')) . strtolower(trim($s, '[]'));
    }
    function dynamicMaskTrim(string $s, string $mask): string
    {
        return strtolower(trim($s, $mask));
    }
    function invalidMaskTrim(string $s): string
    {
        return strtolower(trim($s, 'z..a'));
    }
    function namedTrim(string $s): int
    {
        return strlen(trim(string: $s));
    }
    function ordinaryLower(string $s): string
    {
        return strtolower($s);
    }
    function ordinaryLength(string $s): int
    {
        return strlen($s);
    }
    function ordinaryTrim(string $s): string
    {
        return trim($s);
    }
}

namespace TrimImported {
    use function strlen as sizeOfString;
    use function strtolower as lower;
    use function trim as clean;

    function size(string $s): int
    {
        return sizeOfString(clean($s));
    }
    function normalize(string $s): string
    {
        return lower(clean($s));
    }
}

namespace TrimShadow {
    function trim(string $s): string
    {
        return 'SHADOW';
    }
    function size(string $s): int
    {
        return \strlen(trim($s));
    }
    function normalize(string $s): string
    {
        return \strtolower(trim($s));
    }
}
