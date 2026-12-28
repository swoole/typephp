<?php
declare(strict_types=1);

function splitChecks(array $rows): array
{
    $a = array_filter($rows, fn($r) => isset(explode(':', $r['path'])[2]));
    $b = array_map(static function ($r) { return explode('::', $r['path'], 2)[1] ?? '-'; }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + (empty(explode(':', $r['path'], -1)[1]) ? 1 : 0), 0);
    $d = array_map(fn($r) => explode(':', $r['path'])[0] === 'user', $rows);
    return [$a, $b, $c, $d];
}

function otherSplits(array $rows, string $delimiter, int $limit): array
{
    $a = array_map(fn($r) => explode(':', $r['path'])[1], $rows);
    $b = array_filter($rows, fn($r) => isset(explode($delimiter, $r['path'])[1]));
    $c = array_map(fn($r) => explode(':', $r['path'], $limit)[1] ?? '-', $rows);
    $d = array_map(fn($r) => explode('', $r['path'])[0], $rows);
    $e = array_map(fn($r): string => explode(':', $r['path'])[1] ?? null, $rows);
    return [$a, $b, $c, $d, $e];
}
