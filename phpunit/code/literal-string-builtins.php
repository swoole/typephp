<?php

function literalStringBuiltins(mixed $value, string $key, int $i): array
{
    $out = [];
    $out[] = sprintf('%2$s/%%/%1$04d/%s', $i, $key);
    $out[] = sprintf('[%s]', $value->name);
    $out[] = sprintf('%d %s', $value, $key);
    $out[] = preg_match('/x/', $value);
    $out[] = preg_match('/x/', $key);
    return $out;
}

function ordinaryStringBuiltins(mixed $value, string $format, int $i): array
{
    $out = [];
    $out[] = sprintf($format, $value);
    $out[] = sprintf('%s', $value, $i++);
    $out[] = sprintf('%s/%s', $value->name, $value->title);
    $out[] = sprintf('%d/%d', $i++, $i++);
    $out[] = sprintf('%s/%d', $value, $i++);
    $out[] = sprintf('%.2f', $value);
    $out[] = preg_match($format, $value);
    $out[] = preg_match('/x/', $value, $matches);
    return $out;
}
