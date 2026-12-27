<?php
declare(strict_types=1);

function searchPairs(array $rows, string $prefix): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += (int)str_contains($row['text'], $row['needle']);
        if (str_starts_with($row['meta']['text'] ?? '', $prefix)) { ++$sum; }
        if (strpos($row['text'], $row['needle']) !== false) { ++$sum; }
        if (stripos($row['text'], $row['needle']) === 0) { ++$sum; }
        if (strcmp($row['text'], $row['needle']) < 0) { ++$sum; }
    }
    return $sum;
}

function searchEffects(array $rows, string $field): int
{
    $sum = 0;
    foreach ($rows as $row) {
        if (str_contains($row['text'], $row[$field])) { ++$sum; }
        if (str_starts_with($row['text'], strtolower($row['needle']))) { ++$sum; }
        if (strpos($row['text'], $row['needle'], 1) !== false) { ++$sum; }
        if (strrpos($row['text'], $row['needle']) === 0) { ++$sum; }
    }
    return $sum;
}
