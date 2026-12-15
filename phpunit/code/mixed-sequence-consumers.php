<?php

function sequenceConsumers(mixed $value, int $n): array
{
    $out = [];
    $out[] = substr($value, -2, 1);
    $out[] = explode(',', $value, 3);
    $out[] = explode(',', $value)[$n];
    $out[] = str_replace('ab', 'c', $value);
    $out[] = implode(',', $value['items']);
    $out[] = array_keys($value);
    $out[] = array_values($value);
    $out[] = array_is_list($value['items']);
    $out[] = ucfirst($value);
    $out[] = lcfirst($value->name);
    $out[] = get_class($value);
    $out[] = abs($value);
    $out[] = str_ends_with($value, 'z');
    $out[] = is_string($value['name']);
    $out[] = $value->name ?? 'none';
    $out[] = $value['name'] ?? 'none';
    return $out;
}

function sequenceFallbacks(mixed $value, int $n, string $sep): array
{
    $out = [];
    $out[] = substr($value->name, $n);
    $out[] = explode($sep, $value);
    $out[] = explode(',', $value)[$n++];
    $out[] = str_replace($sep, 'c', $value['name']);
    $out[] = implode($sep, $value);
    $out[] = array_keys($value, 'match');
    $out[] = str_ends_with($value, $sep);
    $out[] = array_values(...$value);
    $out[] = abs($value[$n++]);
    $out[] = get_class($value[$n++]);
    $out[] = $value->name ?? $sep;
    return $out;
}
