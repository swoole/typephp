<?php
declare(strict_types=1);

function typedCallbacks(array $rows, array $values): array
{
    $a = array_filter($rows, static fn(array $r): bool => is_int($r['n']) || is_float($r['n']));
    $b = array_map(fn($r) => is_numeric($r['meta']['n'] ?? '0'), $rows);
    $c = array_map(fn($r) => is_string($r['name']) ? trim($r['name']) : '', $rows);
    $d = array_find_key($rows, fn($r, $k) => is_string($k) && is_array($r['tags']));
    $e = array_filter($values, fn($v) => is_scalar($v));
    $f = array_any($values, fn($v, $k) => !is_null($v));
    return [$a, $b, $c, $d, $e, $f];
}

function ordinaryTypeChecks(array $rows, string $key, mixed $default): array
{
    $a = array_filter($rows, fn($r) => is_numeric($r[$key]));
    $b = array_map(fn($r) => is_int($r['n']++), $rows);
    $c = array_filter($rows, fn($r) => is_string($r['name'] ?? $default));
    $d = array_find($rows, fn($r, $k) => is_array($r[$k]));
    return [$a, $b, $c, $d];
}
