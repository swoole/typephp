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
        $v->key === $other->key,
        $v['key'] != ($other = 'changed'),
        $v->key == strlen($other),
    ];
}
