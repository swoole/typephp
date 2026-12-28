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
