<?php
declare(strict_types=1);

function nestedFields(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += ($row['stats']['flags'] >> 8) & 255;
        $sum += count(array_keys($row['stats']['list']));
        $sum += array_sum($row['meta']['stats']['list']);
        $sum += count(explode('-', $row['profile']['name']));
        $sum += (int)str_contains($row['profile']['nick'] ?? '', 'ab');
        $sum += (int)round($row['stats']['price'] * $row['stats']['qty'], 2);
    }
    return $sum;
}

function otherFields(array $rows, string $key, mixed $other): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row['stats'][$key] & 7;
        $sum += $row[$key]['flags'] & 7;
        $sum += $row['stats']['flags'] ^ $other['stats']['flags'];
        $sum += array_sum($row['stats']['0']);
        $sum += count(explode('-', $row['profile'][$key]));
    }
    return $sum;
}
