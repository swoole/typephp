<?php

function compareRead(mixed $v, string $needle, int $id): array
{
    return [
        $v == '01',
        7 != $v,
        $v['key'] === $id,
        $needle != $v->key,
        $v->key == $id,
        $v['key'] === null,
        false !== $v->key,
        $v === true,
    ];
}

function compareWithEffects(mixed $v, mixed $other, int $i): array
{
    return [
        $v[$i++] == 1,
        $v->key === $other->read(),
        $v['key'] != ($other = 'changed'),
        $v->key == strlen($other),
    ];
}

function compareNestedRead(mixed $row, mixed $key, string $expected): array
{
    return [
        $row->child->value == $expected,
        $row['data']->status == 'ready',
        $row['data']->status == '01',
        $row['data']['status'] === 'ok',
        $row[$key]->name !== null,
        is_array($row->data['values']),
        is_string($row[$key]),
        (bool) $row[$key]['enabled'],
        (int) $row[$key],
    ];
}

function compareNestedEffects(mixed $row, string $key, int $index): array
{
    return [
        $row->data[$key] == 7,
        $row[$index++]['status'] === 'ok',
        $row->child->$key === null,
        is_array($row[strtolower($key)]->values),
        $row->child->$key === $row['data'][$key],
    ];
}

function pairedFields(mixed $row, mixed $other, mixed $key): array
{
    return [
        $row->key === $other->key,
        $row->child->value == $row['data']['value'],
        $row[$key] - $other->price,
        $row->id >= $other['id'],
        str_starts_with($row->name, $other['prefix']),
        strtolower($row->info['name']),
        count($row[$key]['items']),
    ];
}
