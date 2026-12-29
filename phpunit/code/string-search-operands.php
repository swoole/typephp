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

function transformSelf(string $text, string $from, string $to, int $offset, int $length): string
{
    $text = ucfirst($text);
    $text = $text->lowerFirst();
    $text = strtoupper($text);
    $text = $text->lower();
    $text = substr_replace($text, $from, $offset, $length);
    $text = $text->substrReplace('ab', -2);
    return $text = strtr($text, $from, $to);
}

function transformOrdinary(string $text, string $other, int $offset): string
{
    $text = $other->upper();
    $text = lcfirst($other);
    $text = strtr($other, 'ab', 'xy');
    $text = strtr($text, ['a' => 'X']);
    $text = substr_replace($text, 'X', $offset++, 1);
    $text = substr_replace($other, 'X', 0, 1);
    return $text;
}

function editSelf(string $text, string $search, string $replacement, int $offset, int $length): string
{
    $text = $text->iReplace('ABC', 'xyz');
    $text = str_ireplace($search, $replacement, $text);
    $text = rtrim($text);
    $text = $text->lTrim('0..9');
    $text = $text->trim();
    $text = substr($text, $offset, $length);
    $text = $text->substr(-3);
    $text = $text->urlDecode();
    $text = stripslashes($text);
    return $text = $text->reverse();
}

function editOrdinary(string $text, string $other, int $offset): string
{
    $count = 0;
    $text = str_ireplace('a', 'bc', $text);
    $text = $text->iReplace('a', 'b', $count);
    $text = str_ireplace(['x'], ['yy'], $text);
    $text = trim($text, $other);
    $text = rtrim($text, 'z..a');
    $text = substr($text, $offset++);
    $text = $other->urlDecode();
    $text = stripslashes($other);
    return $text = strrev($other);
}

function chainSelf(string $text): string
{
    $text = $text->trim()->lower()->replace('-', '_');
    $text = str_replace('b', 'c', str_replace('a', 'b', $text));
    $text = str_ireplace('z', '!', strtoupper(rtrim($text)));
    return $text = strtr(ltrim($text, '0..9'), 'aab', 'XYZ');
}

function chainOrdinary(string $text, string $other, string $replacement): string
{
    $count = 0;
    $text = $other->trim()->lower()->replace('-', '_');
    $text = str_replace('', '', trim($text));
    $text = str_replace('a', 'bc', trim($text));
    $text = str_replace('a', 'b', trim($text), $count);
    $text = str_replace('a', strtolower($replacement), trim($text));
    $text = str_replace('a', 'b', trim($text, 'z..a'));
    return $text = strtr(strtolower($text), ['x' => 'y']);
}

function spanChainSelf(string $text, int $offset, int $length): string
{
    $text = trim(str_replace('a', ' ', $text));
    $text = $text->trim()->substr($offset, $length)->rTrim();
    $text = substr(substr($text, -8), 1, -1);
    $text = str_replace('x', 'y', trim(strtolower($text), 'a..c'));
    return $text = rtrim(ltrim($text, '0..9'), 'x');
}

function spanChainOrdinary(string $text, string $other, int $offset, string $mask): string
{
    $text = substr(trim($text), $offset++);
    $text = trim(substr($text, 0, $offset++));
    $text = trim(substr($text, 1), $mask);
    $text = substr(trim($text, 'z..a'), 1);
    $text = trim(substr($other, 1));
    return $text = substr(str_replace('a', 'bb', $text), 1);
}

function replaceChainSelf(string $text, string $search, string $replacement): string
{
    $text = $text->trim()->replace($search, $replacement);
    $text = $text->replace('old', 'new')->iReplace($search, $replacement);
    $text = $text->trim()->replace($search, $replacement)->substr(1, -1);
    $text = str_replace('ab', 'cd', strtolower(trim($text)));
    $text = str_replace('a', $replacement, trim($text));
    return $text = trim(str_ireplace('aa', '  ', $text));
}

function replaceChainOrdinary(string $text, string $search, string $replacement): string
{
    $count = 0;
    $offset = 0;
    $text = $text->substr($offset++)->replace($search, $replacement);
    $text = str_ireplace($search, $replacement, str_replace('aa', 'bb', $text, $count));
    $text = str_replace($search, $replacement, trim($text, 'z..a'));
    $text = str_replace(['aa'], ['b'], trim($text));
    return $text = str_replace('aa', 'bbb', str_replace($search, $replacement, $text));
}

function arrayReplaceSelf(string $text): string
{
    $text = str_replace(['-', ':', '<', '>', '"', '|', '?', '*'], '_', $text);
    $text = $text->replace(['a', 'b', 'a'], ['b', 'c', 'd']);
    $text = str_ireplace(['x'], ['y'], $text);
    $text = $text->trim()->iReplace(['X', 'y'], ['y', 'z'])->substr(1);
    $text = trim(str_replace(['a', 'b'], ' ', $text));
    $text = str_replace(['aa'], ['bb'], trim($text));
    return $text = str_replace(['a', 'bb', 'X'], ['b', 'XY', 'Z'], $text);
}

function arrayReplaceOrdinary(string $text, string $other, string $value): string
{
    $count = 0;
    $text = str_replace(['a', 'b'], '_', $other);
    $text = str_replace(['a', 'b'], '_', $text, $count);
    $text = str_replace(['a', 'b'], ['c'], $text);
    $text = str_replace(['a', 'b'], ['b', 'cc'], $text);
    $text = str_replace(['a', ''], ['b', ''], $text);
    $text = str_replace(['a', $value], '_', $text);
    $text = $text->replace(['a', 'b'], ['x', $value]);
    $text = str_replace(['k' => 'a'], 'b', $text);
    return $text = str_replace(['a', 'b'], '', $text);
}

function stringChainValues(string $text, string $search, string $replacement): array
{
    $name = $text->trim()->lower()->replace('-', '_');
    $copy = strtolower(trim(str_replace('-', '_', $text)));
    $slice = substr(substr($text, 1), 0, -1);
    $dynamic = $text->trim()->replace($search, $replacement)->substr(1);
    $array = $text->replace(['a', 'b'], ['b', 'c']);
    return [$name, $copy, $slice, $dynamic, $array, $text];
}

function stringChainReturn(string $text): string
{
    return $text->trim()->lower()->replace('old', 'new')->iReplace('ab', 'XY');
}

function stringChainFallback(string $text, int $offset, string $mask): array
{
    $count = 0;
    return [
        str_replace('aa', 'b', trim($text)),
        str_replace('a', 'b', trim($text), $count),
        str_replace('a', 'b', trim($text, $mask)),
        $text->substr($offset++)->replace('a', 'b'),
        trim(str_replace(['a', 'b'], ['X', 'YY'], $text)),
    ];
}
