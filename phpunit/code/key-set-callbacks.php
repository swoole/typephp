<?php

declare(strict_types=1);

function keySetChecks(array $rows, array $mask): array
{
    $a = array_map(fn(array $r): array => array_intersect_key($r['a'], $r['b']), $rows);
    $b = array_map(fn($r) => array_diff_key($r['a'] ?? [], $r['b']), $rows);
    $c = array_map(static function ($r) use ($mask) { return array_intersect_key($r, $mask); }, $rows);
    $d = array_filter($rows, fn($r) => count(array_diff_key($r['a'], $mask)) > 2);
    $e = array_reduce($rows, fn($s, $r) => $s + (array_intersect_key($r['a'], $mask)[1] ?? 0), 0);
    $f = array_filter($rows, fn($r) => isset(array_diff_key($r['a'], $r['b'])['x']));
    return [$a, $b, $c, $d, $e, $f];
}

function otherKeySets(array $rows, array $mask): array
{
    $a = array_map(fn($r) => array_intersect_key($r['a'], $r['b'], $r['c']), $rows);
    $b = array_map(static function ($r) use (&$mask) { return array_diff_key($r, $mask); }, $rows);
    $c = array_filter($rows, fn($r) => isset(array_intersect_key($r['a'], $r['b'])[$r['key']]));
    $d = array_map(fn($r) => array_diff_key($r['a'] ?? [2], $r['b']), $rows);
    return [$a, $b, $c, $d];
}
