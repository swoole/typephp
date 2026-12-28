<?php

declare(strict_types=1);

function buildSets(array $rows): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_fill_keys($r['items'], 'match');
        $out[] = array_count_values($r['extra'] ?? []);
        $out[] = count(array_flip($r['ids']));
        $out[] = count(array_fill_keys($r['meta']['tags'], true));
        $out[] = count(array_count_values($r['items']));
        $out[] = isset(array_fill_keys($r['items'], false)[2]);
        $out[] = array_flip($r['ids'])[1] ?? -1;
        $out[] = array_count_values($r['tags'])['red'] ?? 0;
    }
    return $out;
}

function otherSets(array $rows, int $fill, string $key): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = count(array_fill_keys($r['items'], $fill));
        $out[] = array_fill_keys($r['items'], new stdClass());
        $out[] = array_count_values($r['tags'])[$key] ?? 0;
        $out[] = array_flip(array_reverse($r['ids']))[2] ?? 1;
    }
    $out[] = count(array_count_values($rows));
    return $out;
}
