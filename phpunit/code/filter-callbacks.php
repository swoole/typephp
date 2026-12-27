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
