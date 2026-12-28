<?php

declare(strict_types=1);

function sliceChecks(array $rows, int $limit): array
{
    $a = array_map(fn(array $r): array => array_slice($r['items'], $r['start'], $limit), $rows);
    $b = array_map(fn($r) => array_slice($r['items'], -1)[0] ?? 0, $rows);
    $c = array_filter($rows, static function ($r) use ($limit) {
        return count(array_slice($r['items'] ?? [], 1, -1)) > $limit;
    });
    $d = array_reduce($rows, fn($s, $r) => $s + array_sum(array_slice($r['items'], 1, 3)), 0);
    $e = array_map(fn($r) => array_slice($r['items'], -2, null, true), $rows);
    return [$a, $b, $c, $d, $e];
}

function otherSlices(array $rows, bool $keep): array
{
    $a = array_map(fn($r) => array_slice($r['items'], 1, 2, $keep), $rows);
    $b = array_map(fn($r) => array_slice($r['items'], 1, 2, true)[0] ?? 0, $rows);
    $c = array_filter($rows, fn($r) => count(array_slice($r['items'], random_int(0, 1))) > 2);
    $d = array_map(fn($r) => array_slice($r['items'] ?? [2], 1), $rows);
    return [$a, $b, $c, $d];
}
