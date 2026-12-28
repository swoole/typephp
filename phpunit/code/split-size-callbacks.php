<?php
declare(strict_types=1);

function splitSizeChecks(array $rows): array
{
    $a = array_filter($rows, fn($r) => sizeof(explode(':', $r['path'], -1)) >= 1);
    $b = array_map(static function ($r) { return strlen(explode('::', $r['path'], 2)[1] ?? "a\0"); }, $rows);
    $c = array_reduce($rows, fn($s, $r) => $s + strlen(explode(':', $r['path'], -1)[1] ?? ''), 0);
    $d = array_map(fn($r) => count(explode(':', $r['path'])) + strlen(explode(':', $r['path'])[0]), $rows);
    return [$a, $b, $c, $d];
}

function otherSplitSizes(array $rows, string $sep, int $limit): array
{
    $a = array_map(fn($r) => strlen(explode(':', $r['path'])[1]), $rows);
    $b = array_filter($rows, fn($r) => count(explode($sep, $r['path'])) > 1);
    $c = array_map(fn($r) => count(explode(':', $r['path'], $limit)), $rows);
    $d = array_map(fn($r) => count(explode('', $r['path'])), $rows);
    $e = array_map(fn($r) => strlen(explode(':', $r['path'])[1] ?? null), $rows);
    $f = array_map(fn($r) => count(explode(':', $r['path']), COUNT_RECURSIVE), $rows);
    return [$a, $b, $c, $d, $e, $f];
}
