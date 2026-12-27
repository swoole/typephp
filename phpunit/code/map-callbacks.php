<?php
declare(strict_types=1);

function projectRows(array $rows): array
{
    $a = array_map(static fn(array $r): int => $r['id'], $rows);
    $b = array_map(fn($r) => trim($r['info']['name'] ?? 'none'), $rows);
    $c = array_map(fn($r) => $r['qty'] * $r['price'], $rows);
    $d = array_map(fn($r) => strlen($r['name']), $rows);
    return [$a, $b, $c, $d];
}

function dynamicMaps(array $rows, string $key, mixed $scale): array
{
    $a = array_map(fn($r) => $r[$key], $rows);
    $b = array_map(fn($r) => $r['qty'] * $scale, $rows);
    $c = array_map(fn($r) => trim($r['name'], '-'), $rows);
    $d = array_map(fn($r, $s) => $r['price'] + $s['price'], $rows, $rows);
    $e = array_map(fn($r): array => $r['info'], $rows);
    $f = array_map(fn($r) => $r['name'], array_reverse($rows));
    return [$a, $b, $c, $d, $e, $f];
}
