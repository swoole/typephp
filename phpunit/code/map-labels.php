<?php

function labelMaps(array $rows, array $ids): array
{
    $a = array_map(fn($r) => $r['first'] . ' ' . $r['last'], $rows);
    $b = array_map(fn($r) => "{$r['meta']['x']}:{$r['id']}", $rows);
    $c = array_map(static fn(array $r): string => strtolower($r['name']) . '/' . ($r['tag'] ?? 'none'), $rows);
    $d = array_map(fn($r) => ['text' => trim($r['name']) . ' ' . $r['id']], $rows);
    $e = array_map(static fn(int $id): string => "#$id", $ids);
    return [$a, $b, $c, $d, $e];
}

function ordinaryLabels(array $rows, string $key): array
{
    $a = array_map(fn($r) => $r[$key] . '!', $rows);
    $b = array_map(fn($r) => ($r['tag'] ?? rand()) . '!', $rows);
    $c = array_map(fn($r) => $r['code']++ . '/' . $r['code'], $rows);
    $d = array_map(fn($r): ?string => $r['id'] . '0', $rows);
    $e = array_map(fn($r) => trim($r['name'], '-') . '!', $rows);
    return [$a, $b, $c, $d, $e];
}
