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
    $out[] = str_replace($sep, 'c', $value);
    $out[] = implode($sep, $value);
    $out[] = array_keys($value, 'match');
    $out[] = $value->name ?? $sep;
    return $out;
}
