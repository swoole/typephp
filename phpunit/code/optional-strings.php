<?php
declare(strict_types=1);

function optionalText(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += strlen(trim($row['text'] ?? ''));
        $sum += strlen(rtrim($row['text'] ?? '', '0..9'));
        $sum += (int)(strtolower($row['text'] ?? 'na') === 'ok');
        $sum += (int)str_contains($row['text'] ?? '', 'x');
        $sum += count(explode('-', $row['text'] ?? ''));
        $sum += strlen(str_replace('x', '', $row['text'] ?? ''));
        $sum += strlen(substr($row ?? '', -1));
    }
    return $sum;
}

function dynamicText(array $rows, string $default, string $needle): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += strlen(trim($row['text'] ?? $default));
        $sum += strlen(rtrim($row['text'] ?? '', 'z..a'));
        $sum += (int)(strtolower($row['text'] ?? $default) === 'ok');
        $sum += (int)str_contains($row['text'] ?? '', $needle);
        $sum += count(explode($needle, $row['text'] ?? ''));
        $sum += strlen(str_replace($needle, '', $row['text'] ?? ''));
    }
    return $sum;
}
