<?php

declare(strict_types=1);

function joinChecks(array $rows, string $glue): array
{
    $a = array_map(fn($r) => implode($r['tags']), $rows);
    $b = array_map(static function ($r) use ($glue) {
        return join($glue, $r['labels'] ?? []);
    }, $rows);
    $c = array_filter($rows, fn($r) => strlen(implode($r['sep'], $r['tags'])) > strlen(implode($r['tags'])));
    $d = array_reduce($rows, fn($s, $r) => $s + strlen(implode('/', $r['tags'])), 0);
    return [$a, $b, $c, $d];
}

function otherJoins(array $rows, string $glue): array
{
    $a = array_map(fn($r) => implode(trim($glue), $r['tags']), $rows);
    $b = array_map(fn($r) => join(',', $r['tags'] ?? ['default']), $rows);
    $c = array_filter($rows, fn($r) => strlen(implode(',', array_keys($r['tags']))) > 0);
    $d = array_map(fn($r) => implode(',', [$r['name'], $r['tag']]), $rows);
    return [$a, $b, $c, $d];
}
