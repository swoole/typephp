<?php

declare(strict_types=1);

function rowPairChecks(array $rows, array $mask): array
{
    $out = [];
    $sum = 0;
    foreach ($rows as $r) {
        $out[] = array_intersect_key($r['meta']['fields'], $mask);
        $out[] = array_diff_key($r['fields'] ?? [], $mask);
        $out[] = array_merge($r['a'], $r['b']);
        $out[] = array_replace($r['a'], $r['b']);
        $sum += count(array_intersect_key($r['fields'], $mask));
        $sum += count(array_merge($r['a'], $r['b']));
        $sum += array_diff_key($r['fields'], $mask)['x'] ?? 0;
        $sum += (int)isset(array_replace($r['a'], $r['b'])[1]);
    }
    return [$out, $sum];
}

function otherRowPairs(array $rows, array $mask, string $field): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_diff_key($r['a'], $r['b'], $mask);
        $out[] = array_diff_key($r[$field], $mask);
        $out[] = array_intersect_key($r['a'] ?? [1], $mask);
        $out[] = array_diff_key($r['a'], $mask)[$field] ?? 0;
    }
    return $out;
}
