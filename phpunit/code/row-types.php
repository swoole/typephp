<?php
declare(strict_types=1);

function countPredicates(array $values): int
{
    $sum = 0;
    foreach ($values as $value) {
        if (is_int($value) || is_string($value)) { ++$sum; }
    }
    foreach ($values as $value) {
        if (is_array($value)) { $sum++; }
    }
    foreach ($values as $value) {
        if (is_numeric($value['meta']['price'] ?? '')) { ++$sum; }
        if (is_string($value['meta']['name'])) { ++$sum; }
    }
    return $sum;
}

function ordinaryCounts(array $values, mixed $other, string $key): int
{
    $sum = 0;
    foreach ($values as $value) {
        if (is_int($value) || is_string($other)) { ++$sum; }
    }
    foreach ($values as $index => $value) {
        if (is_array($value)) { $sum++; }
    }
    foreach ($values as $value) {
        if (is_numeric($value)) { ++$sum; } else { --$sum; }
    }
    foreach ($values as $value) {
        if (is_string($value['meta'][$key] ?? '')) { ++$sum; }
    }
    foreach ($values as &$value) {
        if (is_bool($value)) { ++$sum; }
    }
    return $sum;
}

function countFieldPairs(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        if (is_array($row['v']) && count($row['v']) > 0) { ++$sum; }
    }
    foreach ($rows as $row) {
        if (is_int($row['v']) || is_float($row['v'])) { $sum++; }
    }
    foreach ($rows as $row) {
        if (is_int($row['meta']['v']) && $row['meta']['v'] > 1) { ++$sum; }
    }
    return $sum;
}

function distinctFields(array $rows, string $key): int
{
    $sum = 0;
    foreach ($rows as $row) {
        if (is_array($row['v']) && count($row['other']) > 0) { ++$sum; }
    }
    foreach ($rows as $row) {
        if (is_int($row['v']) || is_float($row[$key])) { ++$sum; }
    }
    foreach ($rows as $row) {
        if (is_array($row['v']) || count($row['v']) > 0) { ++$sum; }
    }
    return $sum;
}
