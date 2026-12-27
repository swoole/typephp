<?php
declare(strict_types=1);

function lengthChecks(array $rows, int $limit): array
{
    $a = array_filter($rows, fn($r) => strlen($r['name']) > $limit);
    $b = array_map(static function ($r) use ($limit) { return $limit >= strlen($r['note'] ?? ''); }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + (strlen($r['name']) == strlen($r['code']) ? 1 : 0), 0);
    $d = array_filter($rows, fn(string $k) => strlen($k) !== 0, ARRAY_FILTER_USE_KEY);
    return [$a, $b, $c, $d];
}

function dynamicLengths(array $rows, mixed $limit, string $key): array
{
    $a = array_filter($rows, fn($r) => strlen($r['name']) > $limit);
    $b = array_map(fn($r) => strlen($r[$key]) === 2, $rows);
    $c = array_filter($rows, fn($r) => strlen($r['name']) == '3');
    $d = array_map(fn($r) => strlen($r['name']) > $r['limit']++, $rows);
    return [$a, $b, $c, $d];
}
