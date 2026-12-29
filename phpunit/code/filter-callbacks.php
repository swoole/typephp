<?php
declare(strict_types=1);

function filterItems(array $rows): array
{
    $a = array_filter($rows, static fn(array $r): bool => $r['active']);
    $b = array_values(array_filter($rows, fn($r) => isset($r['name']) && $r['name'] !== ''));
    $c = count(array_filter($rows, fn($r) => $r['meta']['rank'] > 2 || !empty($r['tag'])));
    return [$a, $b, $c];
}

function dynamicFilters(array $rows, string $key, bool $active): array
{
    $a = array_filter($rows, fn($r) => $r[$key]);
    $b = array_filter($rows, fn($r) => $r['active'] === $active);
    $c = array_filter($rows, fn($r) => trim($r['name']));
    $d = array_filter($rows, fn($r) => $r['active'], ARRAY_FILTER_USE_KEY);
    $e = array_filter($rows, fn($r): string => $r['name']);
    $f = array_filter($rows, fn(object $r) => $r['active']);
    return [$a, $b, $c, $d, $e, $f];
}

function collectRows(array $rows, int $limit): array
{
    return [
        array_keys(array_filter($rows, static fn(array $r): bool => $r['rank'] > $limit)),
        array_column(array_filter($rows, static fn($r) => $r['active']), 'id'),
        array_sum(array_map(static fn(array $r): int => $r['rank'] * 2, $rows)),
        array_values(array_filter($rows, static fn(int $x): bool => $x > 0)),
    ];
}

function ordinaryConsumers(array $rows, callable $callback, string $column): array
{
    return [
        array_values(array_filter($rows, $callback)),
        array_keys(array_filter($rows, static fn($k) => is_string($k), ARRAY_FILTER_USE_KEY)),
        count(array_filter($rows, static fn($r) => $r['active']), COUNT_RECURSIVE),
        array_column(array_filter($rows, static fn($r) => $r['active']), $column),
        array_column(array_filter($rows, static fn($r) => $r['active']), 'id', 'key'),
        array_sum(array_map(static fn($a, $b) => $a + $b, $rows, $rows)),
        array_sum(array_map(static fn($r) => $callback($r), $rows)),
    ];
}
