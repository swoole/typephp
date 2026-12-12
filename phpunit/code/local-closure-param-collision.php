<?php

use function compact as pack_locals;

function local_closure_mixed_param(mixed $f): int
{
    $f = fn (): int => 7;
    return $f();
}

function local_closure_byref_param(mixed &$f): int
{
    $f = fn (): int => 8;
    return $f();
}

function local_closure_optional_param(?callable $f = null): int
{
    $f = fn (): int => 9;
    return $f();
}

function local_closure_compact(): array
{
    $f = fn (): int => 10;
    $value = $f();
    return compact('f', 'value');
}

function local_closure_aliased_compact(): array
{
    $f = fn (): int => 11;
    $value = $f();
    return pack_locals('f', 'value');
}

function local_closure_fresh_still_lowers(int $x): int
{
    $f = fn (): int => $x + 1;
    return $f();
}

function local_closure_selective_compact(): array
{
    $f = fn (): int => 3;
    $class = fn (): int => 4;
    $value = $f() + $class();
    return pack_locals(['0' => 'f', 0 => ['class']], 'value');
}
