<?php

function invokeNative(mixed $callback, object $receiver, mixed $method, int $index): void
{
    $callback(($index + 2) & 255);
    $receiver->$method($index * 2 - 1);
}

function invokeMixed(mixed $dynamic, mixed $value): void
{
    $dynamic($value + 1);
    $dynamic((int) $value & 255);
    $dynamic(strlen((string) $value) + 1);
}

function invokeAliased(mixed &$alias, int $index): void
{
    $alias($index & 255);
}
