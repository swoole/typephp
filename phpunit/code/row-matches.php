<?php
declare(strict_types=1);

function matchRows(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += match ($row['code']) { 200, 201 => 1, 404 => 2, default => 0 };
        $sum += match ($row['meta']['kind']) { 'sale' => 5, 'offer' => 2, default => 1 };
        $sum += match ($row['kind']) { 'sale' => $row['qty'] * $row['price'], default => 0 };
        $sum += $row['qty'] * match ($row['code']) { 200 => 3, default => 1 };
    }
    return $sum;
}

function matchValues(array $values): int
{
    $sum = 0;
    foreach ($values as $value) {
        $sum += match ($value) { 0 => 1, '0' => 2, false => 3, null => 4, default => 0 };
    }
    return $sum;
}

function matchOther(array $rows, string $key, mixed $label): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += match ($row[$key]) { 'sale' => 1, default => 0 };
        $sum += match ($row['code']) { 200 => 1, $label => 2, default => 0 };
        $sum += match ($row['code']) { 200 => 1, ++$row['qty'] => 2, default => 0 };
    }
    return $sum;
}
