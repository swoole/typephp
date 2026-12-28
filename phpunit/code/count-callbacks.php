<?php
declare(strict_types=1);

function countFields(array $rows, int $limit): array
{
    $a = array_filter($rows, fn($r) => count($r['tags']) >= $limit);
    $b = array_map(static function ($r) { return sizeof($r['extra'] ?? []); }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + count($r['meta']['ids']) * $limit, 0);
    $d = array_map(fn($r) => count($r['tags']) === strlen($r['name']), $rows);
    return [$a, $b, $c, $d];
}

function otherCounts(array $rows, string $key): array
{
    $a = array_map(fn($r) => count($r['tags'], COUNT_RECURSIVE), $rows);
    $b = array_filter($rows, fn($r) => sizeof($r[$key]) > 0);
    $c = array_map(fn($r) => count($r['tags'] ?? [1]), $rows);
    $d = array_map(fn($r) => count(array_filter($r['tags'])), $rows);
    return [$a, $b, $c, $d];
}
