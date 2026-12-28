<?php

declare(strict_types=1);

function endpointChecks(array $rows, int $limit, int $target): array
{
    $pair = array_map(fn(array $r): array => [array_first($r['a']), array_last($r['meta']['a'])], $rows);
    $key = array_map(fn($r) => array_last(array_keys($r['a'], 2, true)), $rows);
    $tail = array_map(static function ($r) use ($limit) {
        return array_last(array_slice($r['extra'] ?? [], 0, $limit, true));
    }, $rows);
    $keep = array_filter($rows, fn($r) => array_first(array_reverse($r['a'])) === $target);
    $find = array_find_key($rows, fn($r, $k) => $k > 0 && array_first($r['a']) !== null);
    $total = array_reduce($rows, fn($s, $r) => $s + (array_last($r['extra'] ?? []) ?? 0), 0);
    return [$pair, $key, $tail, $keep, $find, $total];
}

function otherEndpoints(array $rows, int $offset): array
{
    $dynamic = array_map(fn($r) => array_first($r[$r['key']]), $rows);
    $loose = array_map(fn($r) => array_last(array_keys($r['a'], 2, false)), $rows);
    $default = array_filter($rows, fn($r) => array_last($r['a'] ?? [4]) === 4);
    $changed = array_map(static function ($r) use (&$offset) {
        return array_first(array_slice($r['a'], $offset++));
    }, $rows);
    $side = array_reduce($rows, fn($s, $r) => $s + array_first(array_slice($r['a'], rand(0, 1))), 0);
    return [$dynamic, $loose, $default, $changed, $side];
}
