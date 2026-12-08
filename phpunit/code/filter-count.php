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
    function countDynamicRows(array $a, ?callable $c): int { return count(array_filter($a, $c)); }
    function countFilterMode(array $a): int { return count(array_filter($a, null, ARRAY_FILTER_USE_KEY)); }
}
namespace CountFilterImport {
    use function array_filter as clean;
    use function count as length;
    function rows(array $a): int { return length(clean($a)); }
}
namespace CountFilterShadow {
    function array_filter(array $a): array { return $a; }
    function rows(array $a): int { return \count(array_filter($a)); }
}
namespace CountFilterAmbient {
    function rows(array $a): int { return \count(array_filter($a)); }
}
namespace CountFilterCountShadow {
    function count(array $a): int { return 99; }
    function rows(array $a): int { return count(\array_filter($a)); }
}
