<?php
declare(strict_types=1);

function lookupRows(array $rows, array $map): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row['qty'] * ($map[$row['id']] ?? 0);
        $sum += [2, 1][$row['meta']['id']] ?? 3;
        if (isset($map[$row['id']]) && !empty($map[$row['id']])) {
            ++$sum;
        }
        if (array_key_exists($row['id'], $map)) {
            ++$sum;
        }
    }
    return $sum;
}

function lookupDynamic(array $rows, array $map, string $field): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $map[$row[$field]] ?? 1;
        $sum += $map[strtolower($row['id'])] ?? 2;
        $sum += [strlen($field)][$row['id']] ?? 3;
    }
    return $sum;
}
