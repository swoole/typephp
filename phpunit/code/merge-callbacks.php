<?php

declare(strict_types=1);

function mergeChecks(array $rows): array
{
    $a = array_map(fn(array $r): array => array_merge($r['a'], $r['b']), $rows);
    $b = array_map(fn($r) => array_replace($r['a'], $r['b'] ?? []), $rows);
    $c = array_map(fn($r) => [...$r['a'], ...$r['b']], $rows);
    $d = array_filter($rows, fn($r) => count(array_replace($r['a'], $r['b'])) > 2);
    $e = array_reduce($rows, fn($s, $r) => $s + ([...$r['a'], ...$r['b']][1] ?? 0), 0);
    $f = array_filter($rows, fn($r) => isset(array_merge($r['a'], $r['b'])['x']));
    return [$a, $b, $c, $d, $e, $f];
}

function otherMerges(array $rows): array
{
    $a = array_map(fn($r) => array_merge($r['a'], $r['b'], $r['c']), $rows);
    $b = array_map(fn($r) => [...$r['a'], 5, ...$r['b']], $rows);
    $c = array_filter($rows, fn($r) => isset(array_replace($r['a'], $r['b'])[$r['key']]));
    $d = array_map(fn($r) => array_merge($r['a'] ?? [2], $r['b']), $rows);
    return [$a, $b, $c, $d];
}
