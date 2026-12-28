<?php
declare(strict_types=1);

function replaceChecks(array $rows, string $needle, string $replacement): array
{
    $a = array_map(fn($r) => str_replace($r['from'], $r['to'], $r['path']), $rows);
    $b = array_map(static function ($r) use ($needle, $replacement) {
        return str_replace($needle, $replacement, $r['note'] ?? '');
    }, $rows);
    $c = array_filter($rows, fn($r) => strlen(str_replace($r['from'], '', $r['path'])) < strlen($r['path']));
    $d = array_reduce($rows, fn($sum, $r) => $sum + strlen(str_replace('/', '%2F', $r['path'])), 0);
    return [$a, $b, $c, $d];
}

function otherReplacements(array $rows, string $needle): array
{
    $a = array_map(fn($r) => str_replace(['a', 'b'], '-', $r['path']), $rows);
    $b = array_map(static function ($r) { return str_replace('/', '', $r['path'], $count); }, $rows);
    $c = array_filter($rows, fn($r) => strlen(str_replace(trim($needle), '', $r['path'])) > 0);
    $d = array_map(fn($r) => str_replace('/', ['x'], $r['path']), $rows);
    return [$a, $b, $c, $d];
}
