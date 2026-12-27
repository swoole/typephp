<?php
declare(strict_types=1);

function closureProjections(array $rows, int $factor, string $prefix): array
{
    $a = array_map(function ($r) use ($factor) { return $r['n'] * $factor; }, $rows);
    $b = array_filter($rows, static function ($r) use ($prefix) { return str_starts_with($r['name'], $prefix); });
    $c = array_reduce($rows, function ($sum, $r) { return $sum + $r['n']; }, 0);
    $d = array_map(function ($r) { return ['name' => $r['name'], 'n' => $r['n']]; }, $rows);
    usort($rows, static function ($a, $b) { return $a['n'] <=> $b['n']; });
    return [$a, $b, $c, $d, $rows];
}

function ordinaryClosures(array $rows, mixed $state, int $unused): array
{
    $a = array_map(function ($r) use (&$state) { return $r['n']; }, $rows);
    $b = array_filter($rows, function ($r) use ($unused) { return $r['active']; });
    $c = array_filter($rows, function ($r) {
        echo $r['name'];
        return $r['active'];
    });
    $d = array_reduce($rows, function ($sum, $r) use (&$state) { return $sum + $r['n']; }, 0);
    uasort($rows, function ($a, $b) use ($unused) { return $a['n'] <=> $b['n']; });
    return [$a, $b, $c, $d, $rows];
}
