<?php

declare(strict_types=1);

function projectColumns(array $rows): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_column($r['items'], 'v', 'id');
        $out[] = array_column($r['items'], null, 'code');
        $out[] = count(array_column($r['extra'] ?? [], 'v'));
        $out[] = array_sum(array_column($r['meta']['cells'], 1));
        $out[] = array_column($r['items'], 'v')[0] ?? 1;
        $out[] = isset(array_column($r['cells'], 1, 0)[1]);
        $out[] = array_column($r['items'], null, 'id')[2]['v'] ?? 0;
    }
    return $out;
}

function otherColumns(array $rows, string $key): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_column($r['items'], $key);
        $out[] = array_column($r['items'], 'v', $key);
        $out[] = array_column($r['items'], '0');
        $out[] = array_column(array_reverse($r['items']), 'v');
    }
    $out[] = array_column($rows, 'v');
    return $out;
}
