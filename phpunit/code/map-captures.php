<?php
declare(strict_types=1);

function capturedMaps(array $rows, int $row, string $source, int $key): array
{
    $a = array_map(fn($r) => $r['qty'] * $row, $rows);
    $b = array_map(fn($v) => $v + $key, $rows);
    $c = array_map(fn($r) => min($row, max($key, $r['qty'] * $row)), $rows);
    $d = array_map(fn($r) => "{$source}{$r['id']}:{$key}", $rows);
    $e = array_map(fn($r) => ['name' => $source . trim($r['name']), 'price' => $r['price'] - $key], $rows);
    return [$a, $b, $c, $d, $e];
}

function ordinaryMaps(array $rows, int $key, string $v, mixed $suffix, int $index): array
{
    $a = array_map(fn($r) => $r['name'] . $suffix, $rows);
    $b = array_map(fn($r) => $r['qty'] * $key++, $rows);
    $c = array_map(fn($r) => $r[$key] + $key, $rows);
    $d = array_map(fn($v) => $v . $index, $rows);
    $e = array_map(function ($r) use (&$key) { return $r['qty'] + $key; }, $rows);
    return [$a, $b, $c, $d, $e];
}
