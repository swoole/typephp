<?php

declare(strict_types=1);

function filteredValues(array $rows, array $allowed): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_intersect($r['tags'], $allowed);
        $out[] = array_diff($r['a'] ?? [], $r['b'] ?? []);
        $out[] = array_values(array_diff($r['meta']['tags'], $allowed));
        $out[] = count(array_intersect($r['a'], $r['b']));
        $out[] = array_values(array_intersect($r['a'], $r['b']))[1] ?? -1;
        $out[] = isset(array_diff($r['tags'], $allowed)['first']);
        $out[] = array_diff_assoc($r['a'], $r['b']);
        $out[] = array_intersect_assoc($r['meta']['tags'], $allowed);
        $out[] = array_values(array_diff_assoc($r['a'], $allowed));
        $out[] = count(array_intersect_assoc($r['a'] ?? [], $r['b'] ?? []));
        $out[] = array_values(array_intersect_assoc($r['a'], $allowed))[0] ?? -1;
        $out[] = isset(array_diff_assoc($r['tags'], $allowed)['first']);
    }
    return $out;
}

function otherValueFilters(array $rows, array $allowed, array $more, string $key): array
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_intersect($r['tags'], $allowed, $more);
        $out[] = array_diff($r['tags'], array_reverse($allowed));
        $out[] = array_diff($r[$key], $allowed);
        $out[] = array_intersect($r['a'] ?? ['fallback'], $allowed);
        $out[] = array_diff_assoc($r['tags'], $allowed, $more);
        $out[] = array_intersect_assoc($r[$key], $allowed);
        $out[] = array_values(array_diff_assoc($r['a'], array_reverse($allowed)));
    }
    $out[] = array_diff($allowed, $more);
    return $out;
}
