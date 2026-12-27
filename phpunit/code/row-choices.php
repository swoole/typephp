<?php
declare(strict_types=1);

function rowChoices(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row['stock'] ?: $row['price'];
        $sum += intdiv($row['active'] ? $row['qty'] : $row['stock'], 2);
        $sum += $row['off'] === null ? $row['price'] : $row['price'] - $row['off'];
        if ($row['active'] && $row['qty'] * $row['price'] > 10) {
            ++$sum;
        }
    }
    return $sum;
}

function otherChoices(array $rows, mixed $other, string $key): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row[$key] ?: $row['qty'];
        $sum += $row['active'] ? $row['qty'] : $other['stock'];
        $sum += $row['active'] ? $row['qty'] : ++$row['stock'];
        if ($row['qty'] * $other['price'] > 10) {
            ++$sum;
        }
    }
    return $sum;
}
