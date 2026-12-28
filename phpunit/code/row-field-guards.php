<?php

function reduceRows(array $items, int $needle): int
{
    $sum = 0;
    foreach ($items as $item) {
        $sum += $item['value'];
    }
    $first = -1;
    foreach ($items as $item) {
        if ($item['id'] === $needle) {
            $first = $item['value'];
            break;
        }
    }
    $index = [];
    foreach ($items as $item) {
        $index[$item[0]] = $item[1];
    }
    return $sum + $first + count($index);
}

function observableRows(array $items, int $needle): void
{
    $sum = 0;
    foreach ($items as $key => $item) {
        $sum += $item['value'];
    }
    $last = -1;
    foreach ($items as $item) {
        if ($item['id'] === $needle) {
            $last = $item['value'];
        }
    }
    foreach ($items as $item) {
        $items[$item['id']] = $item['value'];
    }
    echo $sum, $last, $key;
}

function projectRows(array $rows, string $key, mixed $other): array
{
    $index = [];
    foreach ($rows as $row) {
        $index[$row['id']] = $row;
    }
    $groups = [];
    foreach ($rows as $row) {
        $groups[$row[0]][] = $row[1];
    }
    $byType = [];
    foreach ($rows as $row) {
        $byType[$row['type']][] = $row;
    }
    // A different row, a computed field name and an aliased destination
    // must use the original loop.
    foreach ($rows as $row) {
        $index[$row['id']] = $other;
    }
    foreach ($rows as $row) {
        $groups[$row[$key]][] = $row;
    }
    foreach ($rows as $row) {
        $rows[$row['id']][] = $row;
    }
    return [$index, $groups, $byType];
}
