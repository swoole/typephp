<?php

function selectKeys(array $data, array $keys): array
{
    $out = [];
    foreach ($keys as $key) {
        $out[$key] = $data[$key] ?? 0;
    }
    return $out;
}

function indexedSet(array $keys): array
{
    $out = [];
    foreach ($keys as $key) {
        $out[$key] = true;
    }
    return $out;
}

function dependentLookup(array $out, array $keys): array
{
    foreach ($keys as $key) {
        $out[$key] = $out[$key] ?? 1;
    }
    return $out;
}

function addRows(array $matrix, int $index, int $width): int
{
    $sum = 0;
    for ($col = 0; $col < $width; ++$col) {
        $sum += $matrix[$index][$col];
    }
    for ($col = 0; $col < $width; ++$col) {
        $sum += $matrix[$col][$col];
    }
    for ($col = 0; $col < $width; ++$col) {
        $sum += $matrix[$sum][$col];
    }
    return $sum;
}

function copyAndWrite(array $source, int $index): array
{
    $out = [];
    for ($i = 0; $i < 3; ++$i) {
        $out = $source;
        $out[$index] = $i;
    }
    return $out;
}

function copyWithEffect(array $source, int $index): array
{
    $out = [];
    for ($i = 0; $i < 3; ++$i) {
        $out = $source;
        $out[$index] = array_pop($source);
    }
    return $out;
}

function copyRowAndWrite(array $source, int $index): array
{
    $out = [];
    for ($i = 0; $i < 3; ++$i) {
        $out = $source;
        $out[$index][] = $i;
    }
    return $out;
}

function copyRowWithEffect(array $source, int $index): array
{
    $out = [];
    for ($i = 0; $i < 3; ++$i) {
        $out = $source;
        $out[$index++][] = $i;
    }
    return $out;
}

class ProjectedFields
{
    public array $data = [];
}

function selectField(ProjectedFields $obj, string $key, string $other): int
{
    $sum = 0;
    for ($i = 0; $i < 3; ++$i) {
        $sum += isset($obj->data[$key]) ? $obj->data[$key] : ($obj->data[$key] = 7);
        $sum += isset($obj->data[$key]) ? $obj->data[$other] : ($obj->data[$key] = 7);
    }
    return $sum;
}
