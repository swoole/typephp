<?php
declare(strict_types=1);

function stringPredicates(array $rows, array $values, string $suffix): array
{
    $a = array_filter($rows, fn($r) => str_contains($r['tag'] ?? '', 'vip'));
    $b = array_map(fn($r) => str_starts_with($r['meta']['path'], 'api/'), $rows);
    $c = array_map(fn($v) => str_ends_with($v, $suffix), $values);
    $d = array_find_key($rows, fn($r, $k) => is_string($k) && str_starts_with($k, 'p:'));
    $e = array_filter($values, fn(string $v) => !str_contains($v, '.'));
    $f = array_map(fn($r) => ['id' => $r['id'], 'js' => str_ends_with($r['path'], '.js')], $rows);
    $g = array_any($rows, fn($r, $k) => str_contains($r['name'], $k));
    return [$a, $b, $c, $d, $e, $f, $g];
}

function ordinaryStringChecks(array $rows, string $key, mixed $needle): array
{
    $a = array_filter($rows, fn($r) => str_contains($r[$key], '.'));
    $b = array_map(fn($r) => str_starts_with($r['name'], $needle), $rows);
    $c = array_filter($rows, fn($r) => str_ends_with($r['path'], trim($key)));
    $d = array_any($rows, fn($r, $k) => str_contains($r['name'], trim($k)));
    return [$a, $b, $c, $d];
}
