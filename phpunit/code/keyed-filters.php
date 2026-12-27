<?php
declare(strict_types=1);

function keyedPredicates(array $rows, array $values, string $prefix, int $k): array
{
    $a = array_filter($rows, fn(string $k) => str_starts_with($k, $prefix), ARRAY_FILTER_USE_KEY);
    $b = array_filter($rows, fn($k) => in_array($k, ['a', 'b', 3], true), \ARRAY_FILTER_USE_KEY);
    $c = array_filter($rows, fn($r, $k) => is_string($k) && $r['enabled'], ARRAY_FILTER_USE_BOTH);
    $d = array_filter($values, fn(int $v, int $k) => $v > 0 && $k < 5, ARRAY_FILTER_USE_BOTH);
    return [$a, $b, $c, $d, $k];
}

function ordinaryFilters(array $rows, int $mode): array
{
    $a = array_filter($rows, fn($k) => is_string($k), $mode);
    $b = array_filter($rows, fn($k) => in_array($k, [0, 'a']), ARRAY_FILTER_USE_KEY);
    $c = array_filter($rows, fn($r, $k) => $r[$k], ARRAY_FILTER_USE_BOTH);
    $d = array_filter($rows, fn($r, $k) => $k++ > 0, ARRAY_FILTER_USE_BOTH);
    return [$a, $b, $c, $d];
}
