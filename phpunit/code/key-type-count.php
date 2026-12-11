<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace {
    class KeyCountStore { public array $rows = ['a'=>1, 0=>2]; }
    function keyCountString(array $a): int { return count(array_filter(array_keys($a), 'is_string')); }
    function keyCountInt(array $a): int { return count(array_filter(array_keys($a), '\IS_INT')); }
    function keyCountNone(array $a): int { return count(array_filter(array_keys($a), 'is_null')); }
    function keyCountMethod(array $a): int { return $a->keys()->filter('is_string')->count(); }
    function keyCountNamed(array $a): int { return count(value: array_filter(array_keys(array: $a), 'is_string')); }
    function keyCountMake(): array { return ['a'=>0, 1=>1]; }
    function keyCountProduced(): int { return count(array_filter(array_keys(keyCountMake()), 'is_string')); }
    function keyCountProperty(KeyCountStore $s): int { return count(array_filter(array_keys($s->rows), 'is_string')); }
    function keyCountDynamic(array $a, callable $predicate): int { return count(array_filter(array_keys($a), $predicate)); }
    function keyCountFilteredKeys(array $a): int { return count(array_filter(array_keys($a, 0, true), 'is_string')); }
    function keyCountKeyMode(array $a): int { return count(array_filter(array_keys($a), 'is_string', ARRAY_FILTER_USE_KEY)); }
    function keyCountRecursive(array $a): int { return count(array_filter(array_keys($a), 'is_string'), COUNT_RECURSIVE); }
    function keyCountCallbackAlias(array $a): int { return count(array_filter(array_keys($a), 'is_integer')); }
    function keyCountMixed(mixed $a): int { return count(array_filter(array_keys($a), 'is_string')); }
}
namespace KeyCountImport {
    use function array_keys as keysOf;
    use function array_filter as cleanRows;
    use function count as length;
    function imported(array $a): int { return length(cleanRows(\array_keys($a), 'is_string')); }
    function keyAlias(array $a): int { return length(cleanRows(keysOf($a), 'is_string')); }
}
namespace KeyCountShadow {
    function array_keys(array $a): array { return ['shadow']; }
    function shadow(array $a): int { return \count(\array_filter(array_keys($a), 'is_string')); }
}
namespace KeyCountAmbient {
    function ambient(array $a): int { return \count(\array_filter(array_keys($a), 'is_string')); }
}
