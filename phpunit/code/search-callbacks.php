<?php
declare(strict_types=1);

function searchChecks(array $rows, string $needle): array
{
    $a = array_filter($rows, fn($r) => false !== strpos($r['path'], $r['token']));
    $b = array_map(static function ($r) use ($needle) { return stripos($r['path'], $needle) !== 0; }, $rows);
    $c = array_reduce($rows, fn($n, $r) => $n + (strrpos($r['path'], '/') === false ? 1 : 0), 0);
    $d = array_map(fn($r) => str_contains($r['path'], $r['token']), $rows);
    $e = array_filter($rows, fn($r) => stripos(trim($r['path']), 'NEW') === false);
    $f = array_map(fn($r) => strstr($r['path'], 'old') !== false, $rows);
    return [$a, $b, $c, $d, $e, $f];
}

function otherSearches(array $rows): array
{
    $a = array_map(fn($r) => strpos($r['path'], '/', 1) !== false, $rows);
    $b = array_filter($rows, fn($r) => strrpos($r['path'], 'a') === 0);
    $c = array_map(fn($r) => strpos($r['path'], 'a') == false, $rows);
    $d = array_map(fn($r) => stripos($r['path'], 'a') === 1, $rows);
    $e = array_filter($rows, fn($r) => strstr($r['path'], 'a', true) !== false);
    return [$a, $b, $c, $d, $e];
}
