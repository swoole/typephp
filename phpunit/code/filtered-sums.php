<?php

function filtered(array $values): int
{
    $sum = 0;
    foreach ($values as $v) {
        if ($v < 0) continue;
        $sum += $v;
        if (($v & 3) === 1) break;
    }
    return $sum;
}

function observable(array $values): int
{
    $sum = 0;
    foreach ($values as $v) {
        if ($v < 0) continue;
        echo $v;
        $sum += $v;
    }
    return $sum;
}

function withKey(array $values): int
{
    $sum = 0;
    foreach ($values as $k => $v) {
        $sum += $v;
        if ($k > 5) break;
    }
    return $sum;
}

function offsetConsumers(array $values, string $key, int $i): int
{
    $result = 0;
    for ($j = 0; $j < $i; $j++) {
        if (isset($values['n']) && $values['n'] >= 0) {
            ++$result;
        }
        unset($values[$key]);
    }
    $items = array_slice($values, $i & 7, 2);
    return $result + count($items);
}

function hexLength(string $bytes): int
{
    $hex = bin2hex($bytes);
    return strlen(hex2bin($hex));
}

function staticValue(int $i): int
{
    static $items = [3, 4, 5];
    return $items[$i];
}
