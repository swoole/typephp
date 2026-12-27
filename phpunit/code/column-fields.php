<?php
declare(strict_types=1);

function columnFields(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += ($row[0] >> 4) & 7;
        $sum += strlen(trim($row[1]));
        $sum += ord($row[1][0]);
        $sum += strlen(explode('::', $row[1])[2] ?? 'na');
        $sum += array_sum($row[2]);
        $sum += strlen($row[3]['items'][0]['name']);
    }
    return $sum;
}

function otherColumns(array $rows, int $col, mixed $other): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += ($row[$col] >> 4) & 7;
        $sum += $row[1] ^ $other[2];
        $sum += ord($row[$col][0]);
        $sum += strlen(explode('::', $row[1])[$col] ?? 'na');
        $sum += strlen(explode('::', $row[1])[2]);
        $sum += array_sum($row['2']);
    }
    return $sum;
}
