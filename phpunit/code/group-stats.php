<?php
declare(strict_types=1);

function groupStats(array $out, array $rows): array
{
    foreach ($rows as $row) {
        $out[$row['key']]['sum'] = ($out[$row['key']]['sum'] ?? 1) + $row['qty'];
        $out[$row['tag'] ?? 'other'][0] = ($out[$row['tag'] ?? 'other'][0] ?? 2) - 1;
        $out[$row['key']]['sum'] ??= 0;
        $out[$row['key']]['sum'] += $row['qty'];
        $key = $row['key'];
        $out[$key] ??= ['sum' => 1];
        $out[$key]['sum'] -= $row['qty'];
    }
    return $out;
}

function otherStats(array $rows, mixed $target): array
{
    $out = [];
    $values = [];
    foreach ($rows as $row) {
        $target[$row['key']]['sum'] ??= 0;
        $out[strtolower($row['key'])]['sum'] ??= 0;
        $values[] = ($out[$row['key']]['sum'] ??= 0);
        $out[$row['key']] ??= ['sum' => strlen($row['key'])];
        $values[] = ($out[$row['key']]['sum'] += $row['qty']);
    }
    return $values;
}
