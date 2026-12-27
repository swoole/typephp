<?php
declare(strict_types=1);

function reduceSafe(array $rows, int $initial): array
{
    $a = array_reduce($rows, static fn(int $s, array $r): int => $s + $r['qty'] * $r['price'], $initial);
    $b = array_reduce($rows, fn($s, $r) => $r['active'] ? $s - $r['meta']['fee'] : $s, 100);
    $c = array_reduce($rows, fn($s, $r) => $s + ($r['extra'] ?? 0), 0);
    $d = array_reduce($rows, fn($s, $r) => max($s, $r['price']), 0);
    return [$a, $b, $c, $d];
}

function reduceDynamic(array $rows, mixed $scale, string $key): array
{
    $a = array_reduce($rows, fn($s, $r) => $s + $r['qty'] * $scale, 0);
    $b = array_reduce($rows, fn($s, $r) => $s + $r[$key], 0);
    $c = array_reduce($rows, fn($s, $r) => $s + $r['price']);
    $d = array_reduce($rows, fn($s, $r) => $s + $r['price'], 0.5);
    $e = array_reduce($rows, fn($s, $r) => $s + abs($r['price']), 0);
    $f = array_reduce($rows, fn($s, $r) => $s + $r['price']++, 0);
    return [$a, $b, $c, $d, $e, $f];
}
