<?php

function searchValues(mixed $value, string $needle, int $offset): array
{
    $out = [];
    $out[] = strpos($value, $needle, $offset);
    $out[] = strrpos($value['name'], 'ab', -2);
    $out[] = stripos($value->name, 'AB');
    $out[] = strstr($value, 'x', true);
    $out[] = substr_count($value, $needle);
    $out[] = str_replace('ab', $needle, $value);
    return $out;
}

function searchMethods(string $value, string $needle): array
{
    return [$value->substrCount($needle), $value->replace($needle, 'x'), $value->indexOf($needle)];
}

function searchFallbacks(mixed $value, string $needle, int $offset): array
{
    $count = 0;
    return [
        strpos($value->name, $needle),
        stripos($value['name'], 'x', $offset),
        strrpos($value, 'x', $offset++),
        strstr($value, $value),
        substr_count($value, 'x', 1, 3),
        str_replace('x', $needle, $value->name),
        str_replace('x', 'y', $value, $count),
    ];
}
