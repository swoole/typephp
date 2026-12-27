<?php
declare(strict_types=1);

function normalizedValues(array $rows): array
{
    $a = array_map(static fn(array $r): string => strtoupper(trim($r['title'])), $rows);
    $b = array_map(fn($r) => substr(strtolower($r['name'] ?? 'Anon'), -4), $rows);
    $c = array_map(fn($r) => strlen(strtolower(trim($r['meta']['label']))), $rows);
    $d = array_map(fn($r) => trim(substr($r['title'], 1, -1)), $rows);
    return [$a, $b, $c, $d];
}

function otherTransforms(array $rows, int $limit): array
{
    $a = array_map(fn($r) => strtolower(trim($r['title'], 'x')), $rows);
    $b = array_map(fn($r) => substr(trim($r['title']), 0, $limit), $rows);
    $c = array_map(fn($r) => strtoupper(strrev($r['title'])), $rows);
    $d = array_map(fn($r) => trim($r['name'] ?? $r['title']), $rows);
    return [$a, $b, $c, $d];
}
