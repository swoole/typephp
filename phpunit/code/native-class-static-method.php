<?php

#[Native]
class NativeWithStaticMethod
{
    public static function create(): void
    {
    }
}

#[Native]
function directOnly(int $n): int
{
    NativeWithStaticMethod::create();
    return $n;
}

function main(): void
{
    echo directOnly(42);
}
