<?php
declare(strict_types=1);

function listFields(array $rows): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += array_sum($row['items'] ?? []);
        $sum += array_product($row['items']);
        $sum += (int)array_key_exists('0', $row['items']);
        $sum += count(array_filter($row['items']));
        $sum += count(array_merge($row['items'], ['x' => 1]));
        $sum += (int)in_array($row['key'], $row['items'], true);
        $sum += (int)(array_search('x', $row['items'], true) !== false);
    }
    return $sum;
}

function nextKey(): string
{
    return 'items';
}

function otherLists(array $rows, mixed $other): int
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += array_sum($row[nextKey()] ?? []);
        $sum += array_product($row['items'] ?? [2]);
        $sum += (int)array_key_exists(nextKey(), $row['items']);
        $sum += count(array_filter($row[nextKey()]));
        $sum += count(array_merge($row['items'], ['x' => nextKey()]));
        $sum += (int)in_array($other['key'], $row['items'], true);
        $sum += (int)(array_search('x', $row['items'], false) !== false);
    }
    return $sum;
}
