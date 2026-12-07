<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace {
    function filteredValues(array $a): array
    {
        return array_values(array_filter($a));
    }
    function nullFilteredValues(array $a): array
    {
        return array_values(array_filter($a, null));
    }
    function filteredSource(array $a): array
    {
        return $a;
    }
    function temporaryFilteredValues(array $a): array
    {
        return array_values(array_filter(filteredSource($a)));
    }
    function callbackFilteredValues(array $a): array
    {
        return array_values(array_filter($a, 'is_int'));
    }
    function modeFilteredValues(array $a): array
    {
        return array_values(array_filter($a, null, ARRAY_FILTER_USE_KEY));
    }
    function mixedFilteredValues(mixed $a): array
    {
        return array_values(array_filter($a));
    }
    function namedFilteredValues(array $a): array
    {
        return array_values(array_filter(array: $a));
    }
    function namedOuterValues(array $a): array
    {
        return array_values(array: array_filter($a));
    }
    function ordinaryValues(array $a): array
    {
        return array_values($a);
    }
}

namespace FilterValuesImported {
    use function array_filter as keep;
    use function array_values as reindex;

    function compacted(array $a): array
    {
        return reindex(keep($a));
    }
}

namespace FilterValuesShadow {
    function array_filter(array $a): array
    {
        return $a;
    }
    function compacted(array $a): array
    {
        return \array_values(array_filter($a));
    }
}
