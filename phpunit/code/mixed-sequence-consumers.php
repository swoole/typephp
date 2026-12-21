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
    $out[] = is_array($value['items']);
    $out[] = is_null($value->name);
    $out[] = is_numeric($value['price']);
    $out[] = urlencode(str_replace(' ', '_', $value));
    $out[] = rawurlencode($value['name']);
    $out[] = base64_encode($value->name);
    $out[] = basename($value);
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
    $out[] = basename($value, '.txt');
    $out[] = urlencode(...$value);
    $out[] = abs($value[$n++]);
    $out[] = get_class($value[$n++]);
    $out[] = $value->name ?? $sep;
    return $out;
}

function coalesceConsumers(mixed $row, int $index): array
{
    $out = [];
    $out[] = $row['key'] ?? null;
    $out[] = $row['0'] ?? [];
    $out[] = $row[$index] ?? 42;
    $out[] = (string) ($row->text ?? '');
    if ($row->enabled ?? true) {
        $out[] = is_null($row['key'] ?? null);
    }
    return $out;
}

function coalesceFallbacks(mixed $row, int $index, string $name): array
{
    return [
        $row[$index++] ?? null,
        $row->$name ?? false,
        $row->text ?? $name,
        $row['key'] ?? strlen($name),
    ];
}
