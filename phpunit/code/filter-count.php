<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace {
    class CountFilterStore { public array $rows = [0, 1, 2]; }
    function countFilteredRows(array $a): int { return count(array_filter($a)); }
    function countNullRows(array $a): int { return count(array_filter($a, null)); }
    function countMethodRows(array $a): int { return $a->filter()->count(); }
    function countGeneratedRows(): int { return count(array_filter(makeCountRows())); }
    function makeCountRows(): array { return [0, 1, 2]; }
    function countPropertyRows(CountFilterStore $s): int { return count(array_filter($s->rows)); }
    function countUnpackedRows(array $a): int { return count(...array_filter($a)); }
    function countExplicitMode(array $a): int { return count(array_filter($a), COUNT_RECURSIVE); }
    function countCallbackRows(array $a): int { return count(array_filter($a, 'is_int')); }
    function countStringRows(array $a): int { return count(array_filter($a, 'is_string')); }
    function countArrayRows(array $a): int { return count(array_filter($a, 'is_array')); }
    function countNullPredicateRows(array $a): int { return count(array_filter($a, 'is_null')); }
    function countKeyPredicateRows(array $a): int { return count(array_filter(array_keys($a), 'is_string')); }
    function stringPredicateValues(array $a): array { return array_values(array_filter($a, 'is_string')); }
    function countFloatRows(array $a): int { return count(array_filter($a, 'IS_FLOAT')); }
    function countBoolRows(array $a): int { return count(array_filter($a, '\is_bool')); }
    function countPredicateMethod(array $a): int { return $a->filter('is_int')->count(); }
    function countPredicateNamed(array $a): int { return count(value: array_filter(callback: 'is_int', array: $a)); }
    function countPredicateGenerated(): int { return count(array_filter(makeCountRows(), 'is_int')); }
    function countPredicateProperty(CountFilterStore $s): int { return count(array_filter($s->rows, 'is_int')); }
    function countPredicateAlias(array $a): int { return count(array_filter($a, 'is_integer')); }
    function countPredicateInvalid(array $a): int { return count(array_filter($a, '\\\\is_int')); }
    function countPredicateKeyMode(array $a): int { return count(array_filter($a, 'is_int', ARRAY_FILTER_USE_KEY)); }
    function countPredicateUnpacked(array $a): int { return count(...array_filter($a, 'is_int')); }
    function countPredicateRecursive(array $a): int { return count(array_filter($a, 'is_int'), COUNT_RECURSIVE); }
    function countPredicateCustom(array $a): int { return count(array_filter($a, 'CountPredicateCustom\is_int')); }
    function countDynamicRows(array $a, ?callable $c): int { return count(array_filter($a, $c)); }
    function countFilterMode(array $a): int { return count(array_filter($a, null, ARRAY_FILTER_USE_KEY)); }
}
namespace CountFilterImport {
    use function array_filter as clean;
    use function count as length;
    function rows(array $a): int { return length(clean($a)); }
    function typed(array $a): int { return length(clean($a, 'is_int')); }
}
namespace CountFilterShadow {
    function array_filter(array $a, mixed $callback = null): array { return $a; }
    function rows(array $a): int { return \count(array_filter($a)); }
    function typed(array $a): int { return \count(array_filter($a, 'is_int')); }
}
namespace CountFilterAmbient {
    function rows(array $a): int { return \count(array_filter($a)); }
    function typed(array $a): int { return \count(array_filter($a, 'is_int')); }
}
namespace CountFilterCountShadow {
    function count(array $a): int { return 99; }
    function rows(array $a): int { return count(\array_filter($a)); }
}

namespace CountPredicateCustom { function is_int(mixed $v): bool { return false; } }
