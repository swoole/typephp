<?php

declare(strict_types=1);

function transformChecks(array $rows): array
{
    $a = array_map(fn(array $r): array => array_keys($r['fields']), $rows);
    $b = array_map(fn($r) => array_reverse($r['items']), $rows);
    $c = array_map(fn($r) => array_values($r['fields'] ?? []), $rows);
    $d = array_filter($rows, fn($r) => count(array_keys($r['fields'], 1, true)) > 0);
    $e = array_reduce($rows, fn($s, $r) => $s + (array_reverse($r['items'])[0] ?? 0), 0);
    $f = array_map(fn($r) => array_keys($r['fields'], null, true), $rows);
    return [$a, $b, $c, $d, $e, $f];
}

function otherTransforms(array $rows, bool $keep): array
{
    $a = array_map(fn($r) => array_reverse($r['items'], $keep), $rows);
    $b = array_map(fn($r) => array_keys($r['items'], 1), $rows);
    $c = array_filter($rows, fn($r) => count(array_keys($r['items'], 1, false)) > 0);
    $d = array_map(fn($r) => array_values($r['items'] ?? [2]), $rows);
    return [$a, $b, $c, $d];
}
