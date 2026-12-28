<?php
declare(strict_types=1);

function keyChecks(array $rows, array $table, string $field): array
{
    $a = array_filter($rows, fn($r) => array_key_exists($field, $r));
    $b = array_map(static function ($r) use ($table) { return key_exists($r['id'], $table); }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + (array_key_exists(2, $r['meta'] ?? []) ? 1 : 0), 0);
    $d = array_map(fn($r) => array_key_exists('02', $r), $rows);
    return [$a, $b, $c, $d];
}

function dynamicKeys(array $rows, mixed $target, string $key): array
{
    $a = array_map(function ($r) use (&$target) { return array_key_exists($r['id'], $target); }, $rows);
    $b = array_filter($rows, fn($r) => key_exists(strtolower($key), $r));
    $c = array_map(fn($r) => array_key_exists('x', $r[$key]), $rows);
    $d = array_map(fn($r) => array_key_exists(0, $r['extra'] ?? [1]), $rows);
    return [$a, $b, $c, $d];
}
