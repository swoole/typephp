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

function replaceSelf(string $text, string $search, string $replacement): string
{
    $text = str_replace('AAA', 'BBB', $text);
    $text = $text->replace('B', 'C');
    return $text = str_replace($search, $replacement, $text);
}

function replaceMixed(mixed $text): mixed
{
    $text = str_replace("a\0", "\0b", $text);
    return $text;
}

function replaceOrdinary(string $text, string $other): string
{
    $count = 0;
    $text = str_replace('a', 'bb', $text);
    $text = $text->replace('bb', 'c');
    $text = str_replace('c', '', $text);
    $text = str_replace('', '', $text);
    $text = str_replace('x', 'y', $text, $count);
    $text = str_replace('x', 'y', $other);
    return $text;
}
