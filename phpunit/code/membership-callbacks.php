<?php
declare(strict_types=1);

function listChecks(array $rows, array $codes): array
{
    $a = array_filter($rows, fn($r) => in_array($r['name'], $codes, true));
    $b = array_map(static function ($r) use ($codes) { return in_array($r['id'], $codes); }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + (in_array(2, $r['tags'] ?? [], true) ? 1 : 0), 0);
    $d = array_map(fn($r) => in_array('x', $r['tags'], true), $rows);
    return [$a, $b, $c, $d];
}

function dynamicLists(array $rows, array $codes, bool $strict): array
{
    $a = array_map(function ($r) use (&$codes) { return in_array($r['id'], $codes, true); }, $rows);
    $b = array_filter($rows, fn($r) => in_array($r['name'], $codes, $strict));
    $c = array_map(fn($r) => in_array(strtolower($r['name']), $codes, true), $rows);
    $d = array_map(fn($r) => in_array('x', $r['tags'] ?? ['x'], true), $rows);
    return [$a, $b, $c, $d];
}
