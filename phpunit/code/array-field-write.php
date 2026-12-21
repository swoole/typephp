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
