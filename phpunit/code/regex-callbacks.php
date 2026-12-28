<?php
declare(strict_types=1);

function regexCallbacks(array $rows): array
{
    $a = array_map(fn(array $r) => preg_match('/^x/', $r['meta']['name'] ?? ''), $rows);
    $b = array_map(static fn(array $r): bool => preg_match('/^x/', $r['name']) !== 1, $rows);
    $c = array_filter($rows, static function (array $r) { return preg_match('/^x/', $r['name']); });
    $d = array_any($rows, fn(array $r, int $k): bool => !preg_match('/^x/', $r['name']));
    return [$a, $b, $c, $d];
}

function ordinaryRegexCallbacks(array $rows, string $pattern): array
{
    $a = array_map(fn($s) => preg_match($pattern, $s), $rows);
    $b = array_map(fn($s): int => preg_match('/^x/u', $s), $rows);
    $c = array_filter($rows, fn($s) => preg_match('/^x/', $s, $out));
    $d = array_filter($rows, fn($s) => $s !== '' && preg_match('/^x/', $s));
    $e = array_map(fn($r) => preg_match('/^x/', $r['name'] ?? $pattern), $rows);
    return [$a, $b, $c, $d, $e];
}
