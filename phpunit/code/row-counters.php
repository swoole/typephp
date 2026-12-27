<?php
declare(strict_types=1);

function rowCounters(array $rows, int $step): array
{
    $out = ['a' => 1, 'b' => 2];
    foreach ($rows as $row) {
        $out[$row['group']]++;
        --$out[$row['meta']['group']];
        $out[$row['label'] ?? 'a'] += 1;
        $out[$row['label'] ?? 'b'] -= $step;
    }
    return $out;
}

function otherCounters(array $rows, mixed $dynamic): array
{
    $out = ['a' => 1, 'b' => 2];
    $seen = [];
    foreach ($rows as $row) {
        $seen[] = $out[$row['group']]++;
        $seen[] = --$out[$row['group']];
        $seen[] = ($out[$row['label'] ?? 'a'] += 2);
        $dynamic[$row['group']]++;
        $out[$row['label'] ?? strtolower('A')]++;
    }
    return $seen;
}
