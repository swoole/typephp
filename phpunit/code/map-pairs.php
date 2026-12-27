<?php
declare(strict_types=1);

function pairProjections(array $left, array $right, int $b, int $peer): array
{
    $sum = array_map(fn($a, $b) => $a + $b + $peer, $left, $right);
    $text = array_map(fn($a, $b) => $b['name'] . '/' . $a['id'], $left, $right);
    $row = array_map(fn($a, $b) => ['name' => $a['name'], 'qty' => $b['qty'] ?? 0], $left, $right);
    $low = array_map(static fn(int $a, int $b): int => min($a, $b), $left, $right);
    $test = array_map(fn($a, $b) => str_contains($b, '.') ? $b : $a, $left, $right);
    return [$sum, $text, $row, $low, $test, $b];
}

function ordinaryPairs(array $left, array $right): array
{
    $a = array_map(fn($x, $y) => $x[$y], $left, $right);
    $b = array_map(fn($x, $y) => $x + $y++, $left, $right);
    $c = array_map(fn($x, $y, $z) => [$x, $z, $y], $left, $right, $left);
    $d = array_map(fn($x, $y) => $x + $y, $left, array_values($right));
    return [$a, $b, $c, $d];
}
