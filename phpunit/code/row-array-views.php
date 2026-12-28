<?php

declare(strict_types=1);

function rowViewChecks(array $rows): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_keys($r['fields']);
        $out[] = array_values($r['fields']);
        $out[] = array_keys($r['fields'], 1, true);
        $out[] = array_slice($r['fields'], 1, null, true);
        $out[] = array_values($r['extra'] ?? []);
        $out[] = count(array_keys($r['fields'], null, true));
        $out[] = array_reverse($r['fields'])['id'] ?? 0;
        $out[] = array_slice($r['meta']['fields'], -2)[1] ?? 0;
        $out[] = isset(array_slice($r['fields'], 1, null, true)['ok']);
    }
    return $out;
}

function otherRowViews(array $rows, int $offset, bool $keep): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_slice($r['a'], $offset++)[0] ?? 0;
        $out[] = array_reverse($r['a'], $keep)['x'] ?? 0;
        $out[] = array_values($r['extra'] ?? [1])[0] ?? 0;
        $out[] = isset(array_keys($r['a'], 1, false)[1]);
    }
    return $out;
}
