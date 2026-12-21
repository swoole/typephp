<?php

function castFields(mixed $row, bool $enabled, int $i, string $key): array
{
    $out = [];
    $out[] = (int) $row->id;
    $out[] = intval($row['id']);
    $out[] = (string) $row[$i];
    $out[] = strval($row->name);
    $out[] = (float) $row[$key];
    $out[] = floatval($row->score);
    $out[] = (bool) $row->active;
    $out[] = boolval($row[0]);
    if (!$row->deleted && $row['visible']) {
        $out[] = $row->active ? 1 : 0;
    }
    if ($row->hidden || $enabled) {
        $out[] = 2;
    }
    return $out;
}

function castWithEffects(mixed $row, int $i, string $key): array
{
    return [
        (int) $row[$i++],
        (string) $row->$key,
        $row->name ?: 'default',
        intval($row->id, 16),
        intval(...$row['args']),
    ];
}
