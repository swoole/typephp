<?php
declare(strict_types=1);

function lookupChecks(array $rows, array $table): array
{
    $a = array_filter($rows, fn($r) => isset($table[$r['id']]));
    $b = array_map(static function ($r) use ($table) { return $table[$r['code']] ?? '-'; }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + ($table[$r['id']] ?? 0) * $r['qty'], 0);
    $d = array_map(fn($r) => empty($table[$r['meta']['name'] ?? 'none']), $rows);
    return [$a, $b, $c, $d];
}

function otherLookups(array $rows, array $table, mixed $target, string $field): array
{
    $a = array_map(function ($r) use (&$table) { return $table[$r['id']] ?? 0; }, $rows);
    $b = array_filter($rows, fn($r) => isset($target[$r['id']]));
    $c = array_map(fn($r) => $table[strtolower($r['code'])] ?? '-', $rows);
    $d = array_map(fn($r) => $table[$r[$field]] ?? 0, $rows);
    return [$a, $b, $c, $d];
}
