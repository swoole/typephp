<?php
declare(strict_types=1);

function queryMatches(array $rows): array
{
    $a = array_find($rows, static fn(array $row, int $key): bool => $row['active']);
    $b = array_find_key($rows, fn($r, $k) => $r['id'] > 10 && $k === 'last');
    $c = array_any($rows, fn($r, $k) => isset($r['tag']));
    $d = array_all($rows, static fn(array $r, string $k): bool => $k !== 'unknown');
    $e = array_any($rows, fn($r, $k) => trim($r['name']) !== '');
    return [$a, $b, $c, $d, $e];
}

function dynamicQueries(array $rows, int $minimum, string $field): array
{
    $a = array_find($rows, fn($row, $key) => $row['id'] > $minimum + 1);
    $b = array_find_key($rows, fn($r, $k) => $r[$field]);
    $c = array_any($rows, fn($r, $k) => trim($r['name'], ' ') !== '');
    $d = array_all($rows, fn($r, $k) => $r['id']++ > 0);
    $e = array_any($rows, fn($r) => $r['active']);
    return [$a, $b, $c, $d, $e];
}
