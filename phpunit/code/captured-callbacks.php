<?php
declare(strict_types=1);

function capturedPredicates(array $rows, int $min, int $max, string $source): array
{
    $a = array_filter($rows, fn($r) => $r['n'] >= $min && $r['n'] < $max);
    $b = array_find($rows, fn($r, $k) => $r['id'] === $min);
    $c = array_find_key($rows, fn($r, $k) => $k !== $source && str_ends_with($r['name'], $source));
    $d = array_any($rows, fn($r, $k) => str_starts_with($r['name'], $source));
    $e = array_all($rows, fn($r, $k) => !str_contains($r['name'], $source));
    return [$a, $b, $c, $d, $e];
}

function unsafePredicates(array $rows, int $key, string $r, mixed $min): array
{
    $a = array_filter($rows, fn($r) => $r['n'] >= $min);
    $b = array_find($rows, fn($r, $key) => $r['id'] === $key);
    $c = array_find_key($rows, fn($r, $k) => $r['name'] === $r);
    $d = array_any($rows, fn($row, $k) => str_contains($row['name'], trim($r)));
    $e = array_all($rows, fn($row, $k) => $row['n'] > $key++);
    return [$a, $b, $c, $d, $e];
}
