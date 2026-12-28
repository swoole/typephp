<?php

declare(strict_types=1);

function rowBoundaryChecks(array $rows): array
{
    $out = [];
    $sum = 0;
    foreach ($rows as $r) {
        $sum += array_first($r['a']) ?? 4;
        $sum += array_last($r['extra'] ?? []) ?? 3;
        $out[] = array_first($r['a']);
        $out[] = array_last($r['extra'] ?? []) ?? 7;
        $out[] = array_first(array_reverse($r['a']));
        $out[] = array_last(array_slice($r['a'], 1, 3, true));
        $out[] = array_first(array_keys($r['a'], 1, true));
        $out[] = array_key_last($r['extra'] ?? []);
        $out[] = $r['a'][array_key_first($r['a'])] ?? 0;
        $out[] = isset($r['meta']['a'][array_key_last($r['meta']['a'])]);
    }
    return [$out, $sum];
}

function otherRowBoundaries(array $rows, int $offset, string $field): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_first($r[$field]);
        $out[] = array_last($r['extra'] ?? [7]);
        $out[] = array_first(array_slice($r['a'], $offset++));
        $out[] = array_last(array_keys($r['a'], 1, false));
        $out[] = $r['a'][array_key_first($r['b'])] ?? 0;
        $out[] = isset($r['a'][array_key_last($r[$field])]);
    }
    return $out;
}
