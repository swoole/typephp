<?php
declare(strict_types=1);

function recordMaps(array $rows): array
{
    $a = array_map(static fn(array $r): array => [$r['name'], $r['qty']], $rows);
    $b = array_map(fn($r) => ['ref' => $r['id'], 'total' => $r['qty'] * $r['price']], $rows);
    $c = array_map(fn($r) => ['name' => strtolower(trim($r['name'])), 'tag' => $r['tag'] ?? null], $rows);
    $d = array_map(fn($r) => [$r['id'], 'info' => $r['meta'], $r['meta']['x']], $rows);
    return [$a, $b, $c, $d];
}

function otherRecords(array $rows, string $key): array
{
    $a = array_map(fn($r) => [$key => $r['qty']], $rows);
    $b = array_map(fn($r) => ['id' => $r['id'], 'id' => $r['qty']], $rows);
    $c = array_map(fn($r) => ['2' => $r['name']], $rows);
    $d = array_map(fn($r) => [$r['id'], $r['qty']++], $rows);
    $e = array_map(fn($r) => [$r['id'], ...$r['meta']], $rows);
    return [$a, $b, $c, $d, $e];
}
