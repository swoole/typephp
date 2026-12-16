<?php

#[Native]
class NativeStaticProperty
{
    public static int $value = 1;
}

function main(): void
{
    NativeStaticProperty::$value++;
}
