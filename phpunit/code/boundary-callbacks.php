<?php

declare(strict_types=1);

function boundaryChecks(array $rows, string $target): array
{
    $a = array_map(fn($r) => array_key_last($r['items'] ?? []), $rows);
    $b = array_map(fn($r) => $r['ids'][array_key_first($r['ids'])] ?? 0, $rows);
    $c = array_filter($rows, static function ($r) use ($target) {
        return $target === array_key_first($r['items']);
    });
    $d = array_reduce($rows, fn($s, $r) => $s + array_key_last($r['ids']), 0);
    return [$a, $b, $c, $d];
}

function otherBoundaries(array $rows): array
{
    $a = array_map(fn($r) => array_key_first($r['items'] ?? [0]), $rows);
    $b = array_map(fn($r) => array_key_last(array_reverse($r['items'])), $rows);
    $c = array_filter($rows, fn($r) => array_key_first(array_values($r['items'])) === 0);
    $d = array_map(fn($r) => $r['items'][array_key_first(array_keys($r['items']))], $rows);
    return [$a, $b, $c, $d];
}
