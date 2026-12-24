<?php

function lowerReductions(array $row, string $needle, string $text, int $n): array
{
    $total = array_sum(array_slice($row, $n & 3, 4));
    $padded = array_sum(array_pad($row, -10, $n));
    $filled = array_sum(array_fill_keys($row, $n));
    $product = array_product($row);
    $size = strlen(str_replace($needle, (string)$n, $text));
    $joined = strlen(implode($needle, $row));
    $key = strlen((string)array_key_last($row));
    $match = preg_match('/[0-9]/', 'id' . $n, $matches);
    $found = array_key_exists(($n & 1) ? '5' : '05', $row);
    unset($row[$n & 3]);
    return [$total, $padded, $filled, $product, $size, $joined, $key, $match, $found];
}

function preserveCalls(array $row, mixed $n, string $text): array
{
    $total = array_sum(array_slice($row, 0, $n, true));
    $padded = array_sum(array_pad($row, 5, $n));
    $filled = array_sum(array_fill_keys($row, $n));
    $size = strlen(str_replace('x', $text, $text, $count));
    $joined = strlen(implode($n, $row));
    $match = preg_match('/x/', 'id' . $n, $matches);
    return [$total, $padded, $filled, $size, $joined, $match, $count];
}
