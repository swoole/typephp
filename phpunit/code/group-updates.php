<?php
declare(strict_types=1);

function updateCounters(array $out, array $rows, int $step): array
{
    foreach ($rows as $row) {
        $out[$row['key']]['count']++;
        --$out[$row['tag'] ?? 'other'][0];
        $out[$row['key']]['sum'] += 1;
        $out[$row['key']]['sum'] -= $step;
        $key = $row['key'];
        $out[$key][0] += ($row['qty'] ?? 2);
    }
    return $out;
}

function otherUpdates(array $rows, mixed $target): array
{
    $out = [];
    $seen = [];
    foreach ($rows as $row) {
        $seen[] = $out[$row['key']]['count']++;
        $seen[] = ($out[$row['key']]['sum'] += 1);
        $out[strtolower($row['key'])]['sum'] += 2;
        $out[$row['key']][$row['field']] -= 1;
        $target[$row['key']]['count']++;
        $target[$row['key']]['sum'] += 1;
    }
    return $seen;
}
