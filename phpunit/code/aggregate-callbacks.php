<?php

declare(strict_types=1);

function aggregateChecks(array $rows, int $limit): array
{
    $a = array_map(fn($r) => max($r['scores']) - min($r['scores']), $rows);
    $b = array_map(fn($r) => array_product($r['extra'] ?? []), $rows);
    $c = array_filter($rows, static function ($r) use ($limit) {
        return array_sum(array_map('abs', $r['scores'])) > $limit;
    });
    $d = array_reduce($rows, fn($s, $r) => $s + array_sum($r['scores']), 0);
    return [$a, $b, $c, $d];
}

function otherAggregates(array $rows): array
{
    $a = array_map(fn($r) => array_product($r['extra'] ?? [2]), $rows);
    $b = array_map(fn($r) => array_sum(array_map('intval', $r['scores'])), $rows);
    $c = array_filter($rows, fn($r) => min(array_keys($r['scores'])) > 1);
    $d = array_map(fn($r) => max(array_reverse($r['scores'])), $rows);
    return [$a, $b, $c, $d];
}
