<?php
function collectMixedFields(mixed $row, mixed $key): array
{
    $out = [];
    $out[] = $row->name;
    $out[] = $row[0];
    $out[$key] = $row['value'];
    return $out;
}

function returnedFieldWrite(mixed $row): mixed
{
    $out = [];
    return $out[] = $row->value;
}

function collectNestedFields(mixed $row, int $index): array
{
    $out = [];
    $a = $row['team']->name;
    $b = $row->data[0];
    $out[] = $row->team->id;
    $out[$index] = $row[$index]['value'];
    return [$out, $a, $b];
}

function nestedFieldFallbacks(mixed $row, string $key): array
{
    $out = [];
    $out[] = $row->team->$key;
    $out[] = $row->data[$key];
    $out[] = $row['data'][strtolower($key)];
    $result = ($out[] = $row->team->id);
    return [$out, $result];
}

function readLocalFields(mixed $row, array $items, mixed $key): array
{
    $name = $row->name;
    $value = $row[$key];
    $item = $items[$key];
    return [$name, $value, $item];
}

function localFieldFallbacks(mixed $row, mixed $key, string $field): array
{
    $dynamic = $row->$field;
    $computed = $row[strtolower($field)];
    return [$dynamic, $computed, $name = $row->name, $item = $row[$key]];
}
