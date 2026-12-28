<?php
declare(strict_types=1);

function chainChecks(array $rows, int $limit): array
{
    $a = array_filter($rows, fn($r) => strtolower(trim($r['state'])) === 'ok');
    $b = array_map(static function ($r) { return str_contains(strtoupper($r['name']), 'A'); }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + strlen(trim($r['note'] ?? '')), 0);
    $d = array_map(fn($r) => strlen(substr(ltrim($r['name']), -4)) >= $limit, $rows);
    return [$a, $b, $c, $d];
}

function otherChains(array $rows, int $start): array
{
    $a = array_map(fn($r) => strtolower($r['name']) === 'OK', $rows);
    $b = array_filter($rows, fn($r) => str_ends_with(strtoupper($r['name']), 'x'));
    $c = array_map(fn($r) => trim($r['name'], '.') !== '', $rows);
    $d = array_map(fn($r) => strlen(substr($r['name'], $start)) > 2, $rows);
    return [$a, $b, $c, $d];
}
