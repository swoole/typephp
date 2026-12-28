<?php

function reductions(array $items): int
{
    $sum = 0;
    $index = 1;
    foreach ($items as $v) {
        $sum += $index * $v;
        ++$index;
    }
    foreach ($items as $k => $v) {
        $sum += strlen((string)$k) + $v;
    }
    foreach ($items as $v) {
        $sum += $sum * $v;
        ++$sum;
    }
    foreach ($items as $k => $v) {
        $sum += strlen((string)$k) + $v;
        echo $k;
    }
    return $sum;
}

function nested(array $data, int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        $data[$i & 3]['items'][] = $i;
        $sum += count($data[0]['items']);
        $sum += isset($data['row'][($i & 1) ? 'a' : 'b']) ? 1 : 0;
        unset($data['row']['tmp']);
        $v = $data['first'] ?: ($data['second'] ?: 1);
        $sum += $v;
    }
    return $sum;
}

function keyCast(array $data, int $i): int
{
    $data[(string)($i + 1)] = 9;
    return $data[$i + 1];
}
