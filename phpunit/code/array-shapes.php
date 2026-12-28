<?php
declare(strict_types=1);

function shapedRows(array $rows, array $keys): array
{
    $a = array_map(fn($r) => array_chunk($r['items'], 2, true), $rows);
    $b = array_map(fn($r) => array_pad($r['items'] ?? [], -3, 'x'), $rows);
    $c = array_map(fn($r) => array_combine($keys, $r['values']), $rows);
    $d = array_map(fn($r) => count(array_chunk($r, 4)), $rows);
    $e = array_filter($rows, fn($r) => count(array_pad($r, 4, -1)) > 4);
    $f = array_any($rows, fn($r, $k) => count(array_combine($r['keys'], $r['values'])) === 1);
    return [$a, $b, $c, $d, $e, $f];
}

function ordinaryShapes(array $rows, int $n): array
{
    $a = array_map(fn($r) => count(array_chunk($r, 0)), $rows);
    $b = array_map(fn($r) => array_chunk($r, $n), $rows);
    $c = array_map(fn($r) => count(array_pad($r, 3, strlen($r['x']))), $rows);
    $d = array_map(fn($r) => array_combine(array_keys($r), $r), $rows);
    return [$a, $b, $c, $d];
}
