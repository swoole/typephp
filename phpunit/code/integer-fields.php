<?php
declare(strict_types=1);

function fieldIntegers(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += ($row['flags'] << 8) | $row['mask'];
        $sum += ($row['extra'] ?? 0) & 7;
        $sum += intdiv($row['qty'] + 9, 10);
        $sum += abs($row['qty'] - 1);
        $sum += max(0, $row['qty'] * 3 - 1);
        if (($row['flags'] >> 8) > 127) {
            ++$sum;
        }
    }
    return $sum;
}

function matchIntegers(array $states): int
{
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $sum += match ($states[$i] ?? 0) {
            1 => 10,
            2, 3 => 20,
            default => 30,
        };
    }
    return $sum;
}

function otherIntegers(array $rows, mixed $other, string $key, int $width): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row[$key] & 7;
        $sum += $row['flags'] ^ $other['mask'];
        $sum += $row['flags'] << $width;
        $sum += $row['qty'] % $width;
        $sum += intdiv($row['qty'], $width);
        if (($row['flags'] >> $width) > 127) {
            ++$sum;
        }
    }
    return $sum;
}
