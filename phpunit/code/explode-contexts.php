<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace {
    function countSplit(string $s, string $sep): int
    {
        return count(explode($sep, $s));
    }
    function countLimited(string $s, string $sep, int $limit): int
    {
        return count(explode($sep, $s, $limit));
    }
    function countMixed(mixed $s): int
    {
        return count(explode('/', $s));
    }
    function countRecursive(string $s): int
    {
        return count(explode('/', $s), COUNT_RECURSIVE);
    }
    function countNamed(string $s): int
    {
        return count(explode(separator: '/', string: $s));
    }
    function joinSplit(string $s, string $sep, string $glue): string
    {
        return implode($glue, explode($sep, $s));
    }
    function aliasSplit(string $s): string
    {
        return join(',', explode('/', $s));
    }
    function joinLimited(string $s): string
    {
        return implode(',', explode('/', $s, 2));
    }
    function joinMixed(string $s, mixed $glue): string
    {
        return implode($glue, explode('/', $s));
    }
    function joinNamed(string $s): string
    {
        return implode(separator: ',', array: explode('/', $s));
    }
    function innerEffect(string &$glue): string
    {
        $glue = 'changed';
        return '/';
    }
    function joinLateGlue(string $s, string $glue): string
    {
        return implode($glue, explode(innerEffect($glue), $s));
    }
    function joinLiteralEffect(string $s, string $glue): string
    {
        return implode(',', explode(innerEffect($glue), $s));
    }
    function ordinaryJoin(array $a): string
    {
        return join($a);
    }
}

namespace SplitImported {
    use function count as total;
    use function explode as split;
    use function implode as concat;

    function size(string $s): int
    {
        return total(split('/', $s));
    }
    function replace(string $s): string
    {
        return concat(',', split('/', $s));
    }
}

namespace SplitShadow {
    function explode(string $separator, string $string): array
    {
        return ['shadow'];
    }
    function size(string $s): int
    {
        return \count(explode('/', $s));
    }
    function replace(string $s): string
    {
        return \implode(',', explode('/', $s));
    }
}
