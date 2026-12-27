<?php
declare(strict_types=1);

function scalarMaps(array $values): array
{
    $a = array_map(static fn(string $s): string => trim($s), $values);
    $b = array_map(static fn(int $v): int => 2 * $v + 1, $values);
    $c = array_map(fn($v) => strlen($v), $values);
    $d = array_map(fn(mixed $v) => $v, $values);
    return [$a, $b, $c, $d];
}

function dynamicMaps(array $values, mixed $offset): array
{
    $a = array_map(fn($v) => $v + $offset, $values);
    $b = array_map(fn($v) => trim($v, 'x'), $values);
    $c = array_map(fn($v) => $v++, $values);
    $d = array_map(fn($v) => trim(strrev($v)), $values);
    return [$a, $b, $c, $d];
}
