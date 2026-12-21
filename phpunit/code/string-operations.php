<?php

function simpleStringOps(mixed $text, mixed $times, int $width, string $from, string $to): array
{
    return [
        str_repeat(' ', $times),
        str_repeat($text, 4),
        str_pad($text, $width, '0', STR_PAD_LEFT),
        strtr($text, $from, $to),
        htmlspecialchars($text, ENT_QUOTES, 'UTF-8', false),
        trim(substr($text, 1, -1)),
    ];
}

function methodStringOps(string $text): array
{
    return [$text->repeat(2), $text->pad(3), $text->htmlSpecialCharsEncode()];
}

function otherStringOps(mixed $text, mixed $object, int $offset, array $mapping): array
{
    return [
        str_repeat($object->name, $offset),
        str_pad($text, $offset++),
        strtr($text, $mapping),
        htmlspecialchars(...$mapping),
        trim(substr($object->name, $offset)),
        trim(substr($text, $offset), 'z..a'),
    ];
}
