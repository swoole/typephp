<?php
declare(strict_types=1);

function switchRows(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        switch ($row['code']) {
            case 200:
            case 201: $sum += 1; break;
            default: $sum += 2; break;
            case 404: $sum += 3; break;
        }
        switch ($row['meta']['role']) {
            case 'admin': $sum += 5; break;
            case 'editor': $sum += 2; break;
        }
    }
    return $sum;
}

function switchValues(array $values): int
{
    $sum = 0;
    foreach ($values as $value) {
        switch ($value) {
            case '0': ++$sum; break;
            case 1: $sum += 2; break;
            case 1: $sum += 3; break;
        }
    }
    return $sum;
}

function switchDynamic(array $rows, string $key, mixed $label): int
{
    $sum = 0;
    foreach ($rows as $row) {
        switch ($row[$key]) {
            case 404: ++$sum; break;
        }
        switch ($row['code']) {
            case 200: ++$sum; break;
            case $label: $sum += 2; break;
        }
    }
    return $sum;
}
