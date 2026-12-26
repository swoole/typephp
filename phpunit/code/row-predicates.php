<?php
declare(strict_types=1);

function rowMatches(array $rows, array $allowed): int
{
    $count = 0;
    foreach ($rows as $row) {
        if ($row['qty'] >= $row['price']) {
            ++$count;
        }
        if (($row['meta']['id'] ?? 0) > 5) {
            ++$count;
        }
        if (in_array($row['kind'], ['red', 1], true)) {
            ++$count;
        }
        if (isset($allowed[$row['kind']]) && $row['kind'] === 'blue') {
            ++$count;
        }
        if (array_key_first($row) === 'id' && 'name' === array_key_last($row)) {
            ++$count;
        }
    }
    return $count;
}

function dynamicMatches(array $rows, string $key, int $default): int
{
    $count = 0;
    foreach ($rows as $row) {
        if ($row[$key] < $row['price']) {
            ++$count;
        }
        if (($row['price'] ?? $default) >= 2) {
            ++$count;
        }
        if (in_array($row['kind'], ['red', 'blue'])) {
            ++$count;
        }
    }
    return $count;
}
