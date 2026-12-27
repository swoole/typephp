<?php
declare(strict_types=1);

function conditionalMaps(array $rows, int $limit, string $label): array
{
    $a = array_map(fn($r) => $r['n'] > $limit ? $limit : $r['n'], $rows);
    $b = array_map(fn($r) => $r['active'] ? trim($r['name']) : $label, $rows);
    $c = array_map(fn($r) => isset($r['tag']) && $r['tag'] !== '', $rows);
    $d = array_map(fn($r) => ['name' => $r['active'] ? $r['name'] : null, 'low' => $r['n'] < 5], $rows);
    $e = array_map(fn($v) => $v > 0 ? ($v > 5 ? 'big' : 'small') : 'none', $rows);
    $f = array_map(fn($r) => isset($r['tag']) && strlen($r['tag']) > 3, $rows);
    return [$a, $b, $c, $d, $e, $f];
}

function ordinaryChoices(array $rows, string $key): array
{
    $a = array_map(fn($r) => $r['active'] ? $r[$key] : 'none', $rows);
    $b = array_map(fn($r) => $r['n']++ > 1 ? $r['n'] : 0, $rows);
    $c = array_map(fn($r) => $r['name'] ?: $r['code'], $rows);
    $d = array_map(fn($r) => $r['n'] > 1 ? rand() : 0, $rows);
    $e = array_map(fn($r) => isset($r[$key]) && strlen($r[$key]) > 3, $rows);
    return [$a, $b, $c, $d, $e];
}
