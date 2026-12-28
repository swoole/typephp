<?php
declare(strict_types=1);

function stringMetricChecks(array $rows, string $needle): array
{
    $a = array_filter($rows, fn($r) => substr_count($r['path'], $r['token']) > substr_count($r['path'], '/'));
    $b = array_map(static function ($r) use ($needle) { return strcasecmp($r['path'], $needle); }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + substr_count($r['path'], $needle), 0);
    $d = array_map(fn($r) => 0 > strcmp($r['path'], $r['label']), $rows);
    return [$a, $b, $c, $d];
}

function otherStringMetrics(array $rows, string $needle): array
{
    $a = array_map(fn($r) => substr_count($r['path'], ''), $rows);
    $b = array_filter($rows, fn($r) => substr_count($r['path'], '/', 1) > 0);
    $c = array_map(fn($r) => substr_count($r['path'], $needle, 0, 4), $rows);
    $d = array_map(fn($r) => strcmp($r['path'], trim($needle)), $rows);
    $e = array_filter($rows, fn($r) => strcasecmp($r['path'], $r['label']) === false);
    return [$a, $b, $c, $d, $e];
}
