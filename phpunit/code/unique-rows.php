<?php

declare(strict_types=1);

function uniqueRows(array $rows): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_unique($r['tags']);
        $out[] = array_values(array_unique($r['extra'] ?? []));
        $out[] = array_keys(array_unique($r['meta']['ids']));
        $out[] = count(array_unique($r['items']));
        $out[] = count(array_values(array_unique($r['ids'])));
        $out[] = array_unique($r['tags'])['end'] ?? 'default';
        $out[] = isset(array_values(array_unique($r['ids']))[2]);
    }
    return $out;
}

function otherUniqueRows(array $rows, int $flags): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_unique($r['items'], SORT_NUMERIC);
        $out[] = array_unique($r['items'], $flags);
        $out[] = array_unique(array_reverse($r['items']));
        $out[] = array_unique($r['tags'] ?? ['fallback']);
    }
    $out[] = array_unique($rows);
    return $out;
}
