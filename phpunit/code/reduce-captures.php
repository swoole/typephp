<?php
declare(strict_types=1);

function reduceSnapshots(array $rows, int $row, int $total, string $source): array
{
    $a = array_reduce($rows, fn($sum, $r) => $sum + ($r['qty'] ?? $row) * $total, 0);
    $b = array_reduce($rows, static function ($sum, $r) use ($row, $source) {
        return $sum + (str_starts_with($r['name'], $source) ? $row * $r['n'] : 0);
    }, 0);
    $c = array_reduce($rows, fn($sum, $r) => $sum + ($r['n'] > $total ? $r['n'] - $total : 0), 0);
    return [$a, $b, $c];
}

function ordinaryReductions(array $rows, int $sum, mixed $state, int $unused): array
{
    $a = array_reduce($rows, fn($sum, $r) => $r['n'] > $sum ? $sum + $r['n'] : $sum, 0);
    $b = array_reduce($rows, function ($s, $r) use (&$state) { return $s + $r['n'] * $state; }, 0);
    $c = array_reduce($rows, function ($s, $r) use ($unused) { return $s + $r['n']; }, 0);
    $d = array_reduce($rows, fn($s, $r) => $s + $r['n'] * $state, 0);
    $e = array_reduce($rows, fn($sum, $r) => $sum + ($r['n'] ?? $sum), 0);
    return [$a, $b, $c, $d, $e];
}
