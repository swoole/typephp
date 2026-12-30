<?php
declare(strict_types=1);

function groupedTotals(array $rows, int $step): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[$row['key']] = ($out[$row['key']] ?? 0) + $row['qty'];
        $out[$row['tag'] ?? '0'] = $step - ($out[$row['tag'] ?? '0'] ?? 1);
        $key = $row['key'];
        $out[$key] = ($out[$key] ?? 0) - $step;
        $out[$key] = $step - ($out[$key] ?? 1);
        $out[$row['other']] ??= 0;
    }
    return $out;
}

function dynamicTotals(array $rows, mixed $values): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[$row['key']] = ($values[$row['key']] ?? 0) + $row['qty'];
        $out[$row['key']] = ($out[strtolower($row['key'])] ?? 0) + 2;
        $out[$row['key']] = ($out[$row['key']] ?? 0) + strlen($row['text']);
        $out[] = ($out[$row['key']] ??= 5);
    }
    return $out;
}
